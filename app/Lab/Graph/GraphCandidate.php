<?php

declare(strict_types=1);

namespace App\Lab\Graph;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use App\Lab\Sidecar\SidecarCandidates;
use FilesystemIterator;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/** Shared verification of selected graph peers and their exact packed bytes. */
abstract class GraphCandidate
{
    protected const LABEL = 'adapter';

    public static function selected(): ?array
    {
        $entry = (new CandidateInstaller)->state()[static::REPO] ?? null;
        if ($entry === null) {
            return null;
        }
        if (! is_array($entry)) {
            throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'The selected graph adapter is malformed; published fallback refused.'));
        }

        return static::verify($entry);
    }

    public static function verify(array $entry): array
    {
        $tarball = $entry['tarball'] ?? null;
        if (($entry['ecosystem'] ?? null) !== 'npm' || ($entry['kind'] ?? null) !== 'fixture-tarball'
            || ($entry['name'] ?? null) !== static::NAME || ! is_string($entry['commit'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', $entry['commit']) !== 1
            || ! is_string($tarball) || ! is_file($tarball) || ! is_string($entry['integrity'] ?? null)
            || ! hash_equals('sha512-'.base64_encode(hash_file('sha512', $tarball, true)), $entry['integrity'])) {
            throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'The selected graph adapter is missing or differs from its packed integrity; published fallback refused.'));
        }
        $history = new FixtureCandidateHistory((new SidecarCandidates)->root(static::REPO));
        if (($entry['artifact'] ?? null) !== $history->snapshot($entry)) {
            throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'The selected graph adapter has no verified retained artifact; published fallback refused.'));
        }
        try {
            $archive = new PharData($tarball);
            $manifest = json_decode($archive['package/package.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'Cannot read the selected graph adapter manifest.'), previous: $error);
        }
        if (($manifest['name'] ?? null) !== static::NAME || ! is_string($manifest['version'] ?? null)
            || $manifest['version'] !== ($entry['version'] ?? null)) {
            throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'The selected graph adapter name/version differs from its packed manifest.'));
        }

        return ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => static::NAME, 'commit' => $entry['commit'],
            'tarball' => $tarball, 'integrity' => $entry['integrity'], 'version' => $entry['version'], 'artifact' => $entry['artifact']];
    }

    public static function fingerprint(?array $entry): ?array
    {
        return $entry === null ? null : array_intersect_key($entry, array_flip(['commit', 'integrity', 'version', 'artifact']));
    }

    /** @return array<string,string> Safe packed files, never links or nested installed packages. */
    public static function files(array $entry): array
    {
        $entry = static::verify($entry);
        $archive = new PharData($entry['tarball']);
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        $files = [];
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
            $parts = explode('/', $relative);
            if (! $file->isFile() || $file->isLink() || $relative === '' || in_array('', $parts, true)
                || in_array('.', $parts, true) || in_array('..', $parts, true)
                || preg_match('~[:\x00-\x1f]~', $relative) || $parts[0] === 'node_modules') {
                throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'An unsafe packed graph adapter entry prevents a private fixture.'));
            }
            $files[$relative] = $file->getContent();
        }
        if (! isset($files['package.json'])) {
            throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'The packed graph adapter has no package.json.'));
        }

        return $files;
    }

    public static function verifyInstalled(string $runtime, array $entry): void
    {
        $entry = static::verify($entry);
        $root = $runtime.'/node_modules/'.static::NAME;
        if ((new SafePaths($runtime))->contained($root) === null || ! is_dir($root)) {
            throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'The selected graph adapter leaves its private fixture.'));
        }
        // The driver reports executed package names. A nested copy could execute
        // instead of the verified top-level candidate and falsely claim its SHA.
        $expected = str_replace('\\', '/', $root.'/package.json');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($runtime.'/node_modules', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getFilename() !== 'package.json') {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            if (str_ends_with($path, '/node_modules/'.static::NAME.'/package.json') && $path !== $expected) {
                throw new RuntimeException('The selected graph '.static::LABEL.' has multiple installed copies; name-only coverage cannot identify its executed commit.');
            }
        }
        $safe = new SafePaths($root);
        foreach (static::files($entry) as $relative => $bytes) {
            $file = $root.'/'.$relative;
            if ($safe->contained($file) === null || ! is_file($file)
                || ! hash_equals(hash('sha256', $bytes), (string) hash_file('sha256', $file))) {
                throw new RuntimeException(str_replace('graph adapter', 'graph '.static::LABEL, 'The installed graph adapter differs from its packed bytes: ').$relative);
            }
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = is_file($runtime.'/'.$file) ? json_decode((string) file_get_contents($runtime.'/'.$file), true) : null;
            $installed = $lock['packages']['node_modules/'.static::NAME] ?? null;
            if (! is_array($installed) || ($installed['integrity'] ?? null) !== $entry['integrity']
                || ($installed['version'] ?? null) !== $entry['version']) {
                throw new RuntimeException('The private graph fixture ledger does not hold the selected adapter: '.$file);
            }
        }
    }
}
