<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use App\Lab\Certify\SourceGit;
use App\Lab\Gc\LabGc;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The GOLDEN kit site host: the starter kit at its pinned commit, the whole kit
 * installed on top (resources/kit-site/kit.json), the lab's host overlay
 * (resources/kit-site/host), any release candidates, built with SSR and source
 * maps. Built once per key and then served, read-only, by every run.
 *
 * The starter kit is the configured checkout's HEAD, or a starter CANDIDATE
 * (`lab:install-candidate fancy-starter-kit <sha> --into=site-project`), so an
 * unreleased starter commit can be benchmarked. The commit archived is recorded
 * as `starter_commit` with the overlay's file list, and a run that loaded the
 * starter kit's own classes credits it at that commit (LoadedClasses,
 * UsedPackages::projectUsage).
 *
 * ## The key
 *
 * The starter kit's commit and lockfile hashes, the overlay's file hashes, the
 * kit manifest and the candidate set. Registry `latest` is not in the key: a
 * golden built yesterday keeps yesterday's versions until `lab:kit-host
 * --refresh`, and every run records the versions it served.
 *
 * ## Why runs serve the golden instead of copying it
 *
 * The plan has each run copy the cache. Measured 2026-11-10, the whole kit is
 * 416 MB of node_modules and 92 MB of vendor; copying that per run on Windows
 * costs more than the run. Nothing a run does writes into the host: its site,
 * database, media and logs live in the run's own data directory, passed by
 * environment. So one build serves every run, and the build is still the
 * thing under test: a failed build fails the lane that needed it, with its log.
 */
class KitSiteHost
{
    /** The starter kit's repo, and its Composer name (the host's own composer.json). */
    public const STARTER_REPO = 'fancy-starter-kit';

    public const STARTER_NAME = 'particle-academy/fancy-starter-kit';

    private const FORMAT = 2;

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.kit_site.root'), '/\\');
    }

    public function dir(): string
    {
        return $this->root().'/golden/'.$this->key();
    }

    public function key(): string
    {
        $starter = $this->starter();
        // FORMAT: what .kit-host.json records. Bumped when a golden built by
        // older lab code would lack something a run now reads from it (2: the
        // overlay list and starter version that credit the starter kit).
        $parts = ['format' => self::FORMAT, 'starter' => $starter['commit']];
        foreach (['composer.lock', 'package-lock.json'] as $lock) {
            $parts[$lock] = hash('sha256', $this->git($starter['repo'], ['show', $starter['commit'].':'.$lock]));
        }

        $overlay = [];
        foreach (File::allFiles(resource_path('kit-site/host')) as $file) {
            $overlay[str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        ksort($overlay);
        $parts['overlay'] = hash('sha256', (string) json_encode($overlay));
        $parts['manifest'] = hash_file('sha256', (string) config('lab.kit_site.manifest'));
        $parts['candidates'] = hash('sha256', (string) json_encode($this->candidates()));

        return substr(hash('sha256', (string) json_encode($parts)), 0, 12);
    }

    /**
     * The starter kit the host is built from: an installed starter candidate
     * (`lab:install-candidate fancy-starter-kit <sha> --into=site-project`),
     * else the configured checkout's HEAD. `repo` is the git repository the
     * commit is archived from.
     *
     * @return array{repo:string, commit:string, version:?string, candidate:bool, source:string}
     */
    public function starter(): array
    {
        $record = $this->candidates()[self::STARTER_REPO] ?? null;
        if (is_array($record)) {
            $repo = (string) $record['clone'];
            $commit = strtolower((string) $record['commit']);

            return ['repo' => $repo, 'commit' => $commit, 'version' => self::changelogVersion($this->gitOrNull($repo, ['show', $commit.':CHANGELOG.md'])),
                'candidate' => true, 'source' => (string) ($record['source'] ?? 'github')];
        }

        $repo = (string) config('lab.kit_site.starter');
        $commit = $this->git($repo, ['rev-parse', 'HEAD']);

        return ['repo' => $repo, 'commit' => $commit, 'version' => self::changelogVersion($this->gitOrNull($repo, ['show', $commit.':CHANGELOG.md'])),
            'candidate' => false, 'source' => 'pin:'.$repo];
    }

    /** The newest released version a CHANGELOG names (`## X.Y.Z`), or null. */
    public static function changelogVersion(?string $changelog): ?string
    {
        return $changelog !== null && preg_match('/^## \[?v?(\d+\.\d+\.\d+[^\]\s]*)/m', $changelog, $m) === 1 ? $m[1] : null;
    }

    /**
     * The npm candidates the host installs as tarballs: every candidate but the
     * starter kit, which is what the host is built FROM, not installed into it.
     *
     * @return array<string, array<string,mixed>>
     */
    public function npmCandidates(): array
    {
        $npm = [];
        foreach ($this->candidates() as $repo => $c) {
            if ($repo === self::STARTER_REPO || in_array($c['kind'] ?? 'npm', ['starter', 'composer'], true)) {
                continue;
            }
            if (! is_array($c) || ! is_string($c['tarball'] ?? null) || $c['tarball'] === '') {
                throw new RuntimeException("The {$repo} candidate in candidates.json has no tarball, so the host cannot install it."
                    ." Run `php artisan lab:install-candidate {$repo} --restore --into=site-project` and install it again.");
            }
            $npm[$repo] = $c;
        }

        return $npm;
    }

    /**
     * The install command the build runs for each candidate it installs into
     * the host (step 4). The starter kit has none: it is archived in step 1.
     *
     * @return array<string, list<string>>
     */
    public function candidateInstalls(string $npm): array
    {
        return array_map(static fn (array $c): array => [$npm, 'install', '--no-audit', '--no-fund', (string) $c['tarball']], $this->npmCandidates());
    }

    /**
     * The commands that install each Composer candidate (step 4): a path
     * repository at the kept source tree, then a require of that tree as
     * `dev-lab-candidate`. The tree is copied, not symlinked, so the host is
     * not changed by later edits to the source.
     *
     * @return array<string, list<list<string>>>
     */
    public function composerInstalls(string $composer): array
    {
        $out = [];
        foreach ($this->candidates() as $repo => $c) {
            if (! is_array($c) || ($c['kind'] ?? null) !== 'composer') {
                continue;
            }
            if (! is_string($c['path'] ?? null) || ! is_dir($c['path'])) {
                throw new RuntimeException("The {$repo} candidate's source tree is missing, so the host cannot install it."
                    ." Run `php artisan lab:install-candidate {$repo} --restore --into=site-project` and install it again.");
            }
            $name = (string) $c['name'];
            $repository = json_encode(['type' => 'path', 'url' => str_replace('\\', '/', $c['path']),
                'options' => ['symlink' => false, 'versions' => [$name => 'dev-lab-candidate']]], JSON_UNESCAPED_SLASHES);
            $out[$repo] = [
                [$composer, 'config', 'repositories.lab-'.$repo, (string) $repository],
                [$composer, 'require', '--no-interaction', '--no-progress', $name.':dev-lab-candidate'],
            ];
        }

        return $out;
    }

    /** @return array<string, array<string,mixed>> */
    public function candidates(): array
    {
        $file = $this->root().'/candidates.json';
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        ksort($state);

        return $state;
    }

    /** @param array<string, array<string,string>> $state */
    public function saveCandidates(array $state): void
    {
        File::ensureDirectoryExists($this->root());
        ksort($state);
        $bytes = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        $file = $this->root().'/candidates.json';
        File::replace($file, $bytes);
        if (File::get($file) !== $bytes) {
            throw new RuntimeException('The site-project candidate registry did not read back exactly; inspect it before continuing.');
        }
    }

    /** @return array<string,mixed>|null what the current golden was built from, or null when it is not built */
    public function info(): ?array
    {
        $file = $this->dir().'/.kit-host.json';

        return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    }

    /**
     * The built golden host, building it first when its key has none.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function ensure(?callable $say = null, bool $refresh = false): array
    {
        $say ??= static fn (string $m) => null;
        File::ensureDirectoryExists($this->root().'/golden');
        $lock = fopen($this->root().'/build.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the kit host build lock.');
        }

        try {
            $dir = $this->dir();
            if (! $refresh && ($info = $this->info()) !== null) {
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
        // The commit archived below is the one recorded: never re-read later.
        $starterInfo = $this->starter();
        $starter = $starterInfo['repo'];
        $commit = $starterInfo['commit'];
        $tmp = $dir.'.building';
        File::deleteDirectory($tmp);
        File::ensureDirectoryExists($tmp.'/database');
        $timings = [];
        $template = $tmp.'/database/template.sqlite';
        $env = KitProcessEnv::make($template);
        $manifest = KitManifest::read();
        $composer = (string) config('lab.kit_site.composer');
        $npm = (string) config('lab.kit_site.npm');
        $timeout = (int) config('lab.kit_site.build_timeout');

        $step = function (string $name, array $command, ?string $cwd = null, array $environment = []) use (&$timings, $tmp, $env, $timeout, $say): void {
            $say("kit host: {$name}");
            $t = microtime(true);
            $process = new Process($command, $cwd ?? $tmp, array_replace($env, $environment), null, $timeout);
            $process->run();
            File::append($tmp.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $tmp.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        // 1. The scaffold, exactly what `laravel new --using` gives a consumer.
        $step('starter archive', StarterArchive::command($starter, $commit, $tmp.'/starter.tar'), null, StarterArchive::environment($starter));
        $step('starter extract', ['tar', '-xf', 'starter.tar']);
        File::delete($tmp.'/starter.tar');
        $step('composer install', [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist']);
        $step('npm ci', [$npm, 'ci', '--no-audit', '--no-fund']);

        // 2. The lab's host overlay: routes, the Site page, the island registry.
        // Its file list is recorded, so a class the overlay put in app/ is never
        // mistaken for the starter kit's own code (LoadedClasses).
        $overlay = [];
        foreach (File::allFiles(resource_path('kit-site/host')) as $file) {
            $overlay[] = str_replace('\\', '/', $file->getRelativePathname());
        }
        sort($overlay);
        File::copyDirectory(resource_path('kit-site/host'), $tmp);

        // 3. The whole kit, at registry latest.
        $step('composer require kit', [$composer, 'require', '--no-interaction', '--no-progress', ...$manifest['composer']]);
        $step('npm install kit', [$npm, 'install', '--no-audit', '--no-fund', ...$manifest['npm']]);

        // 4. Release candidates, as packed tarballs (a git install has no dist/).
        // A starter-kit candidate is not installed: it is what step 1 archived.
        $candidates = $this->candidates();
        foreach ($this->candidateInstalls($npm) as $repo => $command) {
            $step("candidate {$repo}", $command);
        }
        foreach ($this->composerInstalls($composer) as $repo => $commands) {
            foreach ($commands as $i => $command) {
                $step("candidate {$repo} ".($i === 0 ? 'repository' : 'require'), $command);
            }
        }
        File::put($tmp.'/lab-candidates.json', json_encode($candidates, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        // 5. Configuration, the template database, the build.
        File::copy($tmp.'/.env.example', $tmp.'/.env');
        $step('key', [(string) config('lab.kit_site.php'), 'artisan', 'key:generate', '--force', '--no-interaction']);
        File::put($template, '');
        $step('migrate template', [(string) config('lab.kit_site.php'), 'artisan', 'migrate', '--force', '--no-interaction']);
        // Vite does not typecheck; the starter kit's own tsconfig does, against
        // the whole kit's published types.
        $step('tsc', ['node', 'node_modules/typescript/bin/tsc', '--noEmit']);
        $step('npm run build', [$npm, 'run', 'build']);

        $info = [
            'key' => basename($dir),
            'starter_commit' => $commit,
            'starter_version' => $starterInfo['version'],
            'starter_source' => $starterInfo['source'],
            'overlay' => $overlay,
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
            'candidates' => $candidates,
            'npm' => $this->npmVersions($tmp),
            'composer' => $this->composerVersions($tmp),
        ];
        File::put($tmp.'/.kit-host.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        File::deleteDirectory($dir);
        if (! @rename($tmp, $dir)) {
            throw new RuntimeException("Built the kit host but could not move it into place at {$dir}.");
        }

        // One golden at a time: each is half a gigabyte. Never one a run is
        // still serving: a run holds its golden's lock shared (hold()), so an
        // old golden is pruned only when its lock can be taken exclusively.
        foreach (glob($this->root().'/golden/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old === $dir || str_ends_with($old, '.building')) {
                continue;
            }
            $lock = @fopen($old.'.lock', 'c');
            if ($lock !== false && flock($lock, LOCK_EX | LOCK_NB)) {
                File::deleteDirectory($old);
                flock($lock, LOCK_UN);
                fclose($lock);
                @unlink($old.'.lock');
            } elseif ($lock !== false) {
                fclose($lock);
            }
        }

        return $info;
    }

    /**
     * Hold a golden for as long as a run serves it, so no build prunes it
     * underneath the run. Release with release().
     *
     * @return resource
     */
    public function hold(string $dir)
    {
        $lock = fopen($dir.'.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_SH)) {
            throw new RuntimeException("Cannot hold the kit host at {$dir}.");
        }

        return $lock;
    }

    /** @param resource $lock */
    public function release($lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /** @return array<string,string> */
    private function npmVersions(string $dir): array
    {
        $lock = json_decode((string) file_get_contents($dir.'/package-lock.json'), true) ?: [];
        $out = [];
        foreach ($lock['packages'] ?? [] as $path => $record) {
            if (preg_match('#^node_modules/(@particle-academy/[a-z0-9._-]+)$#', (string) $path, $m) === 1) {
                $out[$m[1]] = (string) ($record['version'] ?? '?');
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<string,array{version:string, reference:?string}> */
    private function composerVersions(string $dir): array
    {
        $lock = json_decode((string) file_get_contents($dir.'/composer.lock'), true) ?: [];
        $out = [];
        foreach ($lock['packages'] ?? [] as $p) {
            if (str_starts_with((string) $p['name'], 'particle-academy/')) {
                $out[$p['name']] = ['version' => (string) $p['version'], 'reference' => $p['source']['reference'] ?? null];
            }
        }
        ksort($out);

        return $out;
    }

    /** @param list<string> $args */
    private function git(string $repo, array $args): string
    {
        $git = new SourceGit($repo);
        $process = new Process($git->command($args), $git->root(), $git->environment());
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException("git {$args[0]} failed in {$repo}: ".trim($process->getErrorOutput()));
        }

        return trim($process->getOutput());
    }

    /** @param list<string> $args */
    private function gitOrNull(string $repo, array $args): ?string
    {
        $git = new SourceGit($repo);
        $process = new Process($git->command($args), $git->root(), $git->environment());
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
    }
}
