<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use JsonException;
use RuntimeException;

/**
 * flabs.canonical-json.v1, an application-defined binding format (not JCS).
 * Objects sort UTF-8 keys bytewise; lists and JSON types retain their meaning.
 * Nonzero decimal numbers use exact coefficient/exponent form, without floats.
 * Strings use ext-json's fixed Unicode/slash encoding. No Unicode normalization.
 */
final class CanonicalJson
{
    public const SCHEMA = 'flabs.canonical-json.v1';

    private const MAX_BYTES = 8388608;

    private const MAX_DEPTH = 128;

    private const MAX_NODES = 10000;

    private int $offset = 0;

    private int $nodes = 0;

    private function __construct(private readonly string $input) {}

    public static function fromJson(string $input): string
    {
        if (strlen($input) > self::MAX_BYTES) {
            throw new RuntimeException('Canonical JSON exceeds its byte bound.');
        }
        $parser = new self($input);
        $value = $parser->value(0);
        $parser->space();
        if ($parser->offset !== strlen($input)) {
            throw new RuntimeException('Canonical JSON has trailing data.');
        }

        return $value;
    }

    public static function fromValue(mixed $value): string
    {
        $nodes = $bytes = 0;
        self::plainValue($value, 0, $nodes, $bytes);
        // Keep a caller's process setting intact. This pure encoding does not
        // yield or invoke application callbacks between setting and restoring it.
        $precision = ini_get('serialize_precision');
        if (ini_set('serialize_precision', '-1') === false) {
            throw new RuntimeException('Canonical JSON cannot fix number encoding.');
        }
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 256);
        } catch (JsonException $e) {
            throw new RuntimeException('Cannot encode a canonical JSON value.', previous: $e);
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }

        return self::fromJson($json);
    }

    private static function plainValue(mixed $value, int $depth, int &$nodes, int &$bytes): void
    {
        if ($depth > self::MAX_DEPTH || ++$nodes > self::MAX_NODES) {
            throw new RuntimeException('Canonical JSON exceeds its depth or node bound.');
        }
        if (is_object($value)) {
            if (get_class($value) !== \stdClass::class) {
                throw new RuntimeException('Canonical JSON accepts only plain JSON objects.');
            }
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $bytes += strlen((string) $key);
                if ($bytes > self::MAX_BYTES) {
                    throw new RuntimeException('Canonical JSON value exceeds its string budget.');
                }
                self::plainValue($item, $depth + 1, $nodes, $bytes);
            }
        } elseif (is_string($value)) {
            $bytes += strlen($value);
            if ($bytes > self::MAX_BYTES) {
                throw new RuntimeException('Canonical JSON value exceeds its string budget.');
            }
        } elseif (is_resource($value) || (is_float($value) && ! is_finite($value))) {
            throw new RuntimeException('Canonical JSON refuses non-JSON values.');
        }
    }

    public static function hashJson(string $input): string
    {
        return hash('sha256', self::fromJson($input));
    }

    public static function hashValue(mixed $value): string
    {
        return hash('sha256', self::fromValue($value));
    }

    private function value(int $depth): string
    {
        if ($depth > self::MAX_DEPTH || ++$this->nodes > self::MAX_NODES) {
            throw new RuntimeException('Canonical JSON exceeds its depth or node bound.');
        }
        $this->space();
        $first = $this->input[$this->offset] ?? '';

        return match ($first) {
            '{' => $this->object($depth),
            '[' => $this->list($depth),
            '"' => self::quote($this->string()),
            't' => $this->literal('true'),
            'f' => $this->literal('false'),
            'n' => $this->literal('null'),
            default => $this->number(),
        };
    }

    private function object(int $depth): string
    {
        $this->offset++;
        $this->space();
        if ($this->take('}')) {
            return '{}';
        }
        $pairs = [];
        $seen = [];
        do {
            $this->space();
            $key = $this->string();
            if (isset($seen['key:'.$key])) {
                throw new RuntimeException('Canonical JSON refuses duplicate object keys.');
            }
            $seen['key:'.$key] = true;
            $this->space();
            $this->require(':');
            $pairs[] = [$key, $this->value($depth + 1)];
            $this->space();
            if ($this->take('}')) {
                usort($pairs, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

                return '{'.implode(',', array_map(static fn (array $p): string => self::quote($p[0]).':'.$p[1], $pairs)).'}';
            }
            $this->require(',');
        } while (true);
    }

    private function list(int $depth): string
    {
        $this->offset++;
        $this->space();
        if ($this->take(']')) {
            return '[]';
        }
        $items = [];
        do {
            $items[] = $this->value($depth + 1);
            $this->space();
            if ($this->take(']')) {
                return '['.implode(',', $items).']';
            }
            $this->require(',');
        } while (true);
    }

    private function string(): string
    {
        $start = $this->offset;
        $this->require('"');
        while ($this->offset < strlen($this->input)) {
            $byte = $this->input[$this->offset++];
            if ($byte === '"') {
                try {
                    return json_decode(substr($this->input, $start, $this->offset - $start), false, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    throw new RuntimeException('Canonical JSON has an invalid string.', previous: $e);
                }
            }
            if (ord($byte) < 32) {
                throw new RuntimeException('Canonical JSON has an unescaped control character.');
            }
            if ($byte === '\\') {
                if ($this->offset >= strlen($this->input)) {
                    break;
                }
                $this->offset++;
            }
        }

        throw new RuntimeException('Canonical JSON has a truncated string.');
    }

    private static function quote(string $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new RuntimeException('Canonical JSON has an invalid string.', previous: $e);
        }
    }

    private function number(): string
    {
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $this->input, $match, 0, $this->offset) !== 1) {
            throw new RuntimeException('Canonical JSON has an invalid value.');
        }
        $token = $match[0];
        if (strlen($token) > 1024) {
            throw new RuntimeException('Canonical JSON number exceeds its length bound.');
        }
        $this->offset += strlen($token);
        preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D', $token, $parts);
        $fraction = $parts[3] ?? '';
        $power = $parts[4] ?? '0';
        if (strlen(ltrim($power, '+-0')) > 5 || abs((int) $power) > 10000) {
            throw new RuntimeException('Canonical JSON number exceeds its exponent bound.');
        }
        $digits = ltrim($parts[2].$fraction, '0');
        if ($digits === '') {
            return '0';
        }
        $coefficient = rtrim($digits, '0');
        $exponent = (int) $power - strlen($fraction) + strlen($digits) - strlen($coefficient);
        if (abs($exponent) > 10000) {
            throw new RuntimeException('Canonical JSON number exceeds its exponent bound.');
        }

        return $parts[1].$coefficient.'e'.$exponent;
    }

    private function literal(string $literal): string
    {
        if (substr($this->input, $this->offset, strlen($literal)) !== $literal) {
            throw new RuntimeException('Canonical JSON has an invalid literal.');
        }
        $this->offset += strlen($literal);

        return $literal;
    }

    private function space(): void
    {
        while (isset($this->input[$this->offset]) && str_contains(" \n\r\t", $this->input[$this->offset])) {
            $this->offset++;
        }
    }

    private function take(string $byte): bool
    {
        if (($this->input[$this->offset] ?? null) !== $byte) {
            return false;
        }
        $this->offset++;

        return true;
    }

    private function require(string $byte): void
    {
        if (! $this->take($byte)) {
            throw new RuntimeException('Canonical JSON has invalid structure.');
        }
    }
}
