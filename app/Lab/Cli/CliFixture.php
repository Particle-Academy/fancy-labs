<?php

declare(strict_types=1);

namespace App\Lab\Cli;

use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `cli` benchmark's fixture project: the packed fancy-cli candidate,
 * installed the way a consumer's `npx` would install it, and nothing else.
 *
 * `package.json` names the tarball `lab:install-candidate fancy-ui-cli <sha>`
 * packed (App\Lab\Sidecar\SidecarCandidates) as a `file:` dependency. fancy-cli
 * has no runtime dependencies, so the install adds no third-party code; that is
 * read back rather than assumed (the fixture's lockfile must hold the CLI and
 * nothing else). The lab's own node_modules is never touched.
 *
 * Built once per key (the candidate's commit and integrity, and the format)
 * and read-only after. `.fixture.json` is written LAST: a directory without it
 * is a build that did not finish, and is rebuilt.
 */
class CliFixture
{
    public const REPO = 'fancy-ui-cli';

    private const FORMAT = 1;

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.cli.root'), '/\\');
    }

    /** @return array{name:string, commit:string, tarball:string, integrity:string, version:?string}|null the packed candidate */
    public function candidate(): ?array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state[self::REPO] ?? null;
        if (! is_array($c) || ($c['kind'] ?? null) !== 'fixture-tarball' || ! is_string($c['tarball'] ?? null) || ! is_string($c['integrity'] ?? null)) {
            return null;
        }

        return ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
            'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
    }

    public function key(): string
    {
        $c = $this->candidate();

        return substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'commit' => $c['commit'] ?? null, 'integrity' => $c['integrity'] ?? null])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/fixture/'.$this->key();
    }

    /**
     * The built fixture, building it first when its key has none.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        if ($this->candidate() === null) {
            throw new RuntimeException('No fancy-ui-cli candidate is installed: run `php artisan lab:install-candidate fancy-ui-cli <sha>`.');
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the cli fixture build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/.fixture.json') ? json_decode((string) file_get_contents($dir.'/.fixture.json'), true) : null;
            if (is_array($info)) {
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
        $c = (array) $this->candidate();
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-cli-fixture', 'private' => true,
            'dependencies' => [$c['name'] => 'file:'.str_replace('\\', '/', $c['tarball'])]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $say('cli fixture: npm install');
        $t = microtime(true);
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--no-audit', '--no-fund'], $dir, KitProcessEnv::make($dir.'/unused.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::append($dir.'/build.log', "\n### npm install\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed('npm install', $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
        }

        // Read back: node_modules holds exactly the tarball packed from the commit, and nothing else.
        $lock = json_decode((string) @file_get_contents($dir.'/package-lock.json'), true)['packages'] ?? [];
        $installed = $lock['node_modules/'.$c['name']]['integrity'] ?? null;
        if ($installed !== $c['integrity']) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'fancy-ui-cli: node_modules holds integrity '.($installed ?? 'none').", not the packed {$c['integrity']} (commit {$c['commit']}).");
        }
        $others = array_values(array_filter(array_keys($lock), static fn (string $k): bool => $k !== '' && $k !== 'node_modules/'.$c['name']));
        if ($others !== []) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'the fixture installed more than the CLI: '.implode(', ', array_slice($others, 0, 8)));
        }
        if (! is_file($dir.'/node_modules/'.$c['name'].'/dist/index.js')) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'the installed tarball has no dist/index.js (its bin).');
        }

        $info = [
            'key' => basename($dir),
            'candidate' => $c,
            'built_at' => now()->toIso8601String(),
            'timings_s' => ['npm install' => round(microtime(true) - $t, 1)],
        ];
        File::put($dir.'/.fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
