<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use JsonException;
use RuntimeException;

/** Identity facts only. These checks do not by themselves establish execution or grant credit. */
final class FmsHttpCandidate
{
    public static function selected(): array
    {
        $entry = (new CandidateInstaller)->state()[FmsHttpChecks::REPO] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'host-path' || ($entry['ecosystem'] ?? null) !== 'packagist'
            || ($entry['name'] ?? null) !== FmsHttpChecks::NAME || ! is_string($entry['path'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1) {
            throw new RuntimeException('FMS requires an installed exact laravel-feature-management-system candidate.');
        }
        try {
            $root = rtrim((string) config('lab.laravel_host.root'), '/\\').'/candidates';
            if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory($root))->snapshot($entry)) {
                throw new RuntimeException('retained artifact changed');
            }
            $manifest = self::read($entry['path'].'/composer.json');
            if (($manifest['name'] ?? null) !== FmsHttpChecks::NAME) {
                throw new RuntimeException('manifest identity differs');
            }
            $files = AdvisorProvenance::files($entry['path']);
        } catch (RuntimeException $error) {
            throw new RuntimeException('FMS candidate provenance refused: '.$error->getMessage(), previous: $error);
        }

        return array_replace($entry, ['files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))]);
    }

    public static function verify(string $host, array $selected): void
    {
        $current = self::selected();
        foreach (['commit', 'name', 'path', 'version', 'artifact', 'tree_sha256', 'files'] as $key) {
            if (($selected[$key] ?? null) !== $current[$key]) {
                throw new RuntimeException('The FMS selection changed after capture.');
            }
        }
        $installed = $host.'/vendor/particle-academy/laravel-fms';
        if ((new SafePaths($host))->contained($installed) === null || AdvisorProvenance::files($installed) !== $selected['files']) {
            throw new RuntimeException('Installed FMS bytes differ from the retained candidate.');
        }
        $lock = self::read($host.'/composer.lock');
        $installedJson = self::read($host.'/vendor/composer/installed.json');
        $locked = self::one([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])]);
        $recorded = self::one($installedJson['packages'] ?? []);
        foreach (['version', 'source', 'dist'] as $key) {
            if (($locked[$key] ?? null) !== ($recorded[$key] ?? null)) {
                throw new RuntimeException('FMS lock and installed metadata disagree.');
            }
        }
        $source = $locked['dist']['url'] ?? null;
        if (! is_string($locked['version'] ?? null) || $locked['version'] === '' || ($locked['dist']['type'] ?? null) !== 'path'
            || ! is_string($source) || realpath($source) !== realpath($selected['path'])) {
            throw new RuntimeException('The FMS host resolved a release instead of its selected retained path.');
        }
        $marker = self::read($host.'/lab-candidates.json')[FmsHttpChecks::REPO] ?? [];
        if (($marker['name'] ?? null) !== FmsHttpChecks::NAME || ($marker['kind'] ?? null) !== 'composer'
            || ($marker['commit'] ?? null) !== $selected['commit'] || ! is_string($marker['path'] ?? null)
            || realpath($marker['path']) !== realpath($selected['path'])) {
            throw new RuntimeException('The FMS host does not record the selected commit and retained path.');
        }
    }

    public static function read(string $file): array
    {
        $limit = (int) config('lab.laravel_host.fms_receipt_bytes', 1048576);
        clearstatcache(true, $file);
        if ($limit < 1 || is_link($file) || ! is_file($file) || filesize($file) > $limit) {
            throw new RuntimeException('An FMS metadata or receipt file is missing, linked or exceeds its configured bound.');
        }
        try {
            $value = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('An FMS metadata or receipt contains malformed JSON.', previous: $error);
        }
        if (! is_array($value)) {
            throw new RuntimeException('An FMS metadata or receipt is not an object.');
        }

        return $value;
    }

    private static function one(array $packages): array
    {
        $found = array_values(array_filter($packages, static fn (mixed $package): bool => is_array($package) && ($package['name'] ?? null) === FmsHttpChecks::NAME));
        if (count($found) !== 1) {
            throw new RuntimeException('Exactly one FMS package is required in each Composer record.');
        }

        return $found[0];
    }
}
