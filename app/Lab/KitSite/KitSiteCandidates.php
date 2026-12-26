<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use App\Lab\Certify\CertificateGit;
use App\Lab\Gc\SafePaths;
use App\Lab\NpmCandidateEntries;
use App\Lab\ScriptFreeNpmPack;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Release candidates swapped into the kit site host by the LAB, never by
 * charlotte (owner, 2026-11-10: "charlotte should not have to worry about
 * installing anything").
 *
 * `lab:install-candidate <repo> <sha> --into=site-project`: clone the repo at
 * the SHA, check the clone really holds it, `npm ci && npm run build && npm
 * pack`, and record the tarball with its integrity in the host's
 * candidates.json. The golden host's key includes that set, so the next lane
 * builds a host with the candidate in it, and the run's lockfile records the
 * tarball; UsedPackages credits the commit only while the locked integrity is
 * the recorded one.
 *
 * Why a tarball: measured 2026-11-10, a git install of a kit package has no
 * dist/ (no `prepare` script, no tracked dist/ in any of the 17 checked).
 *
 * npm packages, plus the starter kit itself: `fancy-starter-kit <sha>` keeps a
 * bare clone holding the commit, and the next host is BUILT from that commit
 * instead of the configured checkout's HEAD (KitSiteHost::starter()). A
 * Composer package of the kit (kit.json's `composer` list, a repo with no
 * package.json) keeps its source tree at the commit, and the host requires it
 * through a path repository as `dev-lab-candidate` (KitSiteHost::composerInstalls()).
 */
final class KitSiteCandidates
{
    public function __construct(private readonly KitSiteHost $host = new KitSiteHost) {}

    /** @return array{name:string, commit:string, tarball:string, integrity:string, version:string, lockfile:bool} */
    /**
     * @param  string  $source  `github` (the published repo), or `local`: the
     *                          envelope's own clone at repos/<repo>, for a commit
     *                          not pushed yet. The SHA names the same tree either
     *                          way, and the record says which it came from.
     */
    public function install(string $repo, string $commit, string $source = 'github'): array
    {
        if (preg_match('/^[a-z][a-z0-9-]*$/D', $repo) !== 1 || preg_match('/^[a-fA-F0-9]{40}$/D', $commit) !== 1) {
            throw new RuntimeException('A site candidate needs a repository name and a full commit SHA.');
        }

        return $this->locked(function () use ($repo, $commit, $source): array {
            $state = $this->registry();
            $before = $this->registryBytes();
            $history = new SiteCandidateHistory($this->host->root());
            $restore = $history->remember($state[$repo] ?? null, $before !== null);
            $record = $this->build($repo, $commit, $source);
            if (isset($state[$repo]) && ($state[$repo]['name'] ?? null) !== $record['name']) {
                throw new RuntimeException('The candidate changed its package identity; the previous selection was preserved.');
            }
            $history->snapshot($record);
            if ($this->registryBytes() !== $before) {
                throw new RuntimeException('The site-project registry changed during the build. Nothing was published; preserve the new artifact and inspect the concurrent change.');
            }
            $record['restore'] = $restore;
            $state[$repo] = $record;
            $this->host->saveCandidates($state);

            return $record;
        });
    }

    private function build(string $repo, string $commit, string $source): array
    {
        $commit = strtolower($commit);
        $root = $this->host->root();
        $origin = self::origin($repo, $source);

        if ($repo === KitSiteHost::STARTER_REPO) {
            return $this->installStarter($commit, $source, $origin);
        }

        $identity = $repo.'-'.substr($commit, 0, 12).'-'.bin2hex(random_bytes(6));
        $src = $root.'/candidates/src/'.$identity;
        self::assertFresh($src);
        File::ensureDirectoryExists(dirname($src));

        try {
            $git = new CertificateGit($src);
            $git->cloneFrom($origin, fn (array $command, string $cwd, array $env): string => $this->run($command, 'git clone', $cwd, $env));
            // Without a package.json this is a PHP package, kept below as the
            // source tree Composer copies into the host.
            $npm = trim($this->run($git->command(['ls-tree', '--name-only', $commit, '--', 'package.json']), 'git ls-tree', $git->root(), $git->environment())) !== '';
            $this->run($npm ? $git->command(['checkout', '--quiet', '--detach', $commit]) : $git->checkoutWithLinksAsFiles($commit),
                'git checkout', $git->root(), $git->environment());
            $head = strtolower(trim($this->run($git->command(['rev-parse', 'HEAD']), 'git rev-parse', $git->root(), $git->environment())));
            if ($head !== $commit) {
                throw new RuntimeException("Asked for {$repo} at {$commit}, but the clone holds {$head}. Check the commit is pushed.");
            }

            // A PHP package (no package.json): kept as a source tree the host
            // installs through a Composer path repository (KitSiteHost::composerInstalls).
            if (! is_file($src.'/package.json') && is_file($src.'/composer.json')) {
                $composer = json_decode((string) file_get_contents($src.'/composer.json'), true) ?: [];
                $name = strtolower((string) ($composer['name'] ?? ''));
                if (! in_array($name, KitManifest::read()['composer'], true)) {
                    throw new RuntimeException("{$repo} ({$name}) is not a package the kit site host installs (resources/kit-site/kit.json).");
                }
                $kept = $root.'/candidates/composer/'.$identity;
                self::assertFresh($kept);
                File::ensureDirectoryExists(dirname($kept));
                $version = KitSiteHost::changelogVersion((string) @file_get_contents($src.'/CHANGELOG.md'));
                $this->wipe($src.'/.git');
                if (! @rename($src, $kept)) {
                    throw new RuntimeException("Could not keep the {$repo} source tree at {$kept}.");
                }
                $record = ['name' => $name, 'kind' => 'composer', 'commit' => $commit, 'path' => $kept, 'version' => $version,
                    'source' => $source === 'local' ? 'local:'.$origin : 'github'];
            }
        } catch (RuntimeException $e) {
            $this->wipe($src);

            throw $e;
        }
        if (isset($record)) {
            return $record;
        }

        try {
            $manifest = json_decode((string) @file_get_contents($src.'/package.json'), true) ?: [];
            $name = (string) ($manifest['name'] ?? '');
            if (! in_array($name, KitManifest::read()['npm'], true)) {
                throw new RuntimeException("{$repo} ({$name}) is not a package the kit site host installs (resources/kit-site/kit.json).");
            }

            $npm = (string) config('lab.kit_site.npm');
            ScriptFreeNpmPack::assertSupported($npm, fn (array $command): string => $this->run($command, 'npm version', $src));
            // Some kit repos gitignore package-lock.json (react-fancy, fancy-map
            // and fancy-code, measured 2026-11-11), and `npm ci` refuses them.
            // Their candidate is built from a fresh resolve: NOT reproducible from
            // the commit, so the record says so and the command prints it.
            $locked = is_file($src.'/package-lock.json') || is_file($src.'/npm-shrinkwrap.json');
            $this->run([$npm, $locked ? 'ci' : 'install', '--no-audit', '--no-fund'], $locked ? 'npm ci' : 'npm install', $src);
            // react-fancy's declaration build runs out of memory at node's
            // default heap (measured 2026-11-11: ERR_WORKER_OUT_OF_MEMORY).
            $this->run([$npm, 'run', 'build'], 'npm run build', $src,
                ['NODE_OPTIONS' => '--max-old-space-size='.(int) config('lab.kit_site.build_memory_mb')]);
            $destination = $root.'/candidates/'.$identity;
            self::assertFresh($destination);
            File::ensureDirectoryExists($destination);
            $packed = ScriptFreeNpmPack::run($npm, $destination, fn (array $command): string => $this->run($command, 'npm pack', $src));
            $pack = is_array($packed) ? ($packed[0] ?? null) : null;
            if (! is_array($pack) || ($pack['name'] ?? null) !== $name || ! is_string($pack['integrity'] ?? null)) {
                throw new RuntimeException("npm pack of {$repo} did not report the tarball and integrity for {$name}.");
            }
            NpmCandidateEntries::assertPacked($destination, $pack, $name);
        } finally {
            $this->wipe($src);
        }

        $record = ['name' => $name, 'commit' => $commit, 'tarball' => $destination.'/'.$pack['filename'],
            'integrity' => (string) $pack['integrity'], 'version' => (string) ($pack['version'] ?? ''), 'lockfile' => $locked,
            'source' => $source === 'local' ? 'local:'.$origin : 'github'];

        return $record;
    }

    /**
     * A starter-kit candidate: the host is BUILT from it rather than having it
     * installed. A bare clone is kept (the build archives the commit from it),
     * after checking it holds the commit and that the commit is the starter kit.
     *
     * @return array<string,mixed>
     */
    private function installStarter(string $commit, string $source, string $origin): array
    {
        $root = $this->host->root();
        $clone = $root.'/candidates/starter/'.KitSiteHost::STARTER_REPO.'-'.substr($commit, 0, 12).'-'.bin2hex(random_bytes(6)).'.git';
        self::assertFresh($clone);
        File::ensureDirectoryExists(dirname($clone));

        try {
            $git = new CertificateGit($clone, bare: true);
            $git->cloneFrom($origin, fn (array $command, string $cwd, array $env): string => $this->run($command, 'git clone', $cwd, $env));
            $head = strtolower(trim($this->run($git->command(['rev-parse', '--verify', '--quiet', $commit.'^{commit}']), 'git rev-parse', $git->root(), $git->environment(), false)));
            if ($head !== $commit) {
                throw new RuntimeException('Asked for '.KitSiteHost::STARTER_REPO." at {$commit}, but the clone holds ".($head ?: 'no such commit').'. Check the commit is pushed (or use --source=local).');
            }
            $composer = json_decode($this->run($git->command(['show', $commit.':composer.json']), 'git show composer.json', $git->root(), $git->environment()), true) ?: [];
            $name = strtolower((string) ($composer['name'] ?? ''));
            if ($name !== KitSiteHost::STARTER_NAME) {
                throw new RuntimeException("{$commit} is {$name}, not ".KitSiteHost::STARTER_NAME.'.');
            }
            $version = KitSiteHost::changelogVersion($this->run($git->command(['show', $commit.':CHANGELOG.md']), 'git show CHANGELOG.md', $git->root(), $git->environment(), false));
        } catch (RuntimeException $e) {
            $this->wipe($clone);

            throw $e;
        }

        $record = ['name' => KitSiteHost::STARTER_NAME, 'kind' => 'starter', 'commit' => $commit, 'clone' => $clone,
            'version' => $version, 'source' => $source === 'local' ? 'local:'.$origin : 'github'];

        return $record;
    }

    private static function origin(string $repo, string $source): string
    {
        return match ($source) {
            'github' => 'https://github.com/Particle-Academy/'.$repo.'.git',
            'local' => dirname(base_path()).DIRECTORY_SEPARATOR.$repo,
            default => throw new RuntimeException("--source is github or local, not {$source}."),
        };
    }

    public function restore(string $repo): ?array
    {
        return $this->locked(function () use ($repo): ?array {
            $state = $this->registry();
            $before = $this->registryBytes();
            if (! isset($state[$repo])) {
                throw new RuntimeException("No {$repo} candidate is in the site project; nothing to restore.");
            }
            $previous = (new SiteCandidateHistory($this->host->root()))->previous($state[$repo]);
            $registryExisted = $state[$repo]['restore']['registry_existed'];
            if ($this->registryBytes() !== $before) {
                throw new RuntimeException('The site-project registry changed during restore verification. Nothing was published.');
            }
            if ($previous === null) {
                unset($state[$repo]);
            } else {
                $state[$repo] = $previous;
            }
            if ($state === [] && ! $registryExisted) {
                $file = $this->host->root().'/candidates.json';
                if (! File::delete($file) || file_exists($file)) {
                    throw new RuntimeException('Cannot restore the prior absence of the site-project registry. Inspect its retained state before continuing.');
                }
            } else {
                $this->host->saveCandidates($state);
            }

            return $previous;
        });
    }

    /** Refuse a registry whose bytes cannot survive the normal serializer exactly. */
    private function registry(): array
    {
        $file = $this->host->root().'/candidates.json';
        if ((file_exists($file) || is_link($file)) && (new SafePaths($this->host->root()))->contained($file) === null) {
            throw new RuntimeException('Cannot verify the site-project registry inside its configured root. Nothing was changed.');
        }
        $state = $this->host->candidates();
        $raw = $this->registryBytes();
        if ($raw !== null && $raw !== json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") {
            throw new RuntimeException('The site-project registry cannot be round-tripped byte-exactly. Nothing was changed; preserve and inspect its formatting or value types.');
        }

        return $state;
    }

    private function registryBytes(): ?string
    {
        $file = $this->host->root().'/candidates.json';

        return is_file($file) ? File::get($file) : null;
    }

    private function locked(\Closure $action): mixed
    {
        File::ensureDirectoryExists($this->host->root().'/candidates');
        $lock = fopen($this->host->root().'/candidates.lock', 'c+');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the site-project candidate transaction.');
        }
        try {
            return $action();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Remove a clone. git writes its object files read-only, and on Windows
     * File::deleteDirectory() fails on those without saying so, which left the
     * next install refusing an "already exists" directory.
     */
    private static function assertFresh(string $path): void
    {
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('The new candidate destination already exists; its bytes were preserved.');
        }
    }

    private function wipe(string $dir): void
    {
        if (! file_exists($dir) && ! is_link($dir)) {
            return;
        }
        $removed = (new SafePaths($this->host->root().'/candidates'))->delete($dir);
        if (! $removed['ok']) {
            throw new RuntimeException('Could not remove the contained temporary candidate: '.$removed['error']);
        }
    }

    /**
     * @param  list<string>  $command
     * @param  array<string,string>  $env
     */
    private function run(array $command, string $what, string $path, array $env = [], bool $must = true): string
    {
        $result = Process::path($path)->env($env)->timeout((int) config('lab.kit_site.build_timeout'))->run($command);
        if (! $result->successful()) {
            if (! $must) {
                return '';
            }
            throw new RuntimeException("{$what} failed: ".trim(substr($result->errorOutput() ?: $result->output(), -1500)));
        }

        return $result->output();
    }
}
