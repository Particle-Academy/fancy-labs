<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The Node host project of cowork-node-v1: what a consumer's Node server
 * installs to run co-work sessions, and nothing else.
 *
 * - `package.json` names the packed fancy-cowork-js candidate as a `file:`
 *   tarball (`lab:install-candidate fancy-cowork-js <sha>`, packed only, never
 *   installed into the lab). The package has no runtime dependencies, so npm
 *   adds nothing it was not asked for.
 * - `lab-candidates.json` names the tarball's commit and integrity, in the
 *   shape UsedPackages::projectUsage() credits a tarball candidate from.
 * - `node-host.mjs` is lanes/cowork/node-host.mjs, copied in so its bare import
 *   resolves from THIS project's node_modules.
 *
 * Separate from the browser fixture (CoworkFixture) on purpose: the Laravel
 * lanes' fixture key does not move when the Node leg does, and a Laravel run
 * needs no fancy-cowork-js candidate. Built once per key and read-only after;
 * `.host.json` is written LAST.
 */
class CoworkNodeHost
{
    public const REPO = 'fancy-cowork-js';

    private const FORMAT = 1;

    /** The host sources copied in, relative to lanes/cowork. */
    private const SOURCES = ['node-host.mjs'];

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.cowork.root'), '/\\');
    }

    /** @return array{name:string, commit:string, tarball:string, integrity:string, version:?string}|null the packed candidate */
    public function candidate(): ?array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state[self::REPO] ?? null;
        $name = CoworkPackages::find(self::REPO)['name'] ?? '';
        if (! is_array($c) || ($c['kind'] ?? null) !== 'fixture-tarball' || ! is_string($c['tarball'] ?? null) || ! is_string($c['integrity'] ?? null)
            || strtolower((string) ($c['name'] ?? '')) !== $name) {
            return null;
        }

        return ['name' => $name, 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
            'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
    }

    public function key(): string
    {
        $sources = [];
        foreach (self::SOURCES as $source) {
            $sources[$source] = hash_file('sha256', base_path('lanes/cowork/'.$source));
        }
        $c = $this->candidate();

        return substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'candidate' => $c === null ? null : ['commit' => $c['commit'], 'integrity' => $c['integrity']], 'sources' => $sources])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/node-host/'.$this->key();
    }

    /**
     * The built host project, building it first when its key has none.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        if ($this->candidate() === null) {
            throw new RuntimeException('No fancy-cowork-js candidate is installed for the Node host: run `php artisan lab:install-candidate fancy-cowork-js <sha>`.');
        }
        File::ensureDirectoryExists($this->root().'/node-host');
        $lock = fopen($this->root().'/node-host.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the cowork Node host build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/.host.json') ? json_decode((string) file_get_contents($dir.'/.host.json'), true) : null;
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
        foreach (self::SOURCES as $source) {
            File::copy(base_path('lanes/cowork/'.$source), $dir.'/'.$source);
        }
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-cowork-node-host', 'private' => true, 'type' => 'module',
            'dependencies' => [$c['name'] => 'file:'.str_replace('\\', '/', $c['tarball'])]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $say('cowork node host: npm install');
        $t = microtime(true);
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--no-audit', '--no-fund', '--ignore-scripts'], $dir, KitProcessEnv::make($dir.'/unused.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::put($dir.'/build.log', "### npm install\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed('npm install', $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
        }

        // Read back: node_modules must hold exactly the tarball packed from the commit.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        $installed = $hidden['packages']['node_modules/'.$c['name']]['integrity'] ?? null;
        if ($installed !== $c['integrity']) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', self::REPO.': node_modules holds integrity '.($installed ?? 'none').", not the packed {$c['integrity']} (commit {$c['commit']}).");
        }
        File::put($dir.'/lab-candidates.json', json_encode([self::REPO => ['name' => $c['name'], 'commit' => $c['commit'], 'tarball' => $c['tarball'], 'integrity' => $c['integrity']]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $info = ['key' => basename($dir), 'candidate' => $c, 'built_at' => now()->toIso8601String(), 'timings_s' => ['npm install' => round(microtime(true) - $t, 1)]];
        File::put($dir.'/.host.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/node-host/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
