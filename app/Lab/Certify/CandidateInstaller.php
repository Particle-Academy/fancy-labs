<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\AgentChat\AgentChatGraphCandidate;
use App\Lab\AgentChat\AgentChatPackages;
use App\Lab\AgentFlo\AgentFloPackages;
use App\Lab\Audio\AudioPackages;
use App\Lab\CatalogHttp\CatalogPackages as CatalogHttpPackages;
use App\Lab\CatalogPython\CatalogPackages;
use App\Lab\ChatPython\ChatPackages;
use App\Lab\Cli\CliPackages;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\Cowork\CoworkPackages;
use App\Lab\Devtools\DevtoolsPackages;
use App\Lab\FeaturesPython\FeaturesPackages;
use App\Lab\FlowMcp\FlowMcpPackages;
use App\Lab\FunLab\FunLabPackages;
use App\Lab\GitAdapter\GitAdapterPackages;
use App\Lab\Graph\GraphPackages;
use App\Lab\HashChain\HashChainPackages;
use App\Lab\Heuristics\CollectorPackages;
use App\Lab\Heuristics\HeuristicsPackages;
use App\Lab\HttpGuard\HttpGuardPackages;
use App\Lab\InertiaServer\InertiaServerPackages;
use App\Lab\Lanes\ProcessDocRuntime;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Lanes\RustJsonHost;
use App\Lab\Lanes\RustPackages;
use App\Lab\LanguageTwins\TwinPackages;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelJobs\LaravelJobsPackages;
use App\Lab\Map\MapPackages;
use App\Lab\NativeUi\NativePackages;
use App\Lab\Passkeys\PasskeysPackages;
use App\Lab\PdfReaderPython\PdfPackages;
use App\Lab\Pixel\PixelPackages;
use App\Lab\Pwa\PwaPackages;
use App\Lab\Screens\ScreensPackages;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Sidecar\SidecarPackages;
use App\Lab\Sign\SignPackages;
use App\Lab\Template\TemplatePackages;
use App\Lab\Terminal\TerminalPackages;
use App\Lab\TradingCore\TradingCorePackages;
use App\Lab\Tui\TuiPackages;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Put an UNRELEASED commit of a package in front of the lab, from git.
 *
 * A certificate names a commit, and the release gates check it before the tag
 * exists, so the commit has to be benchmarked before it has a version. Without
 * this a release could never be certified: every lane would be running the last
 * published version.
 *
 * | ecosystem | how | where the commit is then read from |
 * |---|---|---|
 * | packagist | `composer require name:"dev-<branch>#<sha> as <version>"` | `vendor/composer/installed.json` source reference |
 * | npm writers/engines | exact clone, explicit private build/pack, retained runtime | verified artifact, installed integrity and loaded file |
 * | pypi | `pip install "name @ git+https://github.com/Particle-Academy/<repo>@<sha>"` into the selected shared or retained venv | PEP 610 `direct_url.json` |
 * | crates | rewrite `rev` in lanes/rust/Cargo.toml, `cargo update`, rebuild | Cargo.lock, baked in by build.rs |
 *
 * The commit must be on GitHub (any branch): the package managers fetch it from
 * there. The inline alias keeps a dev version satisfying the version ranges the
 * lab's other packages place on it.
 *
 * After installing, the installer READS BACK what the lab now holds and refuses
 * unless it is exactly the commit asked for. A package manager that quietly
 * resolved something else would otherwise produce a benchmark of the wrong
 * code, certified as the right one.
 *
 * `restore()` returns to the recorded baseline. Fixture candidates preserve
 * their predecessor's exact entry and artifacts, or refuse unverifiable history.
 */
class CandidateInstaller
{
    public function __construct(private readonly ?string $base = null) {}

    /**
     * @return array{ecosystem:string, name:string, repo:string, reference:string}
     */
    public function install(string $repo, string $commit, string $branch = 'main', ?string $alias = null, string $source = 'github'): array
    {
        return $this->withStateLock(fn () => $this->installLocked($repo, $commit, $branch, $alias, CandidateOrigin::make($repo, $source)));
    }

    private function installLocked(string $repo, string $commit, string $branch, ?string $alias, CandidateOrigin $origin): array
    {
        $commit = strtolower($commit);
        $target = $this->resolve($repo);

        // A package a retained fixture or document runtime loads, not the
        // lab itself: put where the fixture reads it, without editing a
        // committed manifest (App\Lab\Sidecar\SidecarCandidates).
        if (self::isFixturePackage($repo)) {
            $state = $this->state();
            if (RustPackages::find($repo) !== null && isset($state[$repo])) {
                RustJsonHost::verifySnapshot($state[$repo]);
            }
            $sidecar = new SidecarCandidates($this->base);
            $history = new FixtureCandidateHistory($sidecar->root($repo), $this->base());
            $restore = $history->remember($state[$repo] ?? null);
            if (DocumentPythonPackages::find($repo) !== null && $restore['previous'] === null) {
                $restore['shared_python'] = $history->sharedPythonSnapshot();
            }
            $entry = $sidecar->install($repo, $commit, $origin);
            if ($repo === AgentChatGraphCandidate::REPO) {
                if ($alias !== null) {
                    $entry['as'] = $alias;
                }
                AgentChatGraphCandidate::version($entry);
            }
            if (LaneNpmPackages::find($repo) !== null) {
                $entry['branch'] = $branch;
            }
            if (isset($restore['shared_python']) && $restore['shared_python'] !== $history->sharedPythonSnapshot()) {
                throw new RuntimeException('The shared Python baseline changed during installation. Prior state and the changed shared bytes were retained.');
            }
            $entry['artifact'] = $history->snapshot($entry);
            $entry['restore'] = $restore;
            $history->previous($entry);
            if (RustPackages::find($repo) !== null) {
                $entry['runtime'] = RustJsonHost::prepare($entry);
            }
            $state[$repo] = $entry;
            $this->saveState($state);
            RuntimeExecutors::forget();

            return $target + ['reference' => $commit];
        }

        if ($target['ecosystem'] === 'packagist') {
            return $this->installComposer($repo, $commit, $branch, $alias, $target, $origin);
        }
        if ($target['ecosystem'] === 'pypi') {
            return $this->installPython($repo, $commit, $branch, $target, $origin);
        }

        if ($origin->isLocal()) {
            throw new RuntimeException("--source=local does not cover {$repo}: its package manager installs it straight into the lab. Nothing was changed.");
        }

        $base = $this->base();
        $state = $this->state();
        $previous = $state[$repo]['original'] ?? $this->original($target);
        $standsIn = $target['ecosystem'] === 'packagist' ? ($alias ?? $this->aliasFor($target)) : $alias;

        if ($target['ecosystem'] === 'npm') {
            NpmCandidatePreflight::check($base, $repo, $commit, $target['name']);
        }

        match ($target['ecosystem']) {
            'npm' => $this->run([(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund',
                $target['name'].'@github:Particle-Academy/'.$repo.'#'.$commit], 'npm install', 1800),
            'crates' => $this->cargo($target, $commit),
        };

        RuntimeExecutors::forget();
        // Every package manager here fetches the commit from GitHub. The sites
        // lanes read source, branch and alias back as the candidate's provenance.
        $state[$repo] = ['ecosystem' => $target['ecosystem'], 'name' => $target['name'], 'commit' => $commit, 'original' => $previous,
            'source' => 'github', 'branch' => $branch, 'as' => $standsIn];
        $this->saveState($state);

        $installed = $this->installedReference($target);
        if ($installed !== $commit) {
            throw new RuntimeException("Asked for {$repo} at {$commit}, but the lab now holds ".($installed ?? 'no recorded commit')
                .'. Nothing benchmarked now would be the candidate. Run `php artisan lab:install-candidate '.$repo.' --restore` and check the commit is pushed.');
        }

        return $target + ['reference' => $commit];
    }

    private function pythonHistory(): ComposerCandidateHistory
    {
        $python = (new ExecutableFinder)->find((string) config('lab.lanes.python'));

        return new ComposerCandidateHistory($this->base(), (string) config('lab.lanes.python_venv'), $python);
    }

    private function installPython(string $repo, string $commit, string $branch, array $target, CandidateOrigin $origin): array
    {
        $state = $this->state();
        $previous = $state[$repo] ?? null;
        $original = $previous['original'] ?? $this->original($target);
        $environment = (string) config('lab.lanes.python_venv');
        $python = ProcessDocRuntime::venvPython($environment);
        $history = $this->pythonHistory();
        $directory = $history->begin($repo, $target['name'], $commit, $previous, $state);
        try {
            $run = fn (array $command, array $env): string => $this->run($command, 'Python candidate verification', 1800, null, $env);
            $plan = PythonCandidateGit::prepare($directory.'/source-proof', $python, $environment, $repo, $target['name'], $commit, $run, $origin);
            // Preserve the approved dependency set. Neither a cached wheel nor
            // line-ending conversion may substitute another commit's bytes.
            $this->run([$python, '-I', '-B', '-m', 'pip', 'install', '--disable-pip-version-check', '--force-reinstall', '--no-deps', '--no-cache-dir',
                $target['name'].' @ git+'.$origin->pipUrl().'@'.$commit], 'pip install', 1800, null, PythonCandidateGit::environment($this->base()));
            $proof = PythonCandidateGit::verify($plan, $python, $environment, $repo, $target['name'], $commit, $run, $origin);
            if ($this->installedReference($target) !== $commit) {
                throw new RuntimeException('The installed Python commit differs from the selected candidate.');
            }
            $state[$repo] = ['ecosystem' => 'pypi', 'name' => $target['name'], 'commit' => $commit, 'original' => $original,
                'source' => $origin->label(), 'branch' => $branch, 'as' => null, 'source_proof' => $proof, 'restore' => $history->seal($directory)];
            $history->commitInstall($directory, $state);
        } catch (Throwable $error) {
            try {
                $history->abort($directory);
            } catch (Throwable $recovery) {
                throw new RuntimeException($error->getMessage().' Exact Python recovery refused: '.$recovery->getMessage(), previous: $error);
            }
            RuntimeExecutors::forget();
            throw $error;
        }
        RuntimeExecutors::forget();

        return $target + ['reference' => $commit];
    }

    private function installComposer(string $repo, string $commit, string $branch, ?string $alias, array $target, CandidateOrigin $origin): array
    {
        $state = $this->state();
        $previous = $state[$repo] ?? null;
        $original = $previous['original'] ?? $this->original($target);
        $standsIn = $alias ?? (is_string($previous['as'] ?? null) && $previous['as'] !== '' ? $previous['as'] : $this->aliasFor($target));
        $history = new ComposerCandidateHistory($this->base());
        $directory = $history->begin($repo, $target['name'], $commit, $previous, $state);
        try {
            $branch = $this->composerRepository($origin, $repo, $commit, $branch);
            $this->run(['composer', 'require', '--no-interaction', '--update-with-dependencies',
                $target['name'].':dev-'.$branch.'#'.$commit.' as '.$standsIn], 'composer require', 1800);
            $installed = $this->installedReference($target);
            if ($installed !== $commit) {
                throw new RuntimeException("Asked for {$repo} at {$commit}, but the lab now holds ".($installed ?? 'no recorded commit').'.');
            }
            $entry = ['ecosystem' => 'packagist', 'name' => $target['name'], 'commit' => $commit, 'original' => $original,
                'source' => $origin->label(), 'branch' => $branch, 'as' => $standsIn, 'restore' => $history->seal($directory)];
            $state[$repo] = $entry;
            RuntimeExecutors::forget();
            $history->commitInstall($directory, $state);
        } catch (Throwable $error) {
            try {
                $history->abort($directory);
            } catch (Throwable $recovery) {
                throw new RuntimeException($error->getMessage().' Exact Composer recovery refused: '.$recovery->getMessage(), previous: $error);
            }
            throw $error;
        }

        return $target + ['reference' => $commit];
    }

    /**
     * Composer reads a local candidate from a private bare copy of the checkout,
     * on a branch of its own: it does not list a branch that is checked out in
     * another worktree. A candidate from GitHub must not find a copy left by an
     * earlier local install. Returns the branch to require.
     */
    private function composerRepository(CandidateOrigin $origin, string $repo, string $commit, string $branch): string
    {
        $name = 'repositories.'.$origin->composerRepository();
        if (! $origin->isLocal()) {
            if (str_contains((string) @file_get_contents($this->base().'/composer.json'), '"'.$origin->composerRepository().'"')) {
                $this->run(['composer', 'config', '--unset', $name], 'composer config', 300);
            }

            return $branch;
        }
        $parent = $this->base().'/storage/app/composer-local-candidates';
        File::ensureDirectoryExists($parent);
        $git = new CertificateGit($parent.'/'.$repo.'-'.substr($commit, 0, 12).'-'.bin2hex(random_bytes(6)).'.git', bare: true);
        $run = fn (array $command, string $cwd, array $env): string => $this->run($command, 'local candidate copy', 1800, $cwd, $env);
        $git->cloneFrom($origin->gitUrl(), $run);
        // Refuses when no branch of the checkout holds the commit.
        $run($git->command(['update-ref', 'refs/heads/lab-candidate', $commit]), $git->root(), $git->environment());
        $this->run(['composer', 'config', $name, 'vcs', str_replace('\\', '/', $git->root())], 'composer config', 300);

        return 'lab-candidate';
    }

    /** A package a retained fixture or document runtime loads, never the lab itself. */
    private static function isFixturePackage(string $repo): bool
    {
        if (SharedNpmPackages::find($repo) !== null) {
            return true;
        }

        return TradingCorePackages::find($repo) !== null || FlowMcpPackages::find($repo) !== null || CatalogPackages::find($repo) !== null || FeaturesPackages::find($repo) !== null || PdfPackages::find($repo) !== null || ChatPackages::find($repo) !== null || CatalogHttpPackages::find($repo) !== null || AudioPackages::find($repo) !== null || TuiPackages::find($repo) !== null || PwaPackages::find($repo) !== null || DevtoolsPackages::find($repo) !== null || NativePackages::find($repo) !== null || CollectorPackages::find($repo) !== null || HashChainPackages::find($repo) !== null || HeuristicsPackages::find($repo) !== null || TerminalPackages::find($repo) !== null || AgentFloPackages::find($repo) !== null || SidecarPackages::find($repo) !== null || PasskeysPackages::find($repo) !== null || CoworkPackages::find($repo) !== null || CliPackages::find($repo) !== null
            || AgentChatPackages::find($repo) !== null || FunLabPackages::find($repo) !== null || SignPackages::find($repo) !== null
            || TemplatePackages::find($repo) !== null || PixelPackages::find($repo) !== null || GraphPackages::find($repo) !== null || MapPackages::find($repo) !== null || ScreensPackages::find($repo) !== null || InertiaServerPackages::find($repo) !== null || HttpGuardPackages::find($repo) !== null
            || GitAdapterPackages::find($repo) !== null || DocumentPythonPackages::find($repo) !== null || LaneNpmPackages::find($repo) !== null || LaravelJobsPackages::find($repo) !== null || LaravelHostPackages::find($repo) !== null || ConnectorForwardPackages::find($repo) !== null
            || TwinPackages::find($repo) !== null || RustPackages::find($repo) !== null;
    }

    /** Restore the recorded baseline; never guess that a fixture had none. */
    public function restore(string $repo): array
    {
        return $this->withStateLock(fn () => $this->restoreLocked($repo));
    }

    private function restoreLocked(string $repo): array
    {
        $state = $this->state();
        $entry = $state[$repo] ?? null;
        if ($entry === null) {
            throw new RuntimeException("No candidate of {$repo} is installed by lab:install-candidate; nothing to restore.");
        }

        if (self::isFixturePackage($repo)) {
            $history = new FixtureCandidateHistory((new SidecarCandidates($this->base))->root($repo), $this->base());
            $previous = $history->previous($entry);
            if (RustPackages::find($repo) !== null && $previous !== null) {
                RustJsonHost::verifySnapshot($previous);
            }
            if (DocumentPythonPackages::find($repo) !== null && $previous === null) {
                $baseline = $entry['restore']['shared_python'] ?? null;
                if (! is_array($baseline) || $baseline !== $history->sharedPythonSnapshot()) {
                    throw new RuntimeException('Cannot verify the preserved shared Python baseline. Candidate selection and shared bytes were not changed.');
                }
            }
            if ($previous === null) {
                unset($state[$repo]);
            } else {
                $state[$repo] = $previous;
            }
            $this->saveState($state);
            RuntimeExecutors::forget();

            return ['repo' => $repo, 'restored' => $previous['commit'] ?? '(no previous candidate; artifact files retained)'];
        }

        if (($entry['ecosystem'] ?? null) === 'packagist') {
            $previous = (new ComposerCandidateHistory($this->base()))->restore($repo, $entry, $state);
            RuntimeExecutors::forget();

            return ['repo' => $repo, 'restored' => $previous['commit'] ?? '(exact prior dependency snapshot)'];
        }
        if (($entry['ecosystem'] ?? null) === 'pypi') {
            $previous = $this->pythonHistory()->restore($repo, $entry, $state);
            RuntimeExecutors::forget();

            return ['repo' => $repo, 'restored' => $previous['commit'] ?? '(exact prior Python environment snapshot)'];
        }

        $original = (string) $entry['original'];
        $target = $this->resolve($repo);

        match ($entry['ecosystem']) {
            'npm' => $this->run(['npm', 'install', '--no-audit', '--no-fund', $entry['name'].'@'.$original], 'npm install', 1800),
            'crates' => $this->cargo($target, $original),
        };

        if ($entry['ecosystem'] === 'npm') {
            $this->putNpmRangeBack((string) $entry['name'], $original);
        }

        RuntimeExecutors::forget();
        unset($state[$repo]);
        $this->saveState($state);

        return ['repo' => $repo, 'restored' => $original];
    }

    /**
     * `npm install name@<range>` saves a caret on the version it resolved, in
     * package.json and in the lockfile's root, so a restore that reported the
     * range left `^x.y.z` behind (2026-11-15). Put the recorded range back in
     * both, keeping what npm installed. Edits the one declaration textually,
     * so nothing else in either file is reformatted.
     */
    private function putNpmRangeBack(string $name, string $range): void
    {
        $manifestPath = $this->base().'/package.json';
        $manifest = json_decode((string) @file_get_contents($manifestPath), true) ?: [];
        $written = null;
        foreach (['dependencies', 'devDependencies', 'optionalDependencies'] as $section) {
            if (isset($manifest[$section][$name]) && is_string($manifest[$section][$name])) {
                $written = $manifest[$section][$name];
                break;
            }
        }
        if ($written === null || $written === $range) {
            return;
        }

        $from = json_encode($name, JSON_UNESCAPED_SLASHES).': '.json_encode($written, JSON_UNESCAPED_SLASHES);
        $to = json_encode($name, JSON_UNESCAPED_SLASHES).': '.json_encode($range, JSON_UNESCAPED_SLASHES);
        foreach ([$manifestPath, $this->base().'/package-lock.json'] as $file) {
            if (is_file($file)) {
                file_put_contents($file, str_replace($from, $to, (string) file_get_contents($file)));
            }
        }
    }

    /** @return array<string, array<string,mixed>> */
    public function state(): array
    {
        $file = (string) config('lab.certify.candidates');
        if (! is_file($file)) {
            if (file_exists($file) || is_link($file)) {
                throw new RuntimeException('Candidate state is not a readable regular file; nothing may be replaced or restored.');
            }

            return [];
        }
        try {
            $state = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('Cannot read the candidate state; nothing may be replaced or restored.', previous: $e);
        }
        if (! is_array($state) || ($state !== [] && array_is_list($state)) || count(array_filter($state, 'is_array')) !== count($state)) {
            throw new RuntimeException('Invalid candidate state; nothing may be replaced or restored.');
        }

        return $state;
    }

    /**
     * Where a package comes from: the lab's lane map, else what is installed.
     *
     * @return array{ecosystem:string, name:string, repo:string}
     */
    public function resolve(string $repo): array
    {
        if (($shared = SharedNpmPackages::find($repo)) !== null) {
            return ['ecosystem' => $shared['ecosystem'], 'name' => $shared['name'], 'repo' => $repo];
        }
        if (($rust = RustPackages::find($repo)) !== null) {
            return ['ecosystem' => $rust['ecosystem'], 'name' => $rust['name'], 'repo' => $repo];
        }
        if (($package = HashChainPackages::find($repo) ?? AgentFloPackages::find($repo)) !== null) {
            return ['ecosystem' => $package['ecosystem'], 'name' => $package['name'], 'repo' => $repo];
        }
        if (($terminal = TerminalPackages::find($repo)) !== null) {
            return ['ecosystem' => $terminal['ecosystem'], 'name' => $terminal['name'], 'repo' => $repo];
        }
        $fixture = TradingCorePackages::find($repo) ?? FlowMcpPackages::find($repo) ?? CatalogPackages::find($repo) ?? FeaturesPackages::find($repo) ?? PdfPackages::find($repo) ?? ChatPackages::find($repo) ?? CatalogHttpPackages::find($repo) ?? AudioPackages::find($repo) ?? TuiPackages::find($repo) ?? PwaPackages::find($repo) ?? DevtoolsPackages::find($repo) ?? NativePackages::find($repo) ?? CollectorPackages::find($repo) ?? HeuristicsPackages::find($repo) ?? ScreensPackages::find($repo) ?? SidecarPackages::find($repo) ?? PasskeysPackages::find($repo) ?? CoworkPackages::find($repo) ?? CliPackages::find($repo) ?? AgentChatPackages::find($repo) ?? FunLabPackages::find($repo) ?? SignPackages::find($repo) ?? TemplatePackages::find($repo) ?? PixelPackages::find($repo) ?? GraphPackages::find($repo) ?? MapPackages::find($repo) ?? InertiaServerPackages::find($repo) ?? HttpGuardPackages::find($repo) ?? GitAdapterPackages::find($repo) ?? LaravelJobsPackages::find($repo) ?? LaravelHostPackages::find($repo) ?? ConnectorForwardPackages::find($repo) ?? TwinPackages::find($repo);
        if ($fixture !== null) {
            return ['ecosystem' => $fixture['ecosystem'], 'name' => $fixture['name'], 'repo' => $repo];
        }

        $entry = CertifiedPackages::find($repo);
        if ($entry !== null) {
            return ['ecosystem' => $entry['ecosystem'], 'name' => $entry['name'], 'repo' => $repo];
        }

        $installed = json_decode((string) @file_get_contents($this->base().'/vendor/composer/installed.json'), true) ?: [];
        foreach ($installed['packages'] ?? [] as $p) {
            if (UsedPackages::repoFor((string) $p['name'], 'packagist', (string) ($p['source']['url'] ?? '')) === $repo
                && str_starts_with((string) $p['name'], 'particle-academy/')) {
                return ['ecosystem' => 'packagist', 'name' => (string) $p['name'], 'repo' => $repo];
            }
        }

        foreach (glob($this->base().'/node_modules/@particle-academy/*/package.json') ?: [] as $manifest) {
            $json = json_decode((string) file_get_contents($manifest), true) ?: [];
            $url = is_array($json['repository'] ?? null) ? ($json['repository']['url'] ?? '') : ($json['repository'] ?? '');
            if (isset($json['name']) && UsedPackages::repoFor((string) $json['name'], 'npm', (string) $url) === $repo) {
                return ['ecosystem' => 'npm', 'name' => (string) $json['name'], 'repo' => $repo];
            }
        }

        throw new RuntimeException("{$repo} is not a package the lab installs. A candidate can only be installed for a package a lane or a built site actually loads.");
    }

    /** The commit the lab now holds for a package, read from disk, or null. */
    public function installedReference(array $target): ?string
    {
        $base = $this->base();

        $found = match ($target['ecosystem']) {
            'packagist' => UsedPackages::composerClosure(
                (json_decode((string) @file_get_contents($base.'/vendor/composer/installed.json'), true) ?: [])['packages'] ?? [],
                [$target['name']],
            ),
            'npm' => UsedPackages::npmClosure($base, [$target['name']]),
            'crates' => UsedPackages::cargoClosure($base.'/lanes/rust/Cargo.lock', [$target['name']]),
            'pypi' => [['name' => $target['name'], 'reference' => ProcessDocRuntime::commitOf(json_decode(
                Process::path($base)->run(PythonCandidateGit::readbackCommand(ProcessDocRuntime::venvPython((string) config('lab.lanes.python_venv')),
                    (string) config('lab.lanes.python_venv'), $target['name']))
                    ->output(), true) ?: [])]],
        };

        foreach ($found as $entry) {
            if ($entry['name'] === $target['name']) {
                return $entry['reference'];
            }
        }

        return null;
    }

    private function cargo(array $target, string $rev): void
    {
        $toml = $this->base().'/lanes/rust/Cargo.toml';
        $text = (string) file_get_contents($toml);
        $pattern = '/^('.preg_quote($target['name'], '/').'\s*=\s*\{[^}]*rev\s*=\s*")([0-9a-f]{7,40})(")/m';

        if (preg_match($pattern, $text) !== 1) {
            throw new RuntimeException("lanes/rust/Cargo.toml has no rev-pinned {$target['name']} dependency to move.");
        }

        File::put($toml, (string) preg_replace($pattern, '${1}'.$rev.'${3}', $text, 1));

        $this->run([(string) config('lab.lanes.cargo'), 'update', '-p', $target['name']], 'cargo update', 1800, $this->base().'/lanes/rust');
        $this->run([(string) config('lab.lanes.cargo'), 'build', '--release', '--target-dir', (string) config('lab.lanes.rust_target')],
            'cargo build', 1800, $this->base().'/lanes/rust');
    }

    /** What to return to on --restore: the constraint or pin before the candidate. */
    private function original(array $target): string
    {
        $base = $this->base();

        return match ($target['ecosystem']) {
            'packagist' => (string) ((json_decode((string) file_get_contents($base.'/composer.json'), true) ?: [])['require'][$target['name']]
                ?? throw new RuntimeException("{$target['name']} is not a direct requirement in composer.json.")),
            'npm' => (string) (((json_decode((string) file_get_contents($base.'/package.json'), true) ?: [])['dependencies'][$target['name']]
                ?? (json_decode((string) file_get_contents($base.'/package.json'), true) ?: [])['devDependencies'][$target['name']] ?? null)
                ?? throw new RuntimeException("{$target['name']} is not a direct dependency in package.json.")),
            'pypi' => preg_match('/^'.preg_quote($target['name'], '/').'\s*(==[^\s#]+)/m', (string) file_get_contents($base.'/lanes/python/requirements.txt'), $m) === 1
                ? $m[1] : throw new RuntimeException("{$target['name']} is not pinned in lanes/python/requirements.txt."),
            'crates' => preg_match('/^'.preg_quote($target['name'], '/').'\s*=\s*\{[^}]*rev\s*=\s*"([0-9a-f]{7,40})"/m', (string) file_get_contents($base.'/lanes/rust/Cargo.toml'), $m) === 1
                ? $m[1] : throw new RuntimeException("{$target['name']} is not rev-pinned in lanes/rust/Cargo.toml."),
        };
    }

    private function aliasFor(array $target): string
    {
        $installed = json_decode((string) @file_get_contents($this->base().'/vendor/composer/installed.json'), true) ?: [];
        foreach ($installed['packages'] ?? [] as $p) {
            if ($p['name'] === $target['name'] && preg_match('/^v?(\d+\.\d+\.\d+)/', (string) $p['version'], $m) === 1) {
                return $m[1];
            }
        }

        throw new RuntimeException("Cannot tell which version {$target['name']} is standing in for; pass --as=<version>.");
    }

    /** @param list<string> $command */
    private function run(array $command, string $what, int $timeout, ?string $path = null, array $environment = []): string
    {
        $result = Process::path($path ?? $this->base())->timeout($timeout)->env($environment)->run($command);

        if (! $result->successful()) {
            throw new RuntimeException("{$what} failed: ".trim($result->errorOutput() ?: $result->output()));
        }

        return $result->output();
    }

    private function saveState(array $state): void
    {
        $file = (string) config('lab.certify.candidates');
        File::ensureDirectoryExists(dirname($file));
        try {
            $bytes = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
        } catch (\JsonException $e) {
            throw new RuntimeException('Cannot encode candidate history; prior state and artifacts were retained.', previous: $e);
        }
        File::replace($file, $bytes);
        if (file_get_contents($file) !== $bytes) {
            throw new RuntimeException('Candidate state could not be verified after writing; artifact files were retained.');
        }
    }

    private function withStateLock(callable $operation): mixed
    {
        $file = (string) config('lab.certify.candidates');
        File::ensureDirectoryExists(dirname($file));
        // Never unlink this file: all writers must keep locking the same inode.
        $lock = @fopen($file.'.lock', 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the candidate transaction lock. Nothing was changed.');
        }
        try {
            $deadline = microtime(true) + 30;
            while (! flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Another candidate operation is still running; nothing was changed. Retry after it finishes.');
                }
                usleep(50000);
            }
            foreach (['Composer' => 'composer', 'Python' => 'python'] as $name => $kind) {
                $pending = $this->base().'/storage/app/'.$kind.'-candidate-history/pending.json';
                if (file_exists($pending) || is_link($pending)) {
                    throw new RuntimeException('An unfinished '.$name.' transaction is preserved; inspect its journal before changing candidates.');
                }
            }

            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function base(): string
    {
        return $this->base ?? base_path();
    }
}
