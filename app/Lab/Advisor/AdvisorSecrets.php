<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

/** Credentials travel only in an explicitly sanitized child environment. */
final class AdvisorSecrets
{
    public static function text(string $value, string $key): string
    {
        return $key === '' ? $value : str_replace($key, '[provider credential redacted]', $value);
    }

    public static function data(mixed $value, string $key): mixed
    {
        if (is_string($value)) {
            return self::text($value, $key);
        }
        if (is_array($value)) {
            $safe = [];
            foreach ($value as $name => $item) {
                $safe[is_string($name) ? self::text($name, $key) : $name] = self::data($item, $key);
            }

            return $safe;
        }

        return $value;
    }
}
