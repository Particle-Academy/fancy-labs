<?php

declare(strict_types=1);

namespace App\Lab\Sidecar;

use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\StarterArchive;
use App\Lab\LaravelHost\AuditLogCandidate;
use App\Lab\LaravelHost\CoursesCandidates;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelHost\TeachersAidCandidate;
use App\Lab\Template\ExpressionCandidate;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `sidecar-auth` benchmark's Laravel host: the starter kit, at the same
 * commit the golden kit host is built from, with particle-academy/fancy-service-token
 * required from the candidate's source tree, and nothing else.
 *
 * ## Why not the golden kit host itself
 *
 * The golden host is the WHOLE kit (resources/kit-site/kit.json, at registry
 * latest), half a gigabyte, shared by every kit-site and copilot lane, and its
 * key covers its candidate set: putting the signer in it would rebuild it for
 * every other benchmark and list the signer in all of their runs. The signer is
 * also unpublished, so kit.json cannot name it. This host is that same
 * scaffold -- step 1 of the golden build, what `laravel new --using` gives a
 * consumer -- plus the one package under test: a composer install, about a
 * minute, no node_modules.
 *
 * ## What it records
 *
 * `lab-candidates.json` names the candidate's commit and source tree in the
 * shape UsedPackages::projectUsage() credits (a `path` dist is credited only
 * when it is exactly that tree), and `.sidecar-host.json` the starter commit
 * and the build's timings. The build log is `build.log`.
 *
 * Built once per key (format, starter commit, candidate) and read-only after:
 * a run's storage, database and logs are in its own directory.
 */
class SidecarHost
{
    public const REPO = 'fancy-service-token';

    private const FORMAT = 1;

    /**
     * @param  string  $repo  the PHP candidate the host requires (fancy-service-token, or fancy-passkeys-php for the passkeys benchmark)
     * @param  string  $rootConfig  the config key of the root it is built under
     * @param  string|null  $overlay  a committed directory (relative to the lab) copied over the host after the candidate is required; part of the key
     * @param  list<string>  $providers  service providers the overlay brings, added to the host's bootstrap/providers.php
     */
    public function __construct(
        private readonly ?string $root = null,
        private readonly string $repo = self::REPO,
        private readonly string $rootConfig = 'lab.sidecar.root',
        private readonly ?string $overlay = null,
        private readonly array $providers = [],
    ) {}

    /**
     * The `laravel-jobs` benchmark's Laravel host: the starter kit plus the
     * laravel-jobs candidate, then the committed host overlay
     * lanes/laravel-jobs/host (the employer model and migration, the bindings
     * provider, the listener, the notification, the resume controller, the
     * published config and the live-serve seeder: the host's half of the
     * package, moved from laravel-jobs-reference). The overlay is additive:
     * it adds files and registers one provider, and replaces nothing of the
     * starter kit's.
     */
    public static function forLaravelJobs(?string $root = null): self
    {
        return new self($root, 'laravel-jobs', 'lab.laravel_jobs.root', 'lanes/laravel-jobs/host', ['App\Providers\JobsBindingsProvider']);
    }

    /**
     * A `laravel-host` benchmark's Laravel host (App\Lab\LaravelHost): the
     * starter kit plus the package's candidate, then the committed overlay
     * lanes/laravel-host/<lane>/host, the half a consumer of that package
     * writes, with its one service provider registered. Additive, like
     * laravel-jobs'. Each package builds under its own root
     * (LaravelHostPackages::root), so one package's build never evicts another's.
     */
    public static function forLaravelHost(string $repo, ?string $root = null): self
    {
        $spec = LaravelHostPackages::spec($repo);

        return new self($root ?? LaravelHostPackages::root($repo), $repo, 'lab.laravel_host.root', 'lanes/laravel-host/'.$spec['lane'].'/host', [$spec['provider']]);
    }

    /** The `passkeys` benchmark's Laravel host: the starter kit plus the fancy-passkeys-php candidate. */
    public static function forPasskeys(?string $root = null): self
    {
        return new self($root, 'fancy-passkeys-php', 'lab.passkeys.root');
    }

    /**
     * The `cowork` benchmark's Laravel host: the starter kit plus the
     * fancy-cowork-php candidate, and nothing else. No socket server and no
     * Pusher SDK: the sessions run over Genie's WebSockets service, and the
     * package publishes to it with its own `fancy-pusher` driver.
     */
    public static function forCowork(?string $root = null): self
    {
        return new self($root, 'fancy-cowork-php', 'lab.cowork.root');
    }

    /**
     * The `http-guard` benchmark's Laravel host: the starter kit plus the
     * fancy-http-guard candidate, and nothing else. lanes/http-guard/laravel-host.php
     * boots it per request with the package's install() and exceptions().
     */
    public static function forHttpGuard(?string $root = null): self
    {
        return new self($root, 'fancy-http-guard', 'lab.http_guard.root');
    }

    public function repo(): string
    {
        return $this->repo;
    }

    public function root(): string
    {
        return rtrim($this->root ?? (string) config($this->rootConfig), '/\\');
    }

    /** The installed PHP candidate (`lab:install-candidate fancy-service-token <sha>`), or null. */
    public function candidate(): ?array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state[$this->repo] ?? null;

        return is_array($c) && ($c['kind'] ?? null) === 'host-path' && is_string($c['path'] ?? null) ? $c : null;
    }

    /** @return array<string, array{name:string, kind:string, commit:string, path:string}> */
    public function labCandidatesRecord(): array
    {
        $c = $this->candidate();
        if ($c === null) {
            return [];
        }

        $records = [$this->repo => ['name' => (string) $c['name'], 'kind' => 'composer', 'commit' => strtolower((string) $c['commit']), 'path' => (string) $c['path']]];
        if ($this->repo === 'fancy-audit-log') {
            $records[$this->repo]['tree_sha256'] = AuditLogCandidate::selected()['tree_sha256'];
        }
        if ($this->repo === 'teachers-aid') {
            $records[$this->repo]['tree_sha256'] = TeachersAidCandidate::selected()['tree_sha256'];
        }
        if ($this->repo === 'laravel-courses') {
            foreach (CoursesCandidates::selected() as $repo => $selected) {
                $records[$repo] = ['name' => $selected['name'], 'kind' => 'composer', 'commit' => $selected['commit'],
                    'path' => $selected['path'], 'version' => $selected['version'], 'tree_sha256' => $selected['tree_sha256']];
            }
        }

        return $records;
    }

    /** All selected path packages are resolved together; an unselected writer keeps the courses package's normal range. */
    public function composerRequirements(): array
    {
        $require = [];
        foreach ($this->labCandidatesRecord() as $repo => $record) {
            $constraint = 'dev-lab-candidate';
            if (in_array($repo, ['fine-print', 'fancy-template', ExpressionCandidate::REPO], true)) {
                $constraint .= ' as '.$record['version'];
            }
            $require[] = $record['name'].':'.$constraint;
        }

        return $require;
    }

    public function key(): string
    {
        $starter = (new KitSiteHost)->starter();

        $parts = [
            'format' => self::FORMAT,
            'starter' => $starter['commit'],
            'candidate' => $this->labCandidatesRecord(),
        ];
        // Only a host with an overlay keys on it, so every other kind's key
        // (and its built host) is unchanged.
        if ($this->overlay !== null) {
            $parts['overlay'] = $this->overlayHash();
            $parts['providers'] = $this->providers;
        }

        return substr(hash('sha256', (string) json_encode($parts)), 0, 12);
    }

    /** The overlay's committed files, relative path => absolute path, sorted. @return array<string,string> */
    public function overlayFiles(): array
    {
        if ($this->overlay === null) {
            return [];
        }
        $dir = base_path($this->overlay);
        if (! is_dir($dir)) {
            throw new RuntimeException("The host overlay {$this->overlay} is missing.");
        }
        $files = [];
        foreach (File::allFiles($dir, true) as $file) {
            $files[str_replace('\\', '/', $file->getRelativePathname())] = $file->getPathname();
        }
        ksort($files);

        return $files;
    }

    /** A hash over every overlay file's path and bytes: an edited overlay is a different host. */
    public function overlayHash(): ?string
    {
        if ($this->overlay === null) {
            return null;
        }
        $h = hash_init('sha256');
        foreach ($this->overlayFiles() as $relative => $path) {
            hash_update($h, $relative."\0".hash_file('sha256', $path)."\n");
        }

        return hash_final($h);
    }

    public function dir(): string
    {
        return $this->root().'/hosts/'.$this->key();
    }

    /**
     * The built host, building it first when its key has none.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        if ($this->candidate() === null) {
            throw new RuntimeException("No {$this->repo} candidate is installed: run `php artisan lab:install-candidate {$this->repo} <sha>`.");
        }
        File::ensureDirectoryExists($this->root().'/hosts');
        $lock = fopen($this->root().'/build.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the sidecar host build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/.sidecar-host.json') ? json_decode((string) file_get_contents($dir.'/.sidecar-host.json'), true) : null;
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
        $candidate = $records[$this->repo];
        $tmp = $dir.'.building';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp.'/database');
        File::put($tmp.'/database/build.sqlite', '');
        $env = KitProcessEnv::make($tmp.'/database/build.sqlite');
        $composer = (string) config('lab.kit_site.composer');
        $php = (string) config('lab.kit_site.php');
        $timings = [];

        $step = function (string $name, array $command, array $environment = []) use (&$timings, $tmp, $env, $say): void {
            $say("sidecar host: {$name}");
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

        foreach ($records as $repo => $record) {
            $repository = json_encode(['type' => 'path', 'url' => str_replace('\\', '/', $record['path']),
                'options' => ['symlink' => false, 'versions' => [$record['name'] => 'dev-lab-candidate']]], JSON_UNESCAPED_SLASHES);
            $step($repo === $this->repo ? 'candidate repository' : 'candidate repository '.$repo,
                [$composer, 'config', 'repositories.lab-'.$repo, (string) $repository]);
        }
        $step('candidate require', [$composer, 'require', '--no-interaction', '--no-progress', ...$this->composerRequirements()]);
        File::put($tmp.'/lab-candidates.json', json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        if ($this->overlay !== null) {
            $say("sidecar host: overlay {$this->overlay}");
            $t = microtime(true);
            $copied = [];
            foreach ($this->overlayFiles() as $relative => $path) {
                if (is_file($tmp.'/'.$relative)) {
                    // Additive by contract: an overlay that would replace a
                    // starter-kit file is a host nobody can reason about.
                    throw new KitHostBuildFailed('overlay', $tmp.'/build.log', "The overlay would replace the starter kit's {$relative}.");
                }
                File::ensureDirectoryExists(dirname($tmp.'/'.$relative));
                File::copy($path, $tmp.'/'.$relative);
                $copied[] = $relative;
            }
            foreach ($this->providers as $provider) {
                if (! ServiceProvider::addProviderToBootstrapFile($provider, $tmp.'/bootstrap/providers.php')) {
                    throw new KitHostBuildFailed('overlay', $tmp.'/build.log', "Could not register {$provider} in the host's bootstrap/providers.php.");
                }
            }
            File::append($tmp.'/build.log', "\n### overlay: {$this->overlay}\n".implode("\n", $copied)."\nproviders: ".implode(', ', $this->providers)."\n");
            $timings['overlay'] = round(microtime(true) - $t, 1);
            $step('dump-autoload', [$composer, 'dump-autoload', '--no-interaction']);
        }

        File::copy($tmp.'/.env.example', $tmp.'/.env');
        $step('key', [$php, 'artisan', 'key:generate', '--force', '--no-interaction']);

        $info = [
            'key' => basename($dir),
            'starter_commit' => $starter['commit'],
            'starter_version' => $starter['version'],
            'candidate' => $candidate,
            ...(isset($records['fine-print']) ? ['candidates' => $records] : []),
            ...($this->overlay !== null ? ['overlay' => ['dir' => $this->overlay, 'hash' => $this->overlayHash(), 'providers' => $this->providers]] : []),
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
        ];
        File::put($tmp.'/.sidecar-host.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::deleteDirectory($dir);
        if (! @rename($tmp, $dir)) {
            throw new RuntimeException("Built the sidecar host but could not move it into place at {$dir}.");
        }
        foreach (glob($this->root().'/hosts/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir && ! str_ends_with($old, '.building')) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
