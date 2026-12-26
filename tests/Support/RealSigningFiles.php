<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The lab's real signing files: `.env` (which holds LAB_CERT_SECRET_KEY), the
 * committed key list, and the single public key file it replaced. No test may
 * change any of them (2026-11-17: an interrupted keygen test overwrote the real
 * public key with a throwaway one, through the command's default path).
 *
 * Hashes only. A file's CONTENT is never read into a message: `.env` holds a
 * secret, and a failure that printed it would publish it.
 */
final class RealSigningFiles
{
    public const FILES = ['.env', 'lab-cert-keys.json', 'public-key.ed25519'];

    /** @return array<string,string> file => sha256, or 'absent' */
    public static function snapshot(string $root): array
    {
        $out = [];
        foreach (self::FILES as $file) {
            $path = $root.DIRECTORY_SEPARATOR.$file;
            $out[$file] = is_file($path) ? (string) hash_file('sha256', $path) : 'absent';
        }

        return $out;
    }

    /**
     * Which files differ from $before, by name only.
     *
     * @param  array<string,string>  $before
     * @return list<string>
     */
    public static function changed(array $before, string $root): array
    {
        $now = self::snapshot($root);

        return array_values(array_filter(self::FILES, static fn (string $f): bool => ($before[$f] ?? null) !== $now[$f]));
    }
}
