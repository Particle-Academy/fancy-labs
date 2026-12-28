<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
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
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1) {
            throw new RuntimeException('The selected prism-graph is not a verifiable retained candidate; released fallback refused.');
        }
        $root = rtrim((string) config('lab.agent_chat.root'), '/\\').'/candidates';
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory($root))->snapshot($entry)) {
            throw new RuntimeException('Selected prism-graph source differs from its retained artifact.');
        }
        $version = self::version($entry);
        $files = AdvisorProvenance::files($entry['path']);

        return array_replace($entry, ['version' => $version, 'files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))]);
    }

    /** Refuse before selecting an unversioned source; never invent its release alias. */
    public static function version(array $entry): string
    {
        $manifest = json_decode((string) file_get_contents($entry['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $version = $entry['version'] ?? $manifest['version'] ?? $entry['as'] ?? null;
        if (! is_string($version) || preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) {
            throw new RuntimeException('The unversioned graph candidate needs an explicit --as=X.Y.Z; its host constraint is unchanged.');
        }
        if (($manifest['name'] ?? null) !== self::NAME || (isset($manifest['version']) && $manifest['version'] !== $version)
            || (isset($entry['as']) && $entry['as'] !== $version)) {
            throw new RuntimeException('The prism-graph manifest does not identify the selected package and version.');
        }

        return $version;
    }

    public static function fingerprint(?array $entry): ?array
    {
        return $entry === null ? null : ['commit' => $entry['commit'], 'version' => $entry['version'], 'path' => $entry['path'], 'tree_sha256' => $entry['tree_sha256']];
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

    /** Package metadata is JSON data, never a composer.bat/shell argument. */
    public static function configure(string $host, array $entry): void
    {
        $file = $host.'/composer.json';
        $manifest = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $existing = $manifest['repositories'] ?? [];
        if (! is_array($existing)) {
            throw new RuntimeException('Graph host Composer repositories are not a valid map or list.');
        }
        $added = ['lab-prism-graph' => self::repository($entry)];
        $manifest['repositories'] = array_is_list($existing) ? [...array_values($added), ...$existing] : $added + $existing;
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
        if (file_put_contents($file, $json, LOCK_EX) !== strlen($json)) {
            throw new RuntimeException('Cannot write the complete graph host Composer manifest.');
        }
    }

    /** Composer scripts stay disabled; boot only after its stale provider caches are gone. */
    public static function rediscover(string $host, array $entry, callable $step): void
    {
        AgentChatGraphProvenance::installed($host, $entry);
        $safe = new SafePaths($host);
        $cache = $safe->contained($host.'/bootstrap/cache');
        if ($cache === null || ! is_dir($cache)) {
            throw new RuntimeException('The graph host package-discovery cache is not isolated.');
        }
        foreach (['packages.php', 'services.php'] as $file) {
            $path = $cache.'/'.$file;
            if ((file_exists($path) || is_link($path)) && (! is_file($path) || ! unlink($path))) {
                throw new RuntimeException('Cannot clear the stale graph host provider cache.');
            }
        }
        $step('graph package discovery', [(string) config('lab.kit_site.php'), 'artisan', 'package:discover', '--no-interaction']);
        AgentChatGraphProvenance::installed($host, $entry);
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
