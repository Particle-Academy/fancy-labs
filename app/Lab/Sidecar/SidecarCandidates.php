<?php

declare(strict_types=1);

namespace App\Lab\Sidecar;

use App\Lab\AgentChat\AgentChatPackages;
use App\Lab\AgentFlo\AgentFloPackages;
use App\Lab\Audio\AudioPackages;
use App\Lab\CatalogHttp\CatalogPackages as CatalogHttpPackages;
use App\Lab\CatalogPython\CatalogPackages;
use App\Lab\Certify\CandidateOrigin;
use App\Lab\Certify\CertificateGit;
use App\Lab\Certify\DocumentPythonPackages;
use App\Lab\Certify\LaneNpmPackages;
use App\Lab\Certify\PythonCandidateGit;
use App\Lab\Certify\SharedNpmPackages;
use App\Lab\ChatPython\ChatPackages;
use App\Lab\Cli\CliPackages;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\Cowork\CoworkPackages;
use App\Lab\Cowork\SocketCandidates;
use App\Lab\Devtools\DevtoolsPackages;
use App\Lab\FeaturesPython\FeaturesPackages;
use App\Lab\FlowMcp\FlowMcpPackages;
use App\Lab\FunLab\FunLabPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\GitAdapter\GitAdapterPackages;
use App\Lab\Graph\GraphPackages;
use App\Lab\HashChain\HashChainPackages;
use App\Lab\Heuristics\CollectorPackages;
use App\Lab\Heuristics\HeuristicsPackages;
use App\Lab\HttpGuard\HttpGuardPackages;
use App\Lab\InertiaServer\InertiaServerPackages;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Lanes\ProcessDocRuntime;
use App\Lab\Lanes\RustPackages;
use App\Lab\LanguageTwins\TwinPackages;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelJobs\LaravelJobsPackages;
use App\Lab\Map\MapPackages;
use App\Lab\NativeUi\NativePackages;
use App\Lab\NpmCandidateEntries;
use App\Lab\Passkeys\PasskeysPackages;
use App\Lab\PdfReaderPython\PdfPackages;
use App\Lab\Pixel\PixelPackages;
use App\Lab\Pwa\PwaPackages;
use App\Lab\Screens\ScreensPackages;
use App\Lab\ScriptFreeNpmPack;
use App\Lab\Sign\SignPackages;
use App\Lab\Template\TemplatePackages;
use App\Lab\Terminal\TerminalPackages;
use App\Lab\TradingCore\TradingCorePackages;
use App\Lab\Tui\TuiPackages;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Retained installation for fixture packages and migrated Python document
 * writers. Called by CandidateInstaller, so the state lives in the
 * same file (`lab.certify.candidates`), `--list` and `--restore` work as for
 * every other lab candidate, and the records/kit-host page shows them.
 *
 * Each is put where its runtime loads it WITHOUT editing a committed manifest
 * (composer.json, package.json, requirements.txt), which other agents share:
 *
 * | ecosystem | how | read back |
 * |---|---|---|
 * | packagist | clone at the SHA, keep the tree; SidecarHost requires it by path | the clone's HEAD, checked before the tree is kept |
 * | npm | clone, build and pack; install into a retained private runtime, or let a fixture project install the tarball | hidden lockfile integrity = the packed tarball's |
 * | pypi | seed a private venv with the current framework bytes; pip install the candidate there | PEP 610 `direct_url.json` |
 *
 * Why npm is packed rather than installed from git: a git install has no
 * dist/ (the repo does not track it and has no `prepare` script), so it would
 * install a package that cannot be imported.
 *
 * CandidateInstaller retains and verifies the previous candidate for restore.
 * Each install has a fresh directory, including tarballs whose package/version
 * filename is the same as an earlier candidate's.
 */
final class SidecarCandidates
{
    private bool $privateBuild = false;

    private ?CandidateOrigin $origin = null;

    private const ROOTS = [
        SharedNpmPackages::class => 'shared_npm',
        TradingCorePackages::class => 'trading_core',
        FlowMcpPackages::class => 'flow_mcp',
        CatalogPackages::class => 'catalog_python',
        FeaturesPackages::class => 'features_python',
        PdfPackages::class => 'pdf_reader_python',
        ChatPackages::class => 'chat_python',
        CatalogHttpPackages::class => 'catalog_http',
        TuiPackages::class => 'tui',
        AudioPackages::class => 'audio',
        PwaPackages::class => 'pwa', DevtoolsPackages::class => 'devtools', NativePackages::class => 'native_ui',
        CollectorPackages::class => 'heuristics_collector',
        HashChainPackages::class => 'hash_chain',
        HeuristicsPackages::class => 'heuristics_python',
        AgentFloPackages::class => 'agent_flo',
        TerminalPackages::class => 'terminal',
        ScreensPackages::class => 'screens',
        SidecarPackages::class => 'sidecar', PasskeysPackages::class => 'passkeys', CoworkPackages::class => 'cowork',
        CliPackages::class => 'cli', AgentChatPackages::class => 'agent_chat', FunLabPackages::class => 'fun_lab',
        SignPackages::class => 'sign', TemplatePackages::class => 'template', PixelPackages::class => 'pixel', GraphPackages::class => 'graph', MapPackages::class => 'map',
        InertiaServerPackages::class => 'inertia_server', HttpGuardPackages::class => 'http_guard', GitAdapterPackages::class => 'git_adapter',
        LaravelJobsPackages::class => 'laravel_jobs', LaravelHostPackages::class => 'laravel_host', ConnectorForwardPackages::class => 'connector_forward',
        TwinPackages::class => 'language_twins',
        RustPackages::class => 'rust_candidates',
    ];

    public function __construct(private readonly ?string $base = null) {}

    /** @return array<string,mixed> the state record */
    public function install(string $repo, string $commit, ?CandidateOrigin $origin = null): array
    {
        $this->origin = $origin ?? CandidateOrigin::make($repo);
        $commit = strtolower($commit);
        $package = $this->package($repo);
        $this->privateBuild = CatalogHttpPackages::find($repo) !== null || AudioPackages::find($repo) !== null || TuiPackages::find($repo) !== null || TradingCorePackages::find($repo) !== null || FlowMcpPackages::find($repo) !== null || PwaPackages::find($repo) !== null || DevtoolsPackages::find($repo) !== null || NativePackages::find($repo) !== null || CollectorPackages::find($repo) !== null || LaneNpmPackages::find($repo) !== null || GraphPackages::find($repo) !== null || MapPackages::find($repo) !== null || ScreensPackages::find($repo) !== null
            || $repo === InertiaServerPackages::NODE_REPO || TwinPackages::find($repo) !== null || TerminalPackages::find($repo) !== null || $repo === 'fancy-expr'
            || SharedNpmPackages::find($repo) !== null || isset(SocketCandidates::PACKAGES[$repo]);
        $root = $this->root($repo).'/install-'.bin2hex(random_bytes(12));
        File::ensureDirectoryExists($root);

        $record = ['ecosystem' => $package['ecosystem'], 'name' => $package['name'], 'commit' => $commit, 'original' => '', 'source' => $this->origin->label(), 'branch' => 'main'];

        $record += match (true) {
            $package['ecosystem'] === 'crates' => $this->keepRustTree($repo, $commit, $package['name'], $root),
            $package['ecosystem'] === 'packagist' => $this->keepTree($repo, $commit, $package['name'], $root),
            // Packed only: the passkeys fixture project installs the tarball
            // itself (App\Lab\Passkeys\PasskeysFixture), so the lab's own
            // node_modules is never touched.
            $package['ecosystem'] === 'npm' && ($package['target'] ?? null) === 'fixture' => $this->pack($repo, $commit, $package['name'], $root),
            $package['ecosystem'] === 'npm' => $this->packAndInstall($repo, $commit, $package['name'], $root),
            $package['ecosystem'] === 'pypi' => $this->pipInstall($repo, $commit, $package['name'], $root, $package['requires'] ?? []),
        };
        // One repo, two packages: the npm package packed from the same commit.
        if (isset($package['companion_npm'])) {
            $record['npm'] = ['name' => $package['companion_npm']] + $this->pack($repo, $commit, $package['companion_npm'], $root);
        }

        return $record;
    }

    public function root(string $repo): string
    {
        if (LaneNpmPackages::find($repo) !== null) {
            return LaneNpmPackages::candidateRoot();
        }
        if (DocumentPythonPackages::find($repo) !== null) {
            return DocumentPythonPackages::candidateRoot();
        }
        foreach (self::ROOTS as $packages => $key) {
            if ($packages::find($repo) !== null) {
                return rtrim($packages === ScreensPackages::class ? ScreensPackages::root() : (string) config('lab.'.$key.'.root'), '/\\').'/candidates';
            }
        }

        throw new RuntimeException("{$repo} is not a fixture package.");
    }

    /** All fixture candidate stores, shared by installation and garbage collection. @return list<string> */
    public static function candidateRoots(): array
    {
        $roots = [];
        foreach (self::ROOTS as $packages => $key) {
            $root = $packages === ScreensPackages::class ? ScreensPackages::availableRoot() : (string) config('lab.'.$key.'.root');
            if ($root !== null) {
                $roots[] = rtrim($root, '/\\').'/candidates';
            }
        }

        return array_values(array_unique([...$roots, DocumentPythonPackages::candidateRoot(), LaneNpmPackages::candidateRoot()]));
    }

    /** Every new fixture artifact is retained outside shared dependency directories. */
    public function retainsArtifact(string $repo): bool
    {
        $this->package($repo);

        return true;
    }

    private function package(string $repo): array
    {
        if (($shared = SharedNpmPackages::find($repo)) !== null) {
            return $shared;
        }

        return TradingCorePackages::find($repo) ?? FlowMcpPackages::find($repo) ?? CatalogPackages::find($repo) ?? FeaturesPackages::find($repo) ?? PdfPackages::find($repo) ?? ChatPackages::find($repo) ?? CatalogHttpPackages::find($repo) ?? AudioPackages::find($repo) ?? TuiPackages::find($repo) ?? PwaPackages::find($repo) ?? DevtoolsPackages::find($repo) ?? NativePackages::find($repo) ?? CollectorPackages::find($repo) ?? HashChainPackages::find($repo) ?? HeuristicsPackages::find($repo) ?? TerminalPackages::find($repo) ?? AgentFloPackages::find($repo) ?? ScreensPackages::find($repo) ?? SidecarPackages::find($repo) ?? PasskeysPackages::find($repo) ?? CoworkPackages::find($repo) ?? CliPackages::find($repo)
            ?? AgentChatPackages::find($repo) ?? FunLabPackages::find($repo) ?? SignPackages::find($repo) ?? TemplatePackages::find($repo)
            ?? PixelPackages::find($repo) ?? GraphPackages::find($repo) ?? MapPackages::find($repo) ?? InertiaServerPackages::find($repo) ?? HttpGuardPackages::find($repo) ?? GitAdapterPackages::find($repo) ?? DocumentPythonPackages::find($repo) ?? LaravelJobsPackages::find($repo) ?? LaravelHostPackages::find($repo) ?? ConnectorForwardPackages::find($repo)
            ?? TwinPackages::find($repo) ?? LaneNpmPackages::find($repo) ?? RustPackages::find($repo) ?? throw new RuntimeException("{$repo} is not a fixture package.");
    }

    private function keepRustTree(string $repo, string $commit, string $name, string $root): array
    {
        $tree = $root.'/rust/'.$repo.'-'.substr($commit, 0, 12);
        $this->clone($repo, $commit, $tree, linksAsFiles: true);
        $manifest = (string) @file_get_contents($tree.'/Cargo.toml');
        preg_match('/^\[package\]\s*$(.*?)(?=^\[|\z)/ms', $manifest, $package);
        preg_match('/^name\s*=\s*"([^"]+)"\s*$/m', $package[1] ?? '', $actual);
        preg_match('/^version\s*=\s*"([0-9]+\.[0-9]+\.[0-9]+(?:[-+][^"]+)?)"\s*$/m', $package[1] ?? '', $version);
        if (($actual[1] ?? null) !== $name || ! isset($version[1])) {
            throw new RuntimeException('The Rust candidate manifest does not identify the requested package and version.');
        }
        self::wipe($tree.'/.git');

        return ['kind' => 'rust-source', 'path' => $tree, 'version' => $version[1]];
    }

    /** @return array{kind:string, tarball:string, integrity:string, version:string} */
    private function pack(string $repo, string $commit, string $name, string $root): array
    {
        $src = $root.'/src/'.$repo.'-'.substr($commit, 0, 12);
        $npm = (string) config('lab.kit_site.npm');
        ScriptFreeNpmPack::assertSupported($npm, fn (array $command): string => $this->run($command, 'npm version', $this->base()));
        $this->clone($repo, $commit, $src);
        $scripts = $this->privateBuild ? ['--ignore-scripts'] : [];

        try {
            // A repo that commits no lockfile (job-board gitignores it) is
            // built the way its own publish workflow builds it: `npm install`.
            // `npm ci` refuses outright without a lockfile. The same rule as
            // the kit site's candidates (KitSiteCandidates).
            // This native package commits its distributable. Preserve those exact
            // candidate bytes instead of rebuilding them with a new toolchain.
            if ($repo !== NativePackages::REPO) {
                is_file($src.'/package-lock.json') || is_file($src.'/npm-shrinkwrap.json')
                    ? $this->run([$npm, 'ci', ...$scripts, '--no-audit', '--no-fund'], 'npm ci', $src)
                    : $this->run([$npm, 'install', ...$scripts, '--no-audit', '--no-fund'], 'npm install (the repo commits no lockfile)', $src);
                $this->run([$npm, ...$scripts, 'run', 'build'], 'npm run build', $src);
            }
            $packed = ScriptFreeNpmPack::run($npm, $root, fn (array $command): string => $this->run($command, 'npm pack', $src));
        } finally {
            self::wipe($src);
        }
        $pack = is_array($packed) ? ($packed[0] ?? null) : null;
        if (! is_array($pack) || ($pack['name'] ?? null) !== $name || ! is_string($pack['integrity'] ?? null)) {
            throw new RuntimeException("npm pack of {$repo} did not report the tarball and integrity for {$name}.");
        }
        NpmCandidateEntries::assertPacked($root, $pack, $name);

        return ['kind' => 'fixture-tarball', 'tarball' => $root.'/'.$pack['filename'], 'integrity' => (string) $pack['integrity'], 'version' => (string) ($pack['version'] ?? '')];
    }

    /** @param array<string,mixed> $entry */
    public function restore(array $entry): void
    {
        throw new RuntimeException('Direct fixture removal is not a restore. Use CandidateInstaller to verify the recorded predecessor; nothing was removed.');
    }

    /** @return array{kind:string, path:string, version:?string} */
    private function keepTree(string $repo, string $commit, string $name, string $root): array
    {
        $tree = $root.'/composer/'.$repo.'-'.substr($commit, 0, 12);
        $this->clone($repo, $commit, $tree, linksAsFiles: true);
        $composer = json_decode((string) @file_get_contents($tree.'/composer.json'), true) ?: [];
        if (strtolower((string) ($composer['name'] ?? '')) !== $name) {
            self::wipe($tree);
            throw new RuntimeException("{$repo} at {$commit} is not {$name}.");
        }
        self::wipe($tree.'/.git');
        preg_match('/^## \[?v?(\d+\.\d+\.\d+[^\]\s]*)/m', (string) @file_get_contents($tree.'/CHANGELOG.md'), $m);

        return ['kind' => 'host-path', 'path' => $tree, 'version' => $m[1] ?? null];
    }

    /** @return array{kind:string, tarball:string, integrity:string, version:string} */
    private function packAndInstall(string $repo, string $commit, string $name, string $root): array
    {
        $pack = $this->pack($repo, $commit, $name, $root);
        $npm = (string) config('lab.kit_site.npm');
        $runtime = $root.'/runtime';
        File::ensureDirectoryExists($runtime);
        File::put($runtime.'/package.json', '{"private":true,"type":"module"}');
        $this->run([$npm, 'install', '--ignore-scripts', '--no-audit', '--no-fund', $pack['tarball']], 'isolated npm install', $runtime);
        $hidden = json_decode((string) @file_get_contents($runtime.'/node_modules/.package-lock.json'), true) ?: [];
        $installed = $hidden['packages']['node_modules/'.$name]['integrity'] ?? null;
        if ($installed !== $pack['integrity']) {
            throw new RuntimeException("Installed {$name}, but node_modules holds integrity ".($installed ?? 'none').", not the packed {$pack['integrity']}.");
        }

        return array_replace($pack, ['kind' => 'isolated-npm', 'path' => $root]);
    }

    /**
     * @param  list<string>  $requires  the kit's own packages the candidate depends on
     * @return array{kind:string, version:?string}
     */
    private function pipInstall(string $repo, string $commit, string $name, string $root, array $requires = []): array
    {
        $shared = (new SafePaths($this->base()))->contained((string) config('lab.lanes.python_venv'));
        if ($shared === null || ! is_dir($shared)) {
            throw new RuntimeException('The Python fixture needs its existing lanes environment to seed approved dependencies; nothing was changed.');
        }
        $this->run([$this->python(), '-B', '-m', 'venv', $root.'/venv'], 'create isolated Python venv', $root);
        // Keep the fixture's already-installed framework dependencies at their
        // exact versions. Never expose shared site-packages to the new process.
        $sites = array_merge(glob($shared.'/Lib/site-packages') ?: [], glob($shared.'/lib/python*/site-packages') ?: []);
        if (count($sites) !== 1 || (new SafePaths($shared))->contained($sites[0]) === null) {
            throw new RuntimeException('Cannot identify the Python fixture site-packages; isolated installation refused.');
        }
        $this->copySite($sites[0], $root.'/venv/'.substr($sites[0], strlen($shared) + 1));
        $python = ProcessDocRuntime::venvPython($root.'/venv');
        if ($requires !== []) {
            // The candidate is installed without its dependencies, so these come
            // first, as released: the newest version, as a new consumer gets it.
            $this->run([$python, '-I', '-B', '-m', 'pip', 'install', '--upgrade', '--disable-pip-version-check', '--no-deps', '--only-binary', ':all:', ...$requires],
                'pip install (the kit packages it depends on)', $this->base(), PythonCandidateGit::environment($root));
        }
        $run = fn (array $command, array $env): string => $this->run($command, 'Python candidate verification', $this->base(), $env);
        $plan = PythonCandidateGit::prepare($root.'/source-proof', $python, $root.'/venv', $repo, $name, $commit, $run, $this->origin);
        $this->run([$python, '-I', '-B', '-m', 'pip', 'install', '--force-reinstall', '--disable-pip-version-check', '--no-deps', '--no-cache-dir',
            $name.' @ git+'.$this->origin->pipUrl().'@'.$commit], 'pip install', $this->base(), PythonCandidateGit::environment($root));

        $probe = json_decode($this->run(PythonCandidateGit::readbackCommand($python, $root.'/venv', $name),
            'read back', $this->base()), true);
        if (($probe['commit'] ?? null) !== $commit) {
            throw new RuntimeException("Asked for {$repo} at {$commit}, but the isolated venv holds ".($probe['commit'] ?? 'no recorded commit').'.');
        }
        if ($requires !== []) {
            // Offline, and it installs nothing: fails when the candidate declares a
            // dependency this environment does not hold, or not in its range.
            $this->run([$python, '-I', '-B', '-m', 'pip', 'install', '--dry-run', '--no-index', '--disable-pip-version-check', $name],
                'pip check of the dependencies the candidate declares', $this->base());
        }
        $proof = PythonCandidateGit::verify($plan, $python, $root.'/venv', $repo, $name, $commit, $run, $this->origin);

        return ['kind' => 'isolated-python', 'path' => $root, 'version' => is_string($probe['version'] ?? null) ? $probe['version'] : null, 'source_proof' => $proof];
    }

    private function copySite(string $source, string $destination): void
    {
        File::ensureDirectoryExists($destination);
        $names = scandir($source);
        if ($names === false) {
            throw new RuntimeException('Cannot read the Python fixture dependencies.');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $from = $source.'/'.$name;
            $to = $destination.'/'.$name;
            if (SafePaths::isLink($from, $source)) {
                throw new RuntimeException('A link in shared Python dependencies prevents a verified isolated copy.');
            }
            if (is_dir($from)) {
                $this->copySite($from, $to);
            } else {
                clearstatcache(true, $from);
                $modified = filemtime($from);
                $mode = fileperms($from) & 0777;
                if (! is_file($from) || $modified === false || ! copy($from, $to)
                    || hash_file('sha256', $from) !== hash_file('sha256', $to) || ! chmod($to, $mode | 0200) || ! touch($to, $modified) || ! chmod($to, $mode)) {
                    throw new RuntimeException('Could not copy the exact Python dependency bytes and timestamp. Shared dependencies were not changed.');
                }
            }
        }
    }

    private function clone(string $repo, string $commit, string $dir, bool $linksAsFiles = false): void
    {
        self::wipe($dir);
        File::ensureDirectoryExists(dirname($dir));
        $git = new CertificateGit($dir);
        $git->cloneFrom($this->origin->gitUrl(), fn (array $command, string $cwd, array $env): string => $this->run($command, 'git clone', $cwd, $env));
        // Check out the commit's own bytes: core.autocrlf on this machine would rewrite its line endings.
        File::ensureDirectoryExists($dir.'/.git/info');
        File::put($dir.'/.git/info/attributes', "* -text\n");
        $this->run($linksAsFiles ? $git->checkoutWithLinksAsFiles($commit) : $git->command(['checkout', '--quiet', '--detach', $commit]), 'git checkout', $git->root(), $git->environment());
        $head = strtolower(trim($this->run($git->command(['rev-parse', 'HEAD']), 'git rev-parse', $git->root(), $git->environment())));
        if ($head !== $commit) {
            self::wipe($dir);
            throw new RuntimeException("Asked for {$repo} at {$commit}, but the clone holds {$head}. Check the commit is pushed.");
        }
    }

    private function python(): string
    {
        return ProcessDocRuntime::venvPython((string) config('lab.lanes.python_venv'));
    }

    private function base(): string
    {
        return $this->base ?? base_path();
    }

    /** @param list<string> $command */
    private function run(array $command, string $what, string $path, array $env = []): string
    {
        $pending = Process::path($path)->timeout(1800);
        $buildEnvironment = [];
        if ($this->privateBuild) {
            $buildEnvironment = KitProcessEnv::make($path.'/candidate-build.sqlite', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true']);
        }
        $result = $pending->env(array_replace($buildEnvironment, $env))->run($command);
        if (! $result->successful()) {
            throw new RuntimeException("{$what} failed: ".trim(substr($result->errorOutput() ?: $result->output(), -1500)));
        }

        return $result->output();
    }

    /** git writes read-only object files, which File::deleteDirectory() cannot remove on Windows. */
    private static function wipe(string $dir): void
    {
        if ($dir === '' || ! is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            @chmod($item->getPathname(), 0777);
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
        if (is_dir($dir)) {
            throw new RuntimeException("Could not remove {$dir}.");
        }
    }
}
