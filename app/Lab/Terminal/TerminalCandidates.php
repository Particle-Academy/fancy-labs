<?php

declare(strict_types=1);

namespace App\Lab\Terminal;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\NpmCandidateEntries;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;

/** Verify explicitly selected retained artifacts without changing the registry or bytes. */
final class TerminalCandidates
{
    public function selected(string $focus, array $requested = []): array
    {
        $required = match ($focus) {
            'host' => ['fancy-term-host'],
            'pty' => ['fancy-pty'],
            'both' => array_values(TerminalPackages::ROLES),
            default => throw new RuntimeException('Unknown terminal test focus.'),
        };
        $requested = $requested === [] ? $required : $requested;
        if (array_diff($required, $requested) !== [] || count($requested) !== count(array_unique($requested))
            || array_diff($requested, array_values(TerminalPackages::ROLES)) !== []) {
            throw new RuntimeException('The terminal selection must include its required root and only named terminal packages.');
        }
        $state = (new CandidateInstaller)->state();
        $config = TerminalPackages::config();
        if ($config['max_packed_files'] <= 0 || $config['max_packed_bytes'] <= 0) {
            throw new RuntimeException('The terminal packed-artifact bounds must be positive.');
        }
        $result = [];
        foreach ($requested as $repo) {
            $entry = $state[$repo] ?? null;
            $name = TerminalPackages::find($repo)['name'];
            if (! is_array($entry) || ($entry['ecosystem'] ?? null) !== 'npm' || ($entry['kind'] ?? null) !== 'fixture-tarball'
                || ($entry['name'] ?? null) !== $name || ! is_string($entry['commit'] ?? null)
                || preg_match('/^[0-9a-f]{40}$/D', $entry['commit']) !== 1 || ! is_string($entry['version'] ?? null)
                || ! is_string($entry['tarball'] ?? null) || ! is_file($entry['tarball']) || ! is_string($entry['integrity'] ?? null)) {
                throw new RuntimeException("The selected terminal package {$repo} has no complete retained artifact.");
            }
            $history = new FixtureCandidateHistory($config['root']);
            if (($entry['artifact'] ?? null) !== $history->snapshot($entry)
                || filesize($entry['tarball']) > $config['max_packed_bytes']
                || ! hash_equals('sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true)), $entry['integrity'])) {
                throw new RuntimeException("The selected terminal package {$repo} differs from its retained artifact.");
            }
            $archive = new PharData($entry['tarball']);
            $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
            $files = [];
            $folded = [];
            $bytes = 0;
            foreach (new RecursiveIteratorIterator($archive) as $file) {
                $path = str_replace('\\', '/', $file->getPathname());
                $relative = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
                $parts = explode('/', $relative);
                if (! $file->isFile() || $file->isLink() || $relative === ''
                    || array_intersect($parts, ['', '.', '..', 'node_modules']) !== []
                    || preg_match('~[:\x00-\x1f\x7f]~', $relative) === 1 || isset($folded[strtolower($relative)])) {
                    throw new RuntimeException('The terminal artifact has an unsafe or duplicate packed entry.');
                }
                $bytes += $file->getSize();
                if (count($files) >= $config['max_packed_files'] || $bytes > $config['max_packed_bytes']) {
                    throw new RuntimeException('The terminal artifact exceeds its configured packed-file bounds.');
                }
                $folded[strtolower($relative)] = true;
                $files[$relative] = hash('sha256', $file->getContent());
            }
            NpmCandidateEntries::assertPacked(dirname($entry['tarball']), ['filename' => basename($entry['tarball']),
                'integrity' => $entry['integrity'], 'name' => $name, 'version' => $entry['version']], $name);
            ksort($files, SORT_STRING);
            $role = array_search($repo, TerminalPackages::ROLES, true);
            $result[$role] = array_intersect_key($entry, array_flip(['name', 'commit', 'version', 'tarball', 'integrity', 'artifact']))
                + ['repo' => $repo, 'files' => $files];
        }

        return $result;
    }
}
