<?php

declare(strict_types=1);

namespace App\Lab\Template;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;

/** One retained commit supplies both expression runtimes, only when selected. */
final class ExpressionCandidate
{
    public const REPO = 'fancy-expr';

    public const COMPOSER = 'particle-academy/fancy-expr';

    public const NPM = '@particle-academy/fancy-expr';

    public static function selected(): ?array
    {
        $entry = (new CandidateInstaller)->state()[self::REPO] ?? null;
        if ($entry === null) {
            return null;
        }
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'host-path' || ($entry['ecosystem'] ?? null) !== 'packagist'
            || ($entry['name'] ?? null) !== self::COMPOSER || ! is_string($entry['path'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || preg_match('/^\d+\.\d+\.\d+$/D', (string) ($entry['version'] ?? '')) !== 1) {
            throw new RuntimeException('The fancy-expr candidate is not a verifiable retained tree; release fallback refused.');
        }
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory(rtrim((string) config('lab.template.root'), '/\\').'/candidates'))->snapshot($entry)) {
            throw new RuntimeException('The fancy-expr candidate bytes changed; release fallback refused.');
        }
        $npm = $entry['npm'] ?? null;
        if (! is_array($npm) || ($npm['name'] ?? null) !== self::NPM || ($npm['version'] ?? null) !== $entry['version']
            || ! is_string($npm['tarball'] ?? null) || ! is_file($npm['tarball'])
            || ($npm['integrity'] ?? null) !== 'sha512-'.base64_encode(hash_file('sha512', $npm['tarball'], true))) {
            throw new RuntimeException('The fancy-expr npm companion is missing or differs from its retained integrity.');
        }
        $manifest = json_decode((new PharData($npm['tarball']))['package/package.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['name'] ?? null) !== self::NPM || ($manifest['version'] ?? null) !== $entry['version']) {
            throw new RuntimeException('The fancy-expr npm companion manifest differs from the selected candidate.');
        }
        $files = AdvisorProvenance::files($entry['path']);

        return array_replace($entry, ['files' => $files, 'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))]);
    }

    public static function fingerprint(?array $selected): ?array
    {
        return $selected === null ? null : ['commit' => $selected['commit'], 'tree_sha256' => $selected['tree_sha256'], 'integrity' => $selected['npm']['integrity']];
    }

    public static function composerRecord(array $selected): array
    {
        return ['name' => self::COMPOSER, 'kind' => 'composer', 'commit' => $selected['commit'], 'path' => $selected['path'],
            'version' => $selected['version'], 'tree_sha256' => $selected['tree_sha256']];
    }

    public static function npmRecord(array $selected): array
    {
        return array_replace($selected['npm'], ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => self::NPM, 'commit' => $selected['commit']]);
    }

    public static function verifyPhp(string $host, array $used, array $selected): void
    {
        if ((array_column($used, 'reference', 'repo')[self::REPO] ?? null) !== $selected['commit']) {
            throw new RuntimeException('The run did not load the selected fancy-expr commit '.$selected['commit'].'.');
        }
        if (AdvisorProvenance::files($host.'/vendor/'.self::COMPOSER) !== $selected['files']) {
            throw new RuntimeException('The installed fancy-expr bytes differ from the selected candidate.');
        }
        self::verifySelection($selected);
    }

    public static function verifySelection(?array $selected): void
    {
        if (self::fingerprint($selected) !== self::fingerprint(self::selected())) {
            throw new RuntimeException('The fancy-expr selection changed during the run.');
        }
    }

    public static function verifyReceipt(array $summary, array $used, bool $browser = false): void
    {
        $record = $summary['selected_expr'] ?? null;
        $selected = self::selected();
        if (self::fingerprint($selected) !== $record) {
            throw new RuntimeException('The fancy-expr selection changed before usage was persisted.');
        }
        if ($selected !== null) {
            self::verifyPhp($summary['project_dir'], $used, $selected);
            if ($browser) {
                if (! is_string($summary['expression_fixture'] ?? null)) {
                    throw new RuntimeException('The template builder has no captured fancy-expr fixture.');
                }
                self::verifyNpm($summary['expression_fixture'], $selected);
            }
        }
    }

    /** Read both ledgers and every packed byte; a nested released copy is refused. */
    public static function verifyNpm(string $host, array $selected): void
    {
        $record = self::npmRecord($selected);
        $root = $host.'/node_modules/'.self::NPM;
        if ((new SafePaths($host))->contained($root) === null) {
            throw new RuntimeException('The installed fancy-expr leaves its isolated host.');
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode((string) @file_get_contents($host.'/'.$file), true) ?: [];
            $found = false;
            foreach ($lock['packages'] ?? [] as $path => $package) {
                if (! str_ends_with($path, 'node_modules/'.self::NPM)) {
                    continue;
                }
                if ($path !== 'node_modules/'.self::NPM || ($package['integrity'] ?? null) !== $record['integrity'] || ($package['version'] ?? null) !== $record['version']) {
                    throw new RuntimeException('The fancy-expr dependency constraints did not resolve the selected artifact: '.$file);
                }
                $found = true;
            }
            if (! $found) {
                throw new RuntimeException('The npm ledger has no selected fancy-expr artifact: '.$file);
            }
        }
        $archive = new PharData($record['tarball']);
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        $expected = [];
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (! str_starts_with($path, $prefix) || ! $file->isFile() || $file->isLink()) {
                throw new RuntimeException('Unsupported fancy-expr packed entry.');
            }
            $relative = substr($path, strlen($prefix));
            $expected[$relative] = hash('sha256', $file->getContent());
            if ((new SafePaths($root))->contained($root.'/'.$relative) === null || ! is_file($root.'/'.$relative)
                || hash_file('sha256', $root.'/'.$relative) !== hash('sha256', $file->getContent())) {
                throw new RuntimeException('The installed fancy-expr bytes differ from the packed candidate: '.$relative);
            }
        }
        ksort($expected);
        if (AdvisorProvenance::files($root) !== $expected) {
            throw new RuntimeException('The installed fancy-expr file inventory differs from the packed candidate.');
        }
        self::verifySelection($selected);
    }

    public static function npmUsage(string $host, array $loaded, array $state, ?array $selected): array
    {
        unset($state[self::REPO]);
        if ($selected !== null) {
            self::verifyNpm($host, $selected);
            $state[self::REPO] = self::npmRecord($selected);
        }

        return UsedPackages::fromLabNpm($host, $loaded, $state);
    }
}
