<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/** Reports locations only: private denylist entries never enter the test output. */
final class TrackedPrivacyScan
{
    public static function inspect(string $root, array $files, array $denylist): array
    {
        if (! array_is_list($denylist)) {
            throw new RuntimeException('The local denylist must be a list.');
        }
        foreach ($denylist as $entry) {
            if (! is_string($entry) || $entry === '') {
                throw new RuntimeException('The local denylist must contain non-empty strings.');
            }
        }
        $violations = [];
        foreach ($files as $file) {
            $path = $root.'/'.$file;
            if (! is_file($path)) {
                continue;
            }
            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new RuntimeException('Cannot read a tracked file for the privacy check.');
            }
            foreach (explode("\n", $bytes) as $line => $text) {
                foreach ($denylist as $entry) {
                    if (str_contains($text, $entry)) {
                        $violations[] = $file.':'.($line + 1);
                        break;
                    }
                }
            }
        }

        return array_values(array_unique($violations));
    }
}
