<?php

declare(strict_types=1);

namespace App\Lab\FunLab;

use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `fun-lab` benchmark's Node fixture: a project holding nothing but the
 * fancy-fun-lab-js candidate, installed from the tarball
 * `lab:install-candidate fancy-fun-lab-js <sha>` packed from its commit
 * (App\Lab\Sidecar\SidecarCandidates::pack), so the season runs the package a
 * consumer would install and the lab's own node_modules is never touched.
 *
 * Keyed on the candidate's commit and integrity; built once under a lock. The
 * build READS BACK what npm installed and refuses unless it is exactly the
 * packed tarball, with nothing else beside it (the twin has no runtime
 * dependencies, so anything else is a defect).
 */
class FunLabFixture
{
    public const REPO = 'fancy-fun-lab-js';

    public const MARKER = '.fixture.json';

    private const FORMAT = 1;

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.fun_lab.root'), '/\\');
    }

    /** @return array{name:string, commit:string, tarball:string, integrity:string, version:?string}|null */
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

    /** @return array<string,mixed> the fixture record plus `dir` and `built_now` */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        if ($this->candidate() === null) {
            throw new RuntimeException('No '.self::REPO.' candidate is installed: run `php artisan lab:install-candidate '.self::REPO.' <sha>`.');
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the fun-lab fixture build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/'.self::MARKER) ? json_decode((string) file_get_contents($dir.'/'.self::MARKER), true) : null;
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
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-fun-lab-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => [$c['name'] => 'file:'.str_replace('\\', '/', $c['tarball'])]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $say('fun-lab fixture: npm install');
        $t = microtime(true);
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--no-audit', '--no-fund'], $dir, KitProcessEnv::make($dir.'/unused.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::append($dir.'/build.log', "\n### npm install\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed('npm install', $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
        }

        $lock = json_decode((string) @file_get_contents($dir.'/package-lock.json'), true)['packages'] ?? [];
        $installed = $lock['node_modules/'.$c['name']]['integrity'] ?? null;
        if ($installed !== $c['integrity']) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', self::REPO.': node_modules holds integrity '.($installed ?? 'none').", not the packed {$c['integrity']} (commit {$c['commit']}).");
        }
        $others = array_values(array_filter(array_keys($lock), static fn (string $k): bool => $k !== '' && $k !== 'node_modules/'.$c['name']));
        if ($others !== []) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'the fixture installed more than the twin, which has no runtime dependencies: '.implode(', ', array_slice($others, 0, 8)));
        }

        $info = ['key' => basename($dir), 'candidate' => $c, 'built_at' => now()->toIso8601String(), 'timings_s' => ['npm install' => round(microtime(true) - $t, 1)]];
        File::put($dir.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }

    /**
     * The twin, credited to its repo at the packed commit, only when the
     * fixture holds exactly the packed tarball and it is the version that ran.
     *
     * @param  array<string,mixed>  $candidate
     * @return list<array<string,mixed>>
     */
    public static function credit(string $dir, array $candidate, string $ranVersion): array
    {
        $name = (string) $candidate['name'];
        $record = json_decode((string) @file_get_contents($dir.'/package-lock.json'), true)['packages']['node_modules/'.$name] ?? null;
        $manifest = json_decode((string) @file_get_contents($dir.'/node_modules/'.$name.'/package.json'), true);
        if (! is_array($record) || ! is_array($manifest)) {
            throw new RuntimeException("{$name} ran, but the fixture's lockfile or node_modules does not hold it.");
        }
        if (($record['integrity'] ?? null) !== $candidate['integrity']) {
            throw new RuntimeException("{$name} is installed, but its integrity is not the one packed from commit {$candidate['commit']}.");
        }
        $version = (string) ($manifest['version'] ?? '');
        if ($ranVersion !== $version) {
            throw new RuntimeException("the season ran {$name} {$ranVersion}, but the fixture installed {$version}.");
        }

        return [['repo' => self::REPO, 'name' => $name, 'ecosystem' => 'npm', 'version' => $version, 'reference' => strtolower((string) $candidate['commit'])]];
    }
}
