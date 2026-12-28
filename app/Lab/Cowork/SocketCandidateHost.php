<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\RetainedNpmCandidate;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PharData;
use RuntimeException;

/** A packed server and optional bridge in their own consumer dependency tree. */
final class SocketCandidateHost
{
    public function __construct(private readonly string $dir, private readonly string $commit, private readonly array $selected) {}

    public function ensure(): array
    {
        SocketCandidates::assertCurrent($this->selected);
        if (is_file($this->dir.'/.socket-host.json')) {
            return $this->verify(json_decode((string) file_get_contents($this->dir.'/.socket-host.json'), true, flags: JSON_THROW_ON_ERROR));
        }
        if (is_dir($this->dir)) {
            (new SafePaths(dirname($this->dir)))->delete($this->dir);
        }
        File::ensureDirectoryExists($this->dir);
        $server = $this->selected['fancy-sockets'] ?? (new SidecarCandidates)->install('fancy-sockets', $this->commit);
        if (! isset($server['artifact'])) {
            $server['artifact'] = (new FixtureCandidateHistory(rtrim((string) config('lab.cowork.root'), '/\\').'/candidates'))->snapshot($server);
        }
        $manifest = json_decode((new PharData($server['tarball']))['package/package.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if (isset($this->selected['fancy-ws']) && ! isset($manifest['dependencies']['@particle-academy/fancy-ws'])) {
            throw new RuntimeException('The configured socket server does not depend on fancy-ws. Select a compatible fancy-sockets candidate or configure its compatible commit; no bridge credit was earned.');
        }
        $entries = ['fancy-sockets' => $server, ...$this->selected];
        // A consumer needs the selected artifact identity, not its complete
        // nested restore history or operator metadata.
        $entries = array_map(static fn (array $entry): array => array_intersect_key($entry,
            array_flip(['ecosystem', 'kind', 'name', 'version', 'commit', 'tarball', 'integrity', 'artifact'])), $entries);
        $dependencies = [];
        foreach ($entries as $entry) {
            $dependencies[$entry['name']] = 'file:'.str_replace('\\', '/', $entry['tarball']);
        }
        File::put($this->dir.'/package.json', json_encode(['private' => true, 'type' => 'module', 'dependencies' => $dependencies], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $install = Process::path($this->dir)->timeout((int) config('lab.cowork.sockets.build_timeout_seconds', 900))
            ->env(KitProcessEnv::make(':memory:', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true']))
            ->run([(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund']);
        if (! $install->successful()) {
            throw new RuntimeException('The selected socket artifacts cannot resolve against the server constraints: '.substr($install->errorOutput(), -1000));
        }
        File::put($this->dir.'/lab-candidates.json', json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $record = ['selection' => SocketCandidates::fingerprint($this->selected), 'entries' => $entries];
        $this->verify($record);
        File::put($this->dir.'/.socket-host.json', json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $record;
    }

    public function cli(): string
    {
        return $this->dir.'/node_modules/@particle-academy/fancy-sockets/dist/cli.js';
    }

    public function verified(): array
    {
        if (! is_file($this->dir.'/.socket-host.json')) {
            throw new RuntimeException('The selected socket host is missing; no install or rebuild is allowed while persisting usage.');
        }

        return $this->verify(json_decode((string) file_get_contents($this->dir.'/.socket-host.json'), true, flags: JSON_THROW_ON_ERROR));
    }

    private function verify(array $record): array
    {
        SocketCandidates::assertCurrent($this->selected);
        if (($record['selection'] ?? null) !== SocketCandidates::fingerprint($this->selected) || ! is_array($record['entries'] ?? null)) {
            throw new RuntimeException('The socket host cache does not describe the selected candidate artifacts.');
        }
        $expectedKeys = array_unique(['fancy-sockets', ...array_keys($this->selected)]);
        if (count($record['entries']) !== count($expectedKeys) || array_diff($expectedKeys, array_keys($record['entries'])) !== []
            || json_decode((string) @file_get_contents($this->dir.'/lab-candidates.json'), true) !== $record['entries']) {
            throw new RuntimeException('The socket host candidate ledger differs from its verified cache record.');
        }
        foreach ($record['entries'] as $repo => $entry) {
            $root = rtrim((string) config('lab.cowork.root'), '/\\').'/candidates';
            if (! is_array($entry) || ($entry['artifact'] ?? null) !== (new FixtureCandidateHistory($root))->snapshot($entry)) {
                throw new RuntimeException('The socket host retained artifact changed.');
            }
            RetainedNpmCandidate::verifyInstalled($this->dir, $entry);
            if (isset($this->selected[$repo]) && RetainedNpmCandidate::fingerprint($entry) !== RetainedNpmCandidate::fingerprint($this->selected[$repo])) {
                throw new RuntimeException('The socket host contains a different candidate selection.');
            }
        }
        if (! isset($record['entries']['fancy-sockets']) || ($record['entries']['fancy-sockets']['commit'] ?? null) !== $this->commit
            || ! is_file($this->cli())) {
            throw new RuntimeException('The socket host has no verified server CLI at the requested commit.');
        }

        return $record;
    }
}
