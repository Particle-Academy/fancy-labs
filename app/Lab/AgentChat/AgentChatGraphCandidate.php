<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use RuntimeException;

/** Optional knowledge source; a selection never falls back to Packagist. */
final class AgentChatGraphCandidate
{
    public const REPO = 'prism-graph';

    public const NAME = 'particle-academy/prism-graph';

    public static function selected(): ?array
    {
        $entry = (new CandidateInstaller)->state()[self::REPO] ?? null;
        if ($entry === null) {
            return null;
        }
        if (! is_array($entry) || ($entry['ecosystem'] ?? null) !== 'packagist' || ($entry['kind'] ?? null) !== 'host-path'
            || ($entry['name'] ?? null) !== self::NAME || ! is_string($entry['path'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || preg_match('/^\d+\.\d+\.\d+$/D', (string) ($entry['version'] ?? '')) !== 1) {
            throw new RuntimeException('The selected prism-graph is not a verifiable retained candidate; released fallback refused.');
        }
        $root = rtrim((string) config('lab.agent_chat.root'), '/\\').'/candidates';
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory($root))->snapshot($entry)) {
            throw new RuntimeException('Selected prism-graph source differs from its retained artifact.');
        }
        $manifest = json_decode((string) file_get_contents($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['name'] ?? null) !== self::NAME || (isset($manifest['version']) && $manifest['version'] !== $entry['version'])) {
            throw new RuntimeException('The prism-graph manifest does not identify the selected package and version.');
        }
        $files = AdvisorProvenance::files($entry['path']);

        return array_replace($entry, ['files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))]);
    }

    public static function fingerprint(?array $entry): ?array
    {
        return $entry === null ? null : ['commit' => $entry['commit'], 'path' => $entry['path'], 'tree_sha256' => $entry['tree_sha256']];
    }

    public static function assertCurrent(array $entry): void
    {
        if (self::fingerprint($entry) !== self::fingerprint(self::selected())) {
            throw new RuntimeException('The selected prism-graph changed during the run.');
        }
    }

    public static function repository(array $entry): array
    {
        $manifest = json_decode((string) file_get_contents($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        unset($manifest['source']);
        $manifest['version'] = $entry['version'];
        $manifest['dist'] = ['type' => 'path', 'url' => $entry['path'], 'reference' => $entry['commit']];
        $manifest['transport-options'] = ['symlink' => false];

        return ['type' => 'package', 'package' => $manifest];
    }

    /** The graph is the only package this derived update may change. */
    public static function lockDifference(array $before, array $after): array
    {
        $read = static function (array $lock): array {
            $records = [];
            foreach (['packages', 'packages-dev'] as $section) {
                foreach ($lock[$section] ?? [] as $package) {
                    $name = $package['name'] ?? null;
                    if (! is_string($name) || isset($records[$name])) {
                        throw new RuntimeException('Composer lock contains an unidentified or duplicate package.');
                    }
                    $records[$name] = ['section' => $section, 'package' => $package];
                }
            }

            return $records;
        };
        $old = $read($before);
        $new = $read($after);
        if (! isset($old[self::NAME], $new[self::NAME]) || $new[self::NAME]['section'] !== 'packages') {
            throw new RuntimeException('The derived lock is missing the runtime graph package.');
        }
        $difference = [];
        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $name) {
            if (($old[$name] ?? null) == ($new[$name] ?? null)) {
                continue;
            }
            if ($name !== self::NAME) {
                throw new RuntimeException('The selected graph update moved an unrelated Composer package: '.$name.'.');
            }
            $difference[] = ['name' => $name, 'before' => $old[$name]['package'], 'after' => $new[$name]['package']];
        }

        return $difference;
    }
}
