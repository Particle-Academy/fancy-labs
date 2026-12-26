<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

/** Bounded textproto data reader for the official metadata catalogue; no protobuf/runtime dependency. */
final class GoogleFontMetadata
{
    private array $tokens = [];

    private int $position = 0;

    private static function refuse(): never
    {
        throw new FontImportRefused('font_catalogue_refused');
    }

    private function __construct(string $text)
    {
        if ($text === '' || strlen($text) > 65536 || preg_match('//u', $text) !== 1) {
            self::refuse();
        }
        for ($i = 0, $length = strlen($text); $i < $length;) {
            $ch = $text[$i];
            if (str_contains(" \t\r\n\f\v", $ch)) {
                $i++;

                continue;
            }
            if ($ch === '#') {
                $i = strpos($text, "\n", $i) ?: $length;

                continue;
            }
            if ($ch === '{' || $ch === '}' || $ch === ':') {
                $this->tokens[] = [$ch, $ch];
                $i++;
            } elseif ($ch === '"') {
                $value = '';
                $closed = false;
                for ($i++; $i < $length; $i++) {
                    $ch = $text[$i];
                    if ($ch === '"') {
                        $i++;
                        $closed = true;
                        break;
                    }
                    if (ord($ch) < 32) {
                        self::refuse();
                    }
                    if ($ch !== '\\') {
                        $value .= $ch;

                        continue;
                    }
                    $i++;
                    if ($i >= $length) {
                        self::refuse();
                    }
                    $escape = $text[$i];
                    $simple = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", 'v' => "\v", 'a' => "\x07", '"' => '"', "'" => "'", '\\' => '\\'];
                    if (isset($simple[$escape])) {
                        $value .= $simple[$escape];
                    } elseif ($escape >= '0' && $escape <= '7') {
                        $digits = $escape;
                        while (strlen($digits) < 3 && $i + 1 < $length && $text[$i + 1] >= '0' && $text[$i + 1] <= '7') {
                            $digits .= $text[++$i];
                        }
                        if (octdec($digits) > 255) {
                            self::refuse();
                        }
                        $value .= chr(octdec($digits));
                    } elseif ($escape === 'x') {
                        $digits = '';
                        while (strlen($digits) < 2 && $i + 1 < $length && ctype_xdigit($text[$i + 1])) {
                            $digits .= $text[++$i];
                        }
                        if ($digits === '') {
                            self::refuse();
                        }
                        $value .= chr(hexdec($digits));
                    } elseif ($escape === 'u' || $escape === 'U') {
                        $count = $escape === 'u' ? 4 : 8;
                        $digits = substr($text, $i + 1, $count);
                        if (strlen($digits) !== $count || ! ctype_xdigit($digits)) {
                            self::refuse();
                        }
                        $code = hexdec($digits);
                        if ($code > 0x10FFFF || $code >= 0xD800 && $code <= 0xDFFF) {
                            self::refuse();
                        }
                        $value .= mb_chr($code, 'UTF-8');
                        $i += $count;
                    } else {
                        self::refuse();
                    }
                }
                if (! $closed || strlen($value) > 16384 || preg_match('//u', $value) !== 1) {
                    self::refuse();
                }
                $this->tokens[] = ['string', $value];
            } elseif (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $text, $match, 0, $i)) {
                $this->tokens[] = ['identifier', $match[0]];
                $i += strlen($match[0]);
            } elseif (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $text, $match, 0, $i)) {
                if (strlen($match[0]) > 64 || ! is_finite((float) $match[0])) {
                    self::refuse();
                }
                $this->tokens[] = ['number', (float) $match[0]];
                $i += strlen($match[0]);
            } else {
                self::refuse();
            }
            if (count($this->tokens) > 4096) {
                self::refuse();
            }
        }
    }

    private function record(int $depth = 0, bool $nested = false): array
    {
        if ($depth > 8) {
            self::refuse();
        }
        $fields = [];
        while ($this->position < count($this->tokens)) {
            [$kind, $key] = $this->tokens[$this->position++];
            if ($kind === '}' && $nested) {
                return $fields;
            }
            if ($kind !== 'identifier') {
                self::refuse();
            }
            $colon = ($this->tokens[$this->position][0] ?? null) === ':';
            if ($colon) {
                $this->position++;
            }
            [$kind, $value] = $this->tokens[$this->position++] ?? [null, null];
            if ($kind === '{') {
                $value = $this->record($depth + 1, true);
            } elseif (! $colon) {
                self::refuse();
            } elseif ($kind === 'string') {
                while (($this->tokens[$this->position][0] ?? null) === 'string') {
                    $value .= $this->tokens[$this->position++][1];
                    if (strlen($value) > 16384) {
                        self::refuse();
                    }
                }
            } elseif ($kind === 'identifier') {
                // Unknown enum fields may be ignored; they cannot masquerade as
                // the quoted strings required by the family/style/licence fields.
                $value = ['enum' => $value];
            } elseif ($kind !== 'number') {
                self::refuse();
            }
            $fields[$key][] = $value;
        }
        if ($nested) {
            self::refuse();
        }

        return $fields;
    }

    private static function one(array $fields, string $key): mixed
    {
        if (count($fields[$key] ?? []) !== 1) {
            self::refuse();
        }

        return $fields[$key][0];
    }

    private static function weight(mixed $value): int
    {
        if (! is_float($value) || $value < 1 || $value > 1000 || floor($value) !== $value) {
            self::refuse();
        }

        return (int) $value;
    }

    public static function read(string $text, string $directory, string $revision): array
    {
        if (! preg_match('/\Aofl\/[a-z0-9][a-z0-9_-]{0,79}\z/D', $directory) || ! preg_match('/\A[a-f0-9]{40}\z/D', $revision)) {
            self::refuse();
        }
        $parsed = new self($text);
        $fields = $parsed->record();
        $family = self::one($fields, 'name');
        if (! is_string($family) || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._+-]{0,99}\z/D', $family) || trim($family) !== $family
            || self::one($fields, 'license') !== 'OFL' || count($fields['fonts'] ?? []) < 1 || count($fields['fonts']) > 32) {
            self::refuse();
        }
        $weights = [];
        $styles = [];
        foreach ($fields['fonts'] as $font) {
            if (! is_array($font) || self::one($font, 'name') !== $family || ! in_array($style = self::one($font, 'style'), ['normal', 'italic'], true)) {
                self::refuse();
            }
            $weights[] = self::weight(self::one($font, 'weight'));
            $styles[] = $style;
        }
        $range = null;
        foreach ($fields['axes'] ?? [] as $axis) {
            if (! is_array($axis)) {
                self::refuse();
            }
            if (self::one($axis, 'tag') === 'wght') {
                $min = self::weight(self::one($axis, 'min_value'));
                $max = self::weight(self::one($axis, 'max_value'));
                if ($range !== null || $min >= $max) {
                    self::refuse();
                }
                $range = [$min, $max];
            }
        }
        $subsets = [];
        foreach ($fields['subsets'] ?? [] as $subset) {
            if (! is_string($subset) || ! preg_match('/\A[a-z0-9-]{1,40}\z/D', $subset)) {
                self::refuse();
            }
            if ($subset !== 'menu') {
                $subsets[] = $subset;
            }
        }
        if ($subsets === [] || count($subsets) > 32 || count(array_unique($subsets)) !== count($subsets)) {
            self::refuse();
        }
        $weights = array_values(array_unique($weights));
        $styles = array_values(array_unique($styles));
        sort($weights, SORT_NUMERIC);
        sort($styles, SORT_STRING);
        sort($subsets, SORT_STRING);

        return ['family' => $family, 'source' => 'google', 'catalogueRevision' => $revision,
            'metadataPath' => $directory.'/METADATA.pb', 'metadataSha256' => hash('sha256', $text),
            'licencePath' => $directory.'/OFL.txt', 'licence' => 'OFL-1.1',
            'weights' => $weights, 'weightRange' => $range, 'styles' => $styles, 'subsets' => $subsets];
    }
}
