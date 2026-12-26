<?php

declare(strict_types=1);

namespace App\Support;

use JsonException;
use RuntimeException;

/** Private deployment data is never supplied by a committed application default. */
final class LocalDeploymentData
{
    public static function read(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        try {
            $value = $raw === false ? null : json_decode($raw, false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Local deployment data must be a JSON object.');
        }
        if (! $value instanceof \stdClass) {
            throw new RuntimeException('Local deployment data must be a JSON object.');
        }

        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }
}
