<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteHost;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `cowork` benchmark's browser app: what a consumer's frontend installs to
 * run a co-work session.
 *
 * - `package.json` names the packed candidates of agent-integrations and
 *   fancy-query as `file:` tarballs, read from the kit site project's
 *   candidates (CoworkPackages::SITE_PROJECT explains why). Installed with
 *   --legacy-peer-deps, so npm adds nothing it was not asked for; React and
 *   react-fancy resolve from the lab's own node_modules above.
 * - `lab-candidates.json` names each tarball's commit and integrity, in the
 *   shape UsedPackages::projectUsage() credits a tarball candidate from.
 * - `app/` is lanes/cowork/app, built with the lab's Vite into `dist/`, with
 *   source maps, so browser coverage maps to the package each function is in.
 *
 * The lab's own node_modules and package.json are never touched. Built once
 * per key and read-only after; `.fixture.json` is written LAST.
 */
class CoworkFixture
{
    private const FORMAT = 1;

    /** The fixture sources copied in, relative to lanes/cowork. */
    private const SOURCES = ['app/main.tsx', 'app/index.html', 'vite.config.mjs'];

    public function __construct(private readonly ?string $root = null, private readonly ?KitSiteHost $site = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.cowork.root'), '/\\');
    }

    /** @return array<string, array{name:string, commit:string, tarball:string, integrity:string, version:?string}> the packed npm candidates, by repo */
    public function candidates(): array
    {
        $state = ($this->site ?? new KitSiteHost)->candidates();
        $out = [];
        foreach (CoworkPackages::SITE_PROJECT as $repo => $name) {
            $c = $state[$repo] ?? null;
            if (is_array($c) && is_string($c['tarball'] ?? null) && $c['tarball'] !== '' && is_string($c['integrity'] ?? null) && strtolower((string) ($c['name'] ?? '')) === $name) {
                $out[$repo] = ['name' => $name, 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
                    'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
            }
        }

        return $out;
    }

    /** @return list<string> the site-project candidates a run needs and does not have */
    public function missing(): array
    {
        return array_values(array_diff(array_keys(CoworkPackages::SITE_PROJECT), array_keys($this->candidates())));
    }

    public function key(): string
    {
        $sources = [];
        foreach (self::SOURCES as $source) {
            $sources[$source] = hash_file('sha256', base_path('lanes/cowork/'.$source));
        }
        $candidates = array_map(static fn (array $c): array => ['commit' => $c['commit'], 'integrity' => $c['integrity']], $this->candidates());

        return substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'candidates' => $candidates, 'sources' => $sources])), 0, 12);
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
        $missing = $this->missing();
        if ($missing !== []) {
            throw new RuntimeException('No '.implode(' or ', $missing).' candidate is in the kit site project: run `php artisan lab:install-candidate '.$missing[0].' <sha> --into=site-project`.');
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the cowork fixture build lock.');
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
        $candidates = $this->candidates();
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir.'/app');
        foreach (self::SOURCES as $source) {
            if ($source !== 'vite.config.mjs') {
                File::copy(base_path('lanes/cowork/'.$source), $dir.'/'.$source);
            }
        }

        $dependencies = [];
        $records = [];
        foreach ($candidates as $repo => $c) {
            $dependencies[$c['name']] = 'file:'.str_replace('\\', '/', $c['tarball']);
            $records[$repo] = ['name' => $c['name'], 'commit' => $c['commit'], 'tarball' => $c['tarball'], 'integrity' => $c['integrity']];
        }
        ksort($dependencies);
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-cowork-fixture', 'private' => true, 'type' => 'module', 'dependencies' => $dependencies],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $env = KitProcessEnv::make($dir.'/unused.sqlite');
        $timings = [];
        $step = function (string $name, array $command, array $extra = []) use (&$timings, $dir, $env, $say): void {
            $say("cowork fixture: {$name}");
            $t = microtime(true);
            $process = new Process($command, $dir, $env + $extra, null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($dir.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        $step('npm install', [(string) config('lab.kit_site.npm'), 'install', '--no-audit', '--no-fund', '--legacy-peer-deps']);

        // Read back: node_modules must hold exactly the tarballs packed from the commits.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        foreach ($candidates as $repo => $c) {
            $installed = $hidden['packages']['node_modules/'.$c['name']]['integrity'] ?? null;
            if ($installed !== $c['integrity']) {
                throw new KitHostBuildFailed('read back', $dir.'/build.log', "{$repo}: node_modules holds integrity ".($installed ?? 'none').", not the packed {$c['integrity']} (commit {$c['commit']}).");
            }
        }
        File::put($dir.'/lab-candidates.json', json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $step('vite build', [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/cowork/vite.config.mjs')],
            ['CW_APP_ROOT' => $dir.'/app', 'CW_OUT' => $dir.'/dist']);
        if (! is_file($dir.'/dist/index.html')) {
            throw new KitHostBuildFailed('vite build', $dir.'/build.log', 'The build wrote no dist/index.html.');
        }

        $info = [
            'key' => basename($dir),
            'candidates' => $candidates,
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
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
