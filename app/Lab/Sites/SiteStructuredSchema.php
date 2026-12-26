<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Prism\Prism\Contracts\Schema;

/** The site output subset, checked before any account or provider work. */
final class SiteStructuredSchema
{
    public static function assertSupported(?Schema $schema): void
    {
        if ($schema === null || self::violations($schema->toArray()) !== []) {
            throw new SiteBudgetRefused('schema_unsupported_by_provider');
        }
    }

    /** @return list<string> Schema paths only, never response or prompt content. */
    public static function violations(array $schema, string $path = '$'): array
    {
        $allowed = ['type', 'description', 'title', 'default', 'enum', 'const', 'properties', 'required', 'additionalProperties', 'items'];
        $errors = [];
        foreach (array_diff(array_keys($schema), $allowed) as $keyword) {
            $errors[] = $path.'.'.$keyword.' is outside the documented site schema subset.';
        }
        if (! in_array($schema['type'] ?? null, ['object', 'array', 'string', 'number', 'integer', 'boolean', 'null'], true)) {
            $errors[] = $path.'.type must be a supported basic type.';
        }
        if (($schema['type'] ?? null) === 'object' && ($schema['additionalProperties'] ?? null) !== false) {
            $errors[] = $path.'.additionalProperties must be false.';
        }
        if (array_key_exists('enum', $schema)) {
            if (! is_array($schema['enum'])) {
                $errors[] = $path.'.enum must be an array.';
            } else {
                foreach ($schema['enum'] as $value) {
                    if (is_array($value) || is_object($value)) {
                        $errors[] = $path.'.enum must contain scalar values or null.';
                    }
                }
            }
        }
        if (array_key_exists('properties', $schema)) {
            if (! is_array($schema['properties'])) {
                $errors[] = $path.'.properties must be a map of schemas.';
            } else {
                foreach ($schema['properties'] as $name => $property) {
                    $errors = [...$errors, ...(is_array($property)
                        ? self::violations($property, $path.'.properties.'.$name)
                        : [$path.'.properties.'.$name.' must be a schema.'])];
                }
            }
        }
        if (array_key_exists('items', $schema)) {
            $errors = [...$errors, ...(is_array($schema['items'])
                ? self::violations($schema['items'], $path.'.items')
                : [$path.'.items must be a schema.'])];
        }

        return $errors;
    }
}
