<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

/** Narrow CSS2 data reader. Provider CSS is never forwarded to a stylesheet. */
final class GoogleFontCss
{
    public const MAX_BYTES = 1024 * 1024;

    private static function refuse(): never
    {
        throw new FontImportRefused('font_css_refused');
    }

    private static function whitespace(string $value): string
    {
        return trim($value, " \t\r\n\f");
    }

    private static function unicode(string $value): string
    {
        if (strlen($value) > 8192 || preg_match('/[^\x00-\x7F]/', $value)) {
            self::refuse();
        }
        $parts = explode(',', $value);
        if (count($parts) > 256) {
            self::refuse();
        }
        $result = [];
        foreach ($parts as $part) {
            $part = strtoupper(self::whitespace($part));
            if (! preg_match('/\AU\+(?:[A-F0-9]{1,6}(?:-[A-F0-9]{1,6})?|[A-F0-9]{0,5}\?{1,6})\z/D', $part)) {
                self::refuse();
            }
            $range = explode('-', substr($part, 2));
            if (strlen($range[0]) > 6) {
                self::refuse();
            }
            $low = hexdec(str_replace('?', '0', $range[0]));
            $high = hexdec($range[1] ?? str_replace('?', 'F', $range[0]));
            if ($low > $high || $high > 0x10FFFF) {
                self::refuse();
            }
            $result[] = $part;
        }

        return implode(', ', $result);
    }

    /** @return list<array{source:string,weight:int|array{int,int},style:string,unicodeRange:string,subset:string}> */
    public static function parse(string $css, string $family, array $weights, array $styles, array $subsets): array
    {
        if ($css === '' || strlen($css) > self::MAX_BYTES || preg_match('/[^\x09\x0A\x0C\x0D\x20-\x7E]/', $css)
            || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._+-]{0,99}\z/D', $family) || trim($family) !== $family
            || count($weights) < 1 || count($weights) > 16 || count($styles) < 1 || count($styles) > 2 || count($subsets) < 1 || count($subsets) > 32) {
            self::refuse();
        }
        foreach ($weights as $weight) {
            if (! is_int($weight) || $weight < 1 || $weight > 1000) {
                self::refuse();
            }
        }
        foreach ($styles as $style) {
            if (! in_array($style, ['normal', 'italic'], true)) {
                self::refuse();
            }
        }
        foreach ($subsets as $subset) {
            if (! is_string($subset) || ! preg_match('/\A[a-z0-9-]{1,40}\z/D', $subset)) {
                self::refuse();
            }
        }
        $remaining = self::whitespace($css);
        $faces = [];
        $seen = [];
        $coverage = [];
        $subset = null;
        while ($remaining !== '') {
            if (str_starts_with($remaining, '/*')) {
                $end = strpos($remaining, '*/', 2);
                if ($end === false || $subset !== null) {
                    self::refuse();
                }
                $subset = self::whitespace(substr($remaining, 2, $end - 2));
                if (! in_array($subset, $subsets, true)) {
                    self::refuse();
                }
                $remaining = self::whitespace(substr($remaining, $end + 2));

                continue;
            }
            if ($subset === null || ! preg_match('/\A@font-face[ \t\r\n\f]*\{/', $remaining, $start)) {
                self::refuse();
            }
            $end = strpos($remaining, '}', strlen($start[0]));
            if ($end === false || $end > 16384 || count($faces) >= 256) {
                self::refuse();
            }
            $body = substr($remaining, strlen($start[0]), $end - strlen($start[0]));
            if (strpbrk($body, '{}<>\\') !== false || str_contains($body, '/*') || str_contains($body, '@')) {
                self::refuse();
            }
            $decls = [];
            foreach (explode(';', $body) as $declaration) {
                $declaration = self::whitespace($declaration);
                if ($declaration === '') {
                    continue;
                }
                $colon = strpos($declaration, ':');
                if ($colon === false) {
                    self::refuse();
                }
                $key = self::whitespace(substr($declaration, 0, $colon));
                $value = self::whitespace(substr($declaration, $colon + 1));
                if (! in_array($key, ['font-family', 'font-style', 'font-weight', 'font-display', 'src', 'unicode-range'], true) || isset($decls[$key])) {
                    self::refuse();
                }
                $decls[$key] = $value;
            }
            if (count($decls) !== 6 || ! in_array($decls['font-family'] ?? '', ["'".$family."'", '"'.$family.'"'], true)
                || ! in_array($decls['font-style'] ?? '', $styles, true) || ($decls['font-display'] ?? '') !== 'swap'
                || ! preg_match('/\A([1-9][0-9]{0,3})(?:[ \t]+([1-9][0-9]{0,3}))?\z/D', $decls['font-weight'] ?? '', $w)
                || ! preg_match('~\Aurl\((["\']?)(https://fonts\.gstatic\.com/s/[a-z0-9]+/v[0-9]+/[A-Za-z0-9_-]+\.woff2)\1\)[ \t\r\n\f]+format\((["\'])woff2\3\)\z~D', $decls['src'] ?? '', $source)) {
                self::refuse();
            }
            $low = (int) $w[1];
            $high = isset($w[2]) ? (int) $w[2] : $low;
            if ($high > 1000 || $low > $high || isset($w[2]) && $low === $high) {
                self::refuse();
            }
            $matched = false;
            foreach ($weights as $weight) {
                if ($weight >= $low && $weight <= $high) {
                    $coverage[$decls['font-style'].':'.$weight.':'.$subset] = true;
                    $matched = true;
                }
            }
            if (! $matched) {
                self::refuse();
            }
            $identity = $decls['font-style'].':'.$low.':'.$high.':'.$subset;
            if (isset($seen[$identity])) {
                self::refuse();
            }
            $seen[$identity] = true;
            $faces[] = ['source' => $source[2], 'weight' => isset($w[2]) ? [$low, $high] : $low,
                'style' => $decls['font-style'], 'unicodeRange' => self::unicode($decls['unicode-range']), 'subset' => $subset];
            $subset = null;
            $remaining = self::whitespace(substr($remaining, $end + 1));
        }
        if ($faces === [] || $subset !== null) {
            self::refuse();
        }
        foreach ($weights as $weight) {
            foreach ($styles as $style) {
                foreach ($subsets as $subset) {
                    if (! isset($coverage[$style.':'.$weight.':'.$subset])) {
                        self::refuse();
                    }
                }
            }
        }

        return $faces;
    }
}
