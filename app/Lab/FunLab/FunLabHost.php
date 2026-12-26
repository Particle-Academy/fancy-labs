<?php

declare(strict_types=1);

namespace App\Lab\FunLab;

use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\StarterArchive;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `fun-lab` benchmark's Laravel host: the pinned starter kit with the
 * laravel-fun-lab candidate required from a path repository, exactly as a
 * consumer's `composer require` would install it (the package's own service
 * provider, migrations and config; nothing of the lab's).
 *
 * The candidate is the tree `lab:install-candidate laravel-fun-lab <sha>`
 * cloned (App\Lab\Sidecar\SidecarCandidates::keepTree). The host is keyed on
 * the starter commit and the candidate's commit, so a new candidate is a new
 * host and an unchanged one is reused. Built once under a lock, into a
 * `.building` directory moved into place only when complete.
 */
class FunLabHost
{
    private const FORMAT = 1;

    /** The branch each candidate stands in for, aliased to its release version. */
    public const VERSIONS = ['laravel-fun-lab' => 'dev-main'];

    public const MARKER = '.fun-lab-host.json';

    /**
     * `dev-main as 0.8.0` when the candidate names its release version, so a
     * dev candidate still satisfies every `^0.8` range a consumer would write.
     *
     * @param  array<string,mixed>  $candidate
     */
    public static function requireConstraint(string $repo, array $candidate): string
    {
        $dev = self::VERSIONS[$repo];
        $version = $candidate['version'] ?? null;

        return is_string($version) && preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 ? "{$dev} as {$version}" : $dev;
    }

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.fun_lab.root'), '/\\');
    }

    /** @return array<string, array<string,mixed>> */
    public function candidates(): array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $out = [];
        foreach (FunLabPackages::hostRepos() as $repo) {
            $c = $state[$repo] ?? null;
            if (is_array($c) && ($c['kind'] ?? null) === 'host-path' && is_string($c['path'] ?? null)) {
                $out[$repo] = $c;
            }
        }

        return $out;
    }

    /** @return array<string, array{name:string, kind:string, commit:string, path:string}> */
    public function labCandidatesRecord(): array
    {
        $out = [];
        foreach ($this->candidates() as $repo => $c) {
            $out[$repo] = ['name' => (string) $c['name'], 'kind' => 'composer', 'commit' => strtolower((string) $c['commit']), 'path' => (string) $c['path']];
        }

        return $out;
    }

    public function key(): string
    {
        return substr(hash('sha256', (string) json_encode([
            'format' => self::FORMAT,
            'starter' => (new KitSiteHost)->starter()['commit'],
            'candidates' => $this->labCandidatesRecord(),
        ])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/hosts/'.$this->key();
    }

    /**
     * @return array<string,mixed> the host record plus `dir` and `built_now`
     */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        foreach (FunLabPackages::hostRepos() as $repo) {
            if (! isset($this->candidates()[$repo])) {
                throw new RuntimeException("No {$repo} candidate is installed: run `php artisan lab:install-candidate {$repo} <sha>`.");
            }
        }
        File::ensureDirectoryExists($this->root().'/hosts');
        $lock = fopen($this->root().'/build.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the fun-lab host build lock.');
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
        $starter = (new KitSiteHost)->starter();
        $records = $this->labCandidatesRecord();
        $tmp = $dir.'.building';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp.'/database');
        File::put($tmp.'/database/build.sqlite', '');
        $env = KitProcessEnv::make($tmp.'/database/build.sqlite');
        $composer = (string) config('lab.kit_site.composer');
        $php = (string) config('lab.kit_site.php');
        $timings = [];

        $step = function (string $name, array $command, array $environment = []) use (&$timings, $tmp, $env, $say): void {
            $say("fun-lab host: {$name}");
            $t = microtime(true);
            $process = new Process($command, $tmp, array_replace($env, $environment), null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($tmp.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $tmp.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        $step('starter archive', StarterArchive::command($starter['repo'], $starter['commit'], $tmp.'/starter.tar'), StarterArchive::environment($starter['repo']));
        $step('starter extract', ['tar', '-xf', 'starter.tar']);
        File::delete($tmp.'/starter.tar');
        $step('composer install', [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist']);

        $require = [];
        foreach ($records as $repo => $record) {
            $repository = json_encode(['type' => 'path', 'url' => str_replace('\\', '/', $record['path']),
                'options' => ['symlink' => false, 'versions' => [$record['name'] => self::VERSIONS[$repo]]]], JSON_UNESCAPED_SLASHES);
            $step("candidate repository {$repo}", [$composer, 'config', 'repositories.lab-'.$repo, (string) $repository]);
            $require[] = $record['name'].':'.self::requireConstraint($repo, $this->candidates()[$repo] ?? []);
        }
        $step('candidate require', [$composer, 'require', '--no-interaction', '--no-progress', '--with-all-dependencies', ...$require]);
        File::put($tmp.'/lab-candidates.json', json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::copy($tmp.'/.env.example', $tmp.'/.env');
        $step('key', [$php, 'artisan', 'key:generate', '--force', '--no-interaction']);

        $info = [
            'key' => basename($dir),
            'starter_commit' => $starter['commit'],
            'starter_version' => $starter['version'],
            'candidates' => array_map(static fn (array $r): array => ['name' => $r['name'], 'commit' => $r['commit']], $records),
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
        ];
        File::put($tmp.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::deleteDirectory($dir);
        if (! @rename($tmp, $dir)) {
            throw new RuntimeException("Built the fun-lab host but could not move it into place at {$dir}.");
        }
        foreach (glob($this->root().'/hosts/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir && ! str_ends_with($old, '.building')) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
