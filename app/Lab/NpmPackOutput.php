<?php

declare(strict_types=1);

namespace App\Lab;

/**
 * Reads what `npm pack --json` prints: a list of entries up to npm 11, and an
 * object of the same entries keyed by package name from npm 12 (measured
 * 2026-12-23, npm 12.2.3).
 *
 * Older npm pack paths ran package lifecycle scripts (`prepack`, `prepare`,
 * `postpack`), whose output preceded the JSON (measured
 * 2026-11-15, the first kit release with a `prepare` script: react-fancy
 * 6.26.1). Retain tolerant reading for historical/tool output. Candidate
 * packing now uses ScriptFreeNpmPack: a verified npm version honors script
 * suppression, and the original tarball and its integrity remain unchanged.
 */
final class NpmPackOutput
{
    /**
     * The entries as a list, or null when stdout holds none.
     *
     * Tries the whole output first, then each line that opens an array or an
     * object, from the last back, so script output that happens to contain such
     * a line is passed over.
     *
     * @return list<array<string,mixed>>|null
     */
    public static function entries(string $stdout): ?array
    {
        $whole = self::normalize(json_decode($stdout, true));
        if ($whole !== null) {
            return $whole;
        }

        if (! preg_match_all('/^[\[{]\s*$/m', $stdout, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        foreach (array_reverse($matches[0]) as [, $offset]) {
            $entries = self::normalize(json_decode(substr($stdout, $offset), true));
            if ($entries !== null) {
                return $entries;
            }
        }

        return null;
    }

    /**
     * An object counts only when every key is the name its own entry reports,
     * so another JSON object is never read as a pack result.
     *
     * @return list<array<string,mixed>>|null
     */
    private static function normalize(mixed $decoded): ?array
    {
        if (! is_array($decoded)) {
            return null;
        }
        if (array_is_list($decoded)) {
            return $decoded;
        }
        foreach ($decoded as $name => $entry) {
            if (! is_array($entry) || ($entry['name'] ?? null) !== $name) {
                return null;
            }
        }

        return array_values($decoded);
    }
}
