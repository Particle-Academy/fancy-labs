<?php

declare(strict_types=1);

namespace App\Lab\HttpGuard;

use RuntimeException;

/**
 * Validates a decoded JSON value against the error envelope's JSON Schema
 * (lanes/http-guard/envelope.schema.json, a byte copy of fancy-conformance
 * suites/http/error-envelope/envelope.schema.json, pinned by sha256 in
 * HttpGuardBenchmarkTest).
 *
 * The schema says it keeps to type, required, properties, enum, pattern,
 * items, minItems, minimum and additionalProperties (plus minLength,
 * maxLength and a local $ref) "so a small first-party validator can check
 * it": this is that validator. A keyword it does not know is a refusal, never
 * a silent pass, so a schema that grows a keyword fails loudly here.
 *
 * Decoded with json_decode(..., true): a JSON object and a JSON array are both
 * PHP arrays, so objects are told apart by array_is_list (an empty `{}` reads
 * as a list; the envelope has no empty object to carry).
 */
final class EnvelopeSchema
{
    private const KNOWN = ['$schema', '$id', 'title', 'description', '$defs', 'type', 'required', 'properties',
        'additionalProperties', 'pattern', 'items', 'minItems', 'minimum', 'minLength', 'maxLength', 'enum', '$ref'];

    /** @var array<string,mixed>|null */
    private static ?array $schema = null;

    /** @return array<string,mixed> */
    public static function schema(): array
    {
        return self::$schema ??= json_decode((string) file_get_contents(base_path('lanes/http-guard/envelope.schema.json')), true, 64, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> every way $value fails the envelope schema; empty when it validates */
    public static function problems(mixed $value): array
    {
        $out = [];
        self::check($value, self::schema(), '$', $out);

        return $out;
    }

    /**
     * @param  array<string,mixed>  $node
     * @param  list<string>  $out
     */
    private static function check(mixed $value, array $node, string $at, array &$out): void
    {
        foreach (array_keys($node) as $keyword) {
            if (! in_array($keyword, self::KNOWN, true)) {
                throw new RuntimeException("envelope.schema.json uses {$keyword}, which this validator does not implement.");
            }
        }
        if (isset($node['$ref'])) {
            $ref = (string) $node['$ref'];
            if (! str_starts_with($ref, '#/$defs/')) {
                throw new RuntimeException("envelope.schema.json has a non-local \$ref {$ref}.");
            }
            self::check($value, self::schema()['$defs'][substr($ref, 8)], $at, $out);

            return;
        }

        $type = $node['type'] ?? null;
        $isObject = is_array($value) && ($value === [] || ! array_is_list($value));
        $ok = match ($type) {
            null => true,
            'object' => $isObject,
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            default => throw new RuntimeException("envelope.schema.json has type {$type}."),
        };
        if (! $ok) {
            $out[] = "{$at} is not of type {$type}";

            return;
        }

        if (isset($node['enum']) && ! in_array($value, (array) $node['enum'], true)) {
            $out[] = "{$at} is not one of the allowed values";
        }
        if (is_string($value)) {
            $length = mb_strlen($value, 'UTF-8');
            if (isset($node['minLength']) && $length < $node['minLength']) {
                $out[] = "{$at} is shorter than {$node['minLength']}";
            }
            if (isset($node['maxLength']) && $length > $node['maxLength']) {
                $out[] = "{$at} is longer than {$node['maxLength']}";
            }
            if (isset($node['pattern']) && preg_match('/'.str_replace('/', '\/', (string) $node['pattern']).'/uD', $value) !== 1) {
                $out[] = "{$at} does not match {$node['pattern']}";
            }
        }
        if (is_int($value) && isset($node['minimum']) && $value < $node['minimum']) {
            $out[] = "{$at} is below {$node['minimum']}";
        }
        if ($type === 'array') {
            if (isset($node['minItems']) && count($value) < $node['minItems']) {
                $out[] = "{$at} has fewer than {$node['minItems']} items";
            }
            if (is_array($node['items'] ?? null)) {
                foreach ($value as $i => $item) {
                    self::check($item, $node['items'], "{$at}[{$i}]", $out);
                }
            }
        }
        if ($type === 'object') {
            foreach ((array) ($node['required'] ?? []) as $name) {
                if (! array_key_exists($name, $value)) {
                    $out[] = "{$at} is missing {$name}";
                }
            }
            $properties = (array) ($node['properties'] ?? []);
            foreach ($value as $name => $member) {
                if (array_key_exists($name, $properties)) {
                    self::check($member, $properties[$name], "{$at}.{$name}", $out);
                } elseif (($node['additionalProperties'] ?? true) === false) {
                    $out[] = "{$at} has a member the envelope does not allow: {$name}";
                }
            }
        }
    }
}
