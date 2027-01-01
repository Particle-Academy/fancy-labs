<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * One runtime's project for one family: what a consumer's own project holds.
 * PHP gets a bare Composer project (`hosts/`), Node a bare npm project
 * (`fixture/`). Each installs the family's package from its candidate, or, for
 * an original with no candidate, the newest release. The lab's own vendor and
 * node_modules are never touched.
 *
 * Built once per key under a lock, into a `.building` directory moved into
 * place only when complete. A project that runs a release is keyed on the day
 * too, so a new release is picked up within one.
 */
class TwinHost
{
    private const FORMAT = 1;

    /** The branch a Composer candidate stands in for, aliased to its release version. */
    private const VERSION = 'dev-main';

    public const MARKER = '.language-twins-host.json';

    public function __construct(private readonly string $family, private readonly string $runtime, private readonly ?string $root = null)
    {
        if (! in_array($runtime, ['php', 'node'], true) || ! isset(TwinPackages::legs($family)[$runtime])) {
            throw new RuntimeException("The {$family} family has no {$runtime} project.");
        }
    }

    public static function base(): string
    {
        return rtrim((string) config('lab.language_twins.root'), '/\\');
    }

    public function root(): string
    {
        return rtrim($this->root ?? self::base().'/'.$this->family, '/\\');
    }

    /** @return array<string,mixed>|null */
    public function candidate(): ?array
    {
        return TwinPackages::candidate($this->family, $this->runtime, (new CandidateInstaller)->state());
    }

    /** @return array<string,mixed>|null the candidate of the package this one builds on */
    public function core(): ?array
    {
        return TwinPackages::core($this->family, $this->runtime, (new CandidateInstaller)->state());
    }

    public function dir(): string
    {
        $candidate = $this->candidate();
        $core = $this->core();
        $key = substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'family' => $this->family, 'runtime' => $this->runtime,
            'candidate' => $candidate === null ? null : [$candidate['commit'], $candidate['path'] ?? $candidate['integrity'] ?? null],
            'released_on' => $candidate === null ? now()->toDateString() : null]
            + ($core === null ? [] : ['core' => [$core['commit'], $core['path'] ?? $core['integrity'] ?? null]]))), 0, 12);

        return $this->root().($this->runtime === 'php' ? '/hosts/' : '/fixture/').$this->family.'-'.$key;
    }

    /** @return array{dir:string, key:string, built_at:string, built_now:bool, candidates:array<string, array{name:string, commit:string}>, timings_s:array<string,float>} */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        $leg = TwinPackages::legs($this->family)[$this->runtime];
        if ($leg['target'] && $this->candidate() === null) {
            throw new RuntimeException("No {$leg['repo']} candidate is installed: run `php artisan lab:install-candidate {$leg['repo']} <sha>`.");
        }
        $dir = $this->dir();
        File::ensureDirectoryExists(dirname($dir));
        $lock = fopen($this->root().'/'.$this->runtime.'.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException("Cannot take the {$this->family} {$this->runtime} build lock.");
        }

        try {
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
        $candidate = $this->candidate();
        $candidates = array_values(array_filter([$candidate, $this->core()]));
        $tmp = $dir.'.building';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp);
        $timings = [];
        $step = function (string $name, array $command) use (&$timings, $tmp, $say): void {
            $say("language-twins {$this->family} {$this->runtime}: {$name}");
            $t = microtime(true);
            $process = new Process($command, $tmp, KitProcessEnv::make($tmp.'/unused.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($tmp.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $tmp.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        $this->runtime === 'php' ? $this->composer($tmp, $candidates, $step) : $this->npm($tmp, $candidates, $step);

        $info = ['key' => basename($dir), 'family' => $this->family, 'runtime' => $this->runtime,
            'candidates' => array_map(static fn (array $c): array => ['name' => $c['name'], 'commit' => $c['commit']], array_column($candidates, null, 'repo')),
            'built_at' => now()->toIso8601String(), 'timings_s' => $timings];
        File::put($tmp.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::deleteDirectory($dir);
        if (! @rename($tmp, $dir)) {
            throw new RuntimeException("Built the {$this->family} {$this->runtime} project but could not move it into place at {$dir}.");
        }
        foreach (glob(dirname($dir).'/*', GLOB_ONLYDIR) ?: [] as $old) {
            if (basename($old) !== basename($dir) && ! str_ends_with($old, '.building')) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }

    /** @param list<array<string,mixed>> $candidates the family's own package, the one it builds on, or neither */
    private function composer(string $tmp, array $candidates, callable $step): void
    {
        $composer = (string) config('lab.kit_site.composer');
        File::put($tmp.'/composer.json', json_encode([
            'name' => 'flabs/language-twins-'.$this->family.'-host',
            'description' => "The language-twins benchmark's {$this->family} PHP project.",
            'type' => 'project',
            'require' => new \stdClass,
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            // A plugin the GitHub adapter's HTTP client pulls in. Nothing here needs it, and
            // Composer stops a non-interactive install at a plugin nobody has decided on.
            'config' => ['allow-plugins' => ['php-http/discovery' => false]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $name = TwinPackages::legs($this->family)['php']['name'];
        $require = [$name => $name];
        $records = [];
        foreach ($candidates as $candidate) {
            $step('candidate repository', [$composer, 'config', 'repositories.lab-'.$candidate['repo'], (string) json_encode([
                'type' => 'path', 'url' => str_replace('\\', '/', $candidate['path']),
                'options' => ['symlink' => false, 'versions' => [$candidate['name'] => self::VERSION]]], JSON_UNESCAPED_SLASHES)]);
            $require[$candidate['name']] = $candidate['name'].':'.self::VERSION.(preg_match('/^\d+\.\d+\.\d+$/', (string) $candidate['version']) === 1 ? " as {$candidate['version']}" : '');
            $records[$candidate['repo']] = ['name' => $candidate['name'], 'kind' => 'composer', 'commit' => $candidate['commit'], 'path' => $candidate['path']];
        }
        $step('require', [$composer, 'require', '--no-interaction', '--no-progress', '--no-scripts', '--with-all-dependencies', ...array_values($require),
            ...(TwinPackages::HOST_REQUIRE[$this->family] ?? [])]);
        File::put($tmp.'/lab-candidates.json', json_encode((object) $records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /** @param list<array<string,mixed>> $candidates the family's own package, the one it builds on, or neither */
    private function npm(string $tmp, array $candidates, callable $step): void
    {
        $dependencies = [TwinPackages::legs($this->family)['node']['name'] => 'latest'];
        foreach ($candidates as $candidate) {
            $dependencies[$candidate['name']] = 'file:'.str_replace('\\', '/', $candidate['tarball']);
        }
        File::put($tmp.'/package.json', json_encode(['name' => 'flabs-language-twins-'.$this->family.'-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => $dependencies], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        // The consumer's own module: an import made here resolves through this project's node_modules.
        File::put($tmp.'/consumer.mjs', "export const load = (specifier) => import(specifier);\n");
        $step('npm install', [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund']);

        // Read back: node_modules must hold exactly the tarballs packed from the commits.
        $hidden = json_decode((string) @file_get_contents($tmp.'/node_modules/.package-lock.json'), true) ?: [];
        foreach ($candidates as $candidate) {
            $installed = $hidden['packages']['node_modules/'.$candidate['name']]['integrity'] ?? null;
            if ($installed !== $candidate['integrity']) {
                throw new KitHostBuildFailed('read back', $tmp.'/build.log', "{$candidate['repo']}: node_modules holds integrity ".($installed ?? 'none').", not the packed {$candidate['integrity']} (commit {$candidate['commit']}).");
            }
        }
    }
}
