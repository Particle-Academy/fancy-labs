<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use App\Lab\Certify\FixtureCandidateHistory;
use RuntimeException;

/** A site selection remembers the exact entry and immutable artifact it replaced. */
final class SiteCandidateHistory
{
    public function __construct(private readonly string $root) {}

    public function remember(?array $previous, bool $registryExisted): array
    {
        $history = ['version' => 1, 'previous' => $previous, 'entry_sha256' => self::entryHash($previous),
            'artifact' => $previous === null ? null : $this->snapshot($previous), 'registry_existed' => $registryExisted];
        $history['history_sha256'] = self::historyHash($history);

        return $history;
    }

    public function previous(array $entry): ?array
    {
        $history = $entry['restore'] ?? null;
        if (! is_array($history) || ($history['version'] ?? null) !== 1 || ! array_key_exists('previous', $history)
            || ! array_key_exists('artifact', $history) || ! is_string($history['entry_sha256'] ?? null)
            || ! is_bool($history['registry_existed'] ?? null) || ! is_string($history['history_sha256'] ?? null)) {
            throw new RuntimeException('Cannot verify site-project restore history. Nothing was removed; preserve the candidate and recover its baseline explicitly.');
        }
        if (! hash_equals($history['history_sha256'], self::historyHash($history))) {
            throw new RuntimeException('The site-project restore history was changed. Nothing was removed or restored.');
        }
        $previous = $history['previous'];
        if (($previous !== null && ! is_array($previous)) || ! hash_equals($history['entry_sha256'], self::entryHash($previous))) {
            throw new RuntimeException('Cannot verify the exact previous site-project entry. Nothing was changed.');
        }
        if ($previous === null && $history['artifact'] === null) {
            return null;
        }
        if (! is_array($previous) || ! is_array($history['artifact']) || ($previous['name'] ?? null) !== ($entry['name'] ?? null)
            || $this->snapshot($previous) !== $history['artifact']) {
            throw new RuntimeException('Cannot verify the previous site-project candidate bytes. Nothing was removed or restored.');
        }

        return $previous;
    }

    /** Reuse the existing contained, link-aware artifact fingerprinting. */
    public function snapshot(array $entry): array
    {
        $artifact = $entry;
        $kind = $entry['kind'] ?? 'npm';
        if ($kind === 'starter') {
            $artifact['ecosystem'] = 'packagist';
            $artifact['kind'] = 'host-path';
            $artifact['path'] = $entry['clone'] ?? null;
        } elseif ($kind === 'composer') {
            $artifact['ecosystem'] = 'packagist';
            $artifact['kind'] = 'host-path';
        } elseif ($kind === 'npm') {
            $artifact['ecosystem'] = 'npm';
            $artifact['kind'] = 'fixture-tarball';
        } else {
            throw new RuntimeException('Cannot verify this site-project candidate type. Nothing was changed.');
        }

        return (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($artifact);
    }

    private static function entryHash(?array $entry): string
    {
        return hash('sha256', json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function historyHash(array $history): string
    {
        unset($history['history_sha256']);

        return self::entryHash($history);
    }
}
