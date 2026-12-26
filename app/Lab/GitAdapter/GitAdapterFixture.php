<?php

declare(strict_types=1);

namespace App\Lab\GitAdapter;

use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * One provider's Node fixture for the `git-adapter` benchmark: what a
 * consumer's project installs. `package.json` names the packed adapter
 * candidate (fancy-git-<provider>-js) as a `file:` tarball, and the packed
 * fancy-git-js candidate when one is installed (otherwise npm installs the
 * core release the adapter's peer range resolves, as it would for a consumer).
 * The lab's own node_modules is never touched.
 *
 * Built once per key (the provider and the candidates' commits and
 * integrities); `.fixture.json` is written LAST.
 */
class GitAdapterFixture
{
    private const FORMAT = 1;

    public const MARKER = '.fixture.json';

    public function __construct(private readonly string $provider, private readonly ?string $root = null)
    {
        if (! in_array($provider, GitAdapterPackages::PROVIDERS, true)) {
            throw new RuntimeException("No git-adapter provider {$provider}.");
        }
    }

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.git_adapter.root'), '/\\');
    }

    /** @return array<string, array{name:string, commit:string, tarball:string, integrity:string, version:?string}> */
    public function candidates(): array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $out = [];
        foreach (GitAdapterPackages::reposFor($this->provider, 'fixture') as $repo) {
            $c = $state[$repo] ?? null;
            if (is_array($c) && ($c['kind'] ?? null) === 'fixture-tarball' && is_string($c['tarball'] ?? null) && is_string($c['integrity'] ?? null)) {
                $out[$repo] = ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
                    'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
            }
        }

        return $out;
    }

    public function key(): string
    {
        return $this->provider.'-'.substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'provider' => $this->provider,
            'candidates' => array_map(static fn (array $c): array => ['commit' => $c['commit'], 'integrity' => $c['integrity']], $this->candidates())])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/fixture/'.$this->key();
    }

    /** @return array<string,mixed> */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        $adapter = GitAdapterPackages::adapter($this->provider, 'fixture');
        if (! isset($this->candidates()[$adapter])) {
            throw new RuntimeException("No {$adapter} candidate is installed: run `php artisan lab:install-candidate {$adapter} <sha>`.");
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture-'.$this->provider.'.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the git-adapter fixture build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/'.self::MARKER) ? json_decode((string) file_get_contents($dir.'/'.self::MARKER), true) : null;
            if (is_array($info)) {
                LabGc::touch($dir);

                return $info + ['dir' => $dir, 'built_now' => false];
            }

            return $this->build($dir, $say) + ['dir' => $dir, 'built_now' => true];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,mixed> */
    private function build(string $dir, callable $say): array
    {
        $candidates = $this->candidates();
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);
        $dependencies = [];
        foreach ($candidates as $c) {
            $dependencies[$c['name']] = 'file:'.str_replace('\\', '/', $c['tarball']);
        }
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-git-adapter-'.$this->provider.'-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => $dependencies], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $say("git-adapter {$this->provider} fixture: npm install");
        $t = microtime(true);
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--no-audit', '--no-fund'], $dir,
            KitProcessEnv::make($dir.'/unused.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::append($dir.'/build.log', "\n### npm install\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed('npm install', $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
        }

        // Read back: node_modules must hold exactly the tarballs packed from the commits.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        foreach ($candidates as $repo => $c) {
            $installed = $hidden['packages']['node_modules/'.$c['name']]['integrity'] ?? null;
            if ($installed !== $c['integrity']) {
                throw new KitHostBuildFailed('read back', $dir.'/build.log', "{$repo}: node_modules holds integrity ".($installed ?? 'none').", not the packed {$c['integrity']} (commit {$c['commit']}).");
            }
        }

        $info = ['key' => basename($dir), 'provider' => $this->provider, 'candidates' => $candidates, 'built_at' => now()->toIso8601String(),
            'timings_s' => ['npm install' => round(microtime(true) - $t, 1)]];
        File::put($dir.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/'.$this->provider.'-*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
