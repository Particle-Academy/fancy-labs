<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use JsonException;
use RuntimeException;

/** Identity is necessary but is never, by itself, evidence of execution. */
final class TeachersAidCandidate
{
    public static function selected(): array
    {
        $entry = (new CandidateInstaller)->state()[TeachersAidChecks::REPO] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'host-path' || ($entry['ecosystem'] ?? null) !== 'packagist'
            || ($entry['name'] ?? null) !== TeachersAidChecks::NAME || ! is_string($entry['path'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1) {
            throw new RuntimeException('Teachers-aid requires an installed, verifiable Composer candidate.');
        }
        $root = rtrim((string) config('lab.laravel_host.root'), '/\\').'/candidates';
        if ((new SafePaths($root))->contained($entry['path']) === null
            || ($entry['artifact'] ?? null) !== (new FixtureCandidateHistory($root))->snapshot($entry)) {
            throw new RuntimeException('The Teachers-aid retained candidate is outside its store or its artifact changed.');
        }
        $manifest = self::read($entry['path'].'/composer.json');
        if (($manifest['name'] ?? null) !== TeachersAidChecks::NAME) {
            throw new RuntimeException('The Teachers-aid candidate manifest has the wrong package identity.');
        }
        $files = AdvisorProvenance::files($entry['path']);

        return array_replace($entry, ['files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))]);
    }

    public static function verifyHost(string $host, array $selected): void
    {
        $current = self::selected();
        foreach (['name', 'commit', 'path', 'version', 'artifact', 'files', 'tree_sha256'] as $field) {
            if (($selected[$field] ?? null) !== ($current[$field] ?? null)) {
                throw new RuntimeException('The Teachers-aid selection changed during capture.');
            }
        }
        $package = $host.'/vendor/particle-academy/teachers-aid';
        if ((new SafePaths($host))->contained($package) === null || AdvisorProvenance::files($package) !== $selected['files']) {
            throw new RuntimeException('The installed Teachers-aid bytes differ from the selected artifact.');
        }
        $lock = self::read($host.'/composer.lock');
        $installed = self::read($host.'/vendor/composer/installed.json');
        $locked = self::one([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])]);
        $record = self::one($installed['packages'] ?? []);
        foreach (['version', 'source', 'dist'] as $field) {
            if (($locked[$field] ?? null) !== ($record[$field] ?? null)) {
                throw new RuntimeException('Teachers-aid lock and installed metadata disagree.');
            }
        }
        if (! is_string($locked['version'] ?? null) || $locked['version'] === '' || ($locked['dist']['type'] ?? null) !== 'path'
            || ! is_string($locked['dist']['url'] ?? null) || realpath($locked['dist']['url']) !== realpath($selected['path'])) {
            throw new RuntimeException('The Teachers-aid host resolved a release or another path instead of its selected candidate.');
        }
        $marker = self::read($host.'/lab-candidates.json')[TeachersAidChecks::REPO] ?? [];
        if (($marker['name'] ?? null) !== TeachersAidChecks::NAME || ($marker['kind'] ?? null) !== 'composer'
            || ($marker['commit'] ?? null) !== $selected['commit'] || ($marker['tree_sha256'] ?? null) !== $selected['tree_sha256']
            || ! is_string($marker['path'] ?? null) || realpath($marker['path']) !== realpath($selected['path'])) {
            throw new RuntimeException('The Teachers-aid host marker does not bind the exact selected commit, path and source bytes.');
        }
    }

    public static function read(string $file): array
    {
        $limit = (int) config('lab.laravel_host.teachers_receipt_bytes', 1048576);
        clearstatcache(true, $file);
        if ($limit < 1 || is_link($file) || ! is_file($file) || filesize($file) > $limit) {
            throw new RuntimeException('A Teachers-aid receipt is missing, linked or exceeds its configured bound.');
        }
        try {
            $value = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('A Teachers-aid receipt is malformed JSON.', previous: $error);
        }
        if (! is_array($value)) {
            throw new RuntimeException('A Teachers-aid receipt is not an object.');
        }

        return $value;
    }

    private static function one(array $packages): array
    {
        $matches = array_values(array_filter($packages, static fn (mixed $package): bool => is_array($package) && ($package['name'] ?? null) === TeachersAidChecks::NAME));
        if (count($matches) !== 1) {
            throw new RuntimeException('Each Composer record must name exactly one Teachers-aid install.');
        }

        return $matches[0];
    }
}
