<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\AgentChat\AgentChatFixture;
use App\Lab\AgentChat\AgentChatHost;
use App\Lab\AgentChat\AgentChatPackages;
use App\Lab\AgentFlo\AgentFloPackages;
use App\Lab\Audio\AudioPackages;
use App\Lab\CatalogHttp\CatalogPackages as CatalogHttpPackages;
use App\Lab\CatalogHttp\CatalogPhpHost;
use App\Lab\CatalogPython\CatalogPackages;
use App\Lab\ChatPython\ChatPackages;
use App\Lab\Cli\CliFixture;
use App\Lab\CodeEditor\CodeEditorFixture;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\Cowork\CoworkBriefs;
use App\Lab\Cowork\CoworkFixture;
use App\Lab\Cowork\CoworkNodeHost;
use App\Lab\Cowork\CoworkPackages;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\Devtools\DevtoolsPackages;
use App\Lab\FeaturesPython\FeaturesPackages;
use App\Lab\FlowMcp\FlowMcpPackages;
use App\Lab\FunLab\FunLabFixture;
use App\Lab\FunLab\FunLabHost;
use App\Lab\FunLab\FunLabPackages;
use App\Lab\FunLab\FunLabRunner;
use App\Lab\GitAdapter\GitAdapterBriefs;
use App\Lab\GitAdapter\GitAdapterFixture;
use App\Lab\GitAdapter\GitAdapterHost;
use App\Lab\GitAdapter\GitAdapterPackages;
use App\Lab\Graph\GraphAdapterCandidate;
use App\Lab\Graph\GraphCoreCandidate;
use App\Lab\Graph\GraphFixture;
use App\Lab\Graph\GraphPackages;
use App\Lab\HashChain\HashChainPackages;
use App\Lab\Heuristics\CollectorPackages;
use App\Lab\Heuristics\HeuristicsPackages;
use App\Lab\HttpGuard\HttpGuardPackages;
use App\Lab\HttpGuard\HttpGuardRunner;
use App\Lab\InertiaServer\InertiaServerPackages;
use App\Lab\Lanes\TestLanes;
use App\Lab\LanguageTwins\TwinBriefs;
use App\Lab\LanguageTwins\TwinPackages;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelJobs\LaravelJobsPackages;
use App\Lab\LaravelJobs\LaravelJobsRunner;
use App\Lab\Map\MapCandidate;
use App\Lab\Map\MapPackages;
use App\Lab\NativeUi\NativePackages;
use App\Lab\Passkeys\PasskeysBriefs;
use App\Lab\Passkeys\PasskeysFixture;
use App\Lab\Passkeys\PasskeysPackages;
use App\Lab\Passkeys\PasskeysRunner;
use App\Lab\PdfReaderPython\PdfPackages;
use App\Lab\Pixel\PixelFixture;
use App\Lab\Pixel\PixelHost;
use App\Lab\Pixel\PixelPackages;
use App\Lab\Pwa\PwaPackages;
use App\Lab\Screens\ScreensCandidate;
use App\Lab\Screens\ScreensPackages;
use App\Lab\ScreensTemplate\ScreensTemplateFixture;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use App\Lab\Sidecar\SidecarBriefs;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Sidecar\SidecarPackages;
use App\Lab\Sidecar\SidecarRunner;
use App\Lab\Sign\SignFixture;
use App\Lab\Sign\SignHost;
use App\Lab\Sign\SignPackages;
use App\Lab\Template\BuilderFixture;
use App\Lab\Template\TemplateBuilderRunner;
use App\Lab\Template\TemplateHost;
use App\Lab\Template\TemplatePackages;
use App\Lab\Terminal\TerminalCandidates;
use App\Lab\Tests\TestSpec;
use App\Lab\TradingCore\TradingCorePackages;
use App\Lab\Tui\TuiPackages;
use Closure;
use RuntimeException;
use Throwable;

/**
 * The candidates each benchmark REFUSES to run without, known before it runs.
 *
 * Each list is derived from the benchmark's own package map and host factories,
 * and "installed" is asked of the same fixture or host object the runner uses,
 * so a record of the wrong shape counts as absent here exactly as it does there.
 * CandidatePreflightTest fails if a run-time check names a repo declared nowhere,
 * whether it refuses up front ("no X candidate is installed") or fails the run
 * afterwards ("the run did not load X"): a runner's must-load list is a
 * requirement too, so where a runner has one it is read here, not restated.
 *
 * A package a benchmark can load from the lab's shared install when no candidate
 * is present (fine-print for `template`, the fancy-git cores) is not a
 * requirement: its absence refuses nothing. The sidecar and http-guard language
 * legs are NOT such packages: the lanes venv and the lab's node_modules hold
 * neither, so a run without their candidates fails at import (run 1307).
 *
 * This reports and refuses. It decides nothing about coverage or certification.
 */
final class BenchmarkCandidates
{
    /**
     * Every repo a kind can require, over all its briefs and lanes.
     *
     * @return list<string>
     *
     * @throws RuntimeException for a kind nothing declares
     */
    public static function declared(string $kind): array
    {
        $repos = [];
        foreach (self::contexts($kind) as $context) {
            $repos = [...$repos, ...array_keys(self::needs($kind, $context))];
        }
        $repos = array_values(array_unique($repos));
        sort($repos);

        return $repos;
    }

    /** Metadata only: do not call installed checks or inspect unrelated candidates. */
    public static function declaredFor(array $test, array $lanes): array
    {
        $kind = (string) ($test['kind'] ?? '');
        $contexts = in_array($kind, ['graph', 'laravel-jobs'], true) ? [[]] : self::contextsFor($kind, $test, $lanes);
        $repos = [];
        foreach ($contexts as $context) {
            $repos = [...$repos, ...array_keys(self::needs($kind, $context))];
        }
        $repos = array_values(array_unique($repos));
        sort($repos);

        return $repos;
    }

    /**
     * What one test needs on these lanes (its configured lanes by default).
     *
     * @param  array<string,mixed>  $test
     * @param  list<array<string,mixed>>|null  $lanes
     * @return array{determined:bool, problem:?string, required:list<array{repo:string, installed:bool, install:string}>, missing:list<string>}
     */
    public function assess(array $test, ?array $lanes = null): array
    {
        $lab = (string) ($test['lab'] ?? '');
        if (in_array($lab, [TestSpec::LAB_FLOW, TestSpec::LAB_DOCUMENTS], true)) {
            return ['determined' => true, 'problem' => null, 'required' => [], 'missing' => []];
        }

        try {
            if ($lab !== TestSpec::LAB_SITES) {
                throw new RuntimeException("no benchmark requirements are declared for lab '{$lab}'.");
            }
            // The lenient readers in the hosts treat an unreadable file as empty.
            (new CandidateInstaller)->state();

            $kind = (string) ($test['kind'] ?? '');
            $checks = [];
            foreach (self::contextsFor($kind, $test, $lanes ?? (new TestLanes)->forTest((int) $test['id'])) as $context) {
                $checks += self::needs($kind, $context);
            }
            ksort($checks);

            $required = [];
            foreach ($checks as $repo => $installed) {
                $required[] = ['repo' => $repo, 'installed' => $installed(), 'install' => self::installCommand($repo)];
            }
        } catch (Throwable $e) {
            return ['determined' => false, 'problem' => $e->getMessage(), 'required' => [], 'missing' => []];
        }

        return ['determined' => true, 'problem' => null, 'required' => $required,
            'missing' => array_column(array_values(array_filter($required, static fn (array $r): bool => ! $r['installed'])), 'repo')];
    }

    /**
     * The whole verdict for a set of tests, so every gap is named at once.
     *
     * @param  list<array{test:array<string,mixed>, lanes:?array}>  $items
     * @return array{ready:bool, missing:list<string>, install:list<string>, undetermined:list<string>}
     */
    public function preflight(array $items): array
    {
        $missing = [];
        $undetermined = [];
        foreach ($items as $item) {
            $assessment = $this->assess($item['test'], $item['lanes']);
            $missing = [...$missing, ...$assessment['missing']];
            if (! $assessment['determined']) {
                $undetermined[] = ($item['test']['slug'] ?? $item['test']['key']).': '.$assessment['problem'];
            }
        }
        $missing = array_values(array_unique($missing));
        sort($missing);

        return ['ready' => $missing === [] && $undetermined === [], 'missing' => $missing,
            'install' => array_map(self::installCommand(...), $missing), 'undetermined' => $undetermined];
    }

    /** The exact command, including the site-project route cowork's browser packages take. */
    public static function installCommand(string $repo): string
    {
        return "php artisan lab:install-candidate {$repo} <sha>"
            .(isset(CoworkPackages::SITE_PROJECT[$repo]) ? ' --into=site-project' : '');
    }

    /**
     * Every variation of a kind, for `declared()`.
     *
     * @return list<array<string,mixed>>
     */
    private static function contexts(string $kind): array
    {
        return match ($kind) {
            'passkeys' => self::backends([...PasskeysBriefs::all(), ...PasskeysBriefs::python()]),
            'sidecar' => array_map(static fn (string $s): array => ['sidecar' => $s], array_values(array_unique(array_column(SidecarBriefs::all(), 'sidecar')))),
            'cowork' => self::backends([...CoworkBriefs::all(), ...CoworkBriefs::node(), ...CoworkBriefs::python()]),
            'git-adapter' => array_map(static fn (string $p): array => ['provider' => $p], GitAdapterPackages::PROVIDERS),
            'language-twins' => array_map(static fn (string $f): array => ['family' => $f], TwinPackages::families()),
            'laravel-host' => array_map(static fn (string $r): array => ['repo' => $r], array_keys(LaravelHostPackages::all())),
            'inertia-server' => array_map(static fn (string $r): array => ['repo' => $r], InertiaServerPackages::repos()),
            'template' => [['builder' => false], ['builder' => true]],
            'graph' => [['adapter' => false, 'core' => false], ['adapter' => true, 'core' => false],
                ['adapter' => false, 'core' => true], ['adapter' => true, 'core' => true]],
            default => [[]],
        };
    }

    /**
     * The variation this test runs, from its brief and lanes as the runner reads them.
     *
     * @param  array<string,mixed>  $test
     * @param  list<array<string,mixed>>  $lanes
     * @return list<array<string,mixed>>
     */
    private static function contextsFor(string $kind, array $test, array $lanes): array
    {
        $slug = (string) ($test['slug'] ?? '');

        return match ($kind) {
            'passkeys' => [['backend' => PasskeysBriefs::find($slug)['backend']]],
            'sidecar' => [['sidecar' => SidecarBriefs::find($slug)['sidecar']]],
            'cowork' => [['backend' => CoworkBriefs::find($slug)['backend']]],
            'git-adapter' => [['provider' => GitAdapterBriefs::find($slug)['provider']]],
            'language-twins' => [['family' => TwinBriefs::find($slug)['family']]],
            'laravel-host' => [['repo' => LaravelHostPackages::forSlug($slug)
                ?? throw new RuntimeException("no laravel-host package is mapped to test '{$slug}'.")]],
            'inertia-server' => [['repo' => InertiaServerPackages::forSlug($slug)
                ?? throw new RuntimeException("no Inertia server package is mapped to test '{$slug}'.")]],
            // TemplateRunner routes on the lane's reference; the slug speaks only for a test with no lanes yet.
            'template' => [['builder' => $lanes === [] ? $slug === TemplateBuilderRunner::REFERENCE : array_filter($lanes,
                static fn (array $l): bool => ($l['builder'] ?? null) === 'reference' && ($l['reference'] ?? null) === TemplateBuilderRunner::REFERENCE) !== []]],
            // job-board is required either way; selected() is still asked because
            // it throws on a conflicting selection, which the run refuses too.
            'laravel-jobs' => [['peer' => ReactFancyCandidate::selected() !== null]],
            'graph' => [['adapter' => GraphAdapterCandidate::selected() !== null, 'core' => GraphCoreCandidate::selected() !== null]],
            default => [[]],
        };
    }

    /**
     * Repo => "is it installed", asked of what the runner itself reads.
     *
     * @param  array<string,mixed>  $c
     * @return array<string, Closure():bool>
     */
    private static function needs(string $kind, array $c): array
    {
        return match ($kind) {
            'terminal-host' => ['fancy-term-host' => static fn (): bool => (new TerminalCandidates)->selected('host') !== []],
            'terminal-pty' => ['fancy-pty' => static fn (): bool => (new TerminalCandidates)->selected('pty') !== []],
            // A page or kit site builds from the configured starter when no candidate is set.
            'page', 'site', 'copilot', 'chart-mail' => [],
            // The advisor snapshots committed showcase source and its own lock;
            // installed lab release candidates are deliberately untouched.
            'advisor' => [],
            'trading-core' => [TradingCorePackages::REPO => static fn (): bool => self::retained(TradingCorePackages::REPO, TradingCorePackages::find(TradingCorePackages::REPO), 'fixture-tarball')],
            'flow-mcp-node' => [FlowMcpPackages::REPO => static fn (): bool => self::retained(FlowMcpPackages::REPO, FlowMcpPackages::find(FlowMcpPackages::REPO), 'fixture-tarball')],
            'catalog-python' => [CatalogPackages::REPO => static fn (): bool => self::retained(CatalogPackages::REPO, CatalogPackages::find(CatalogPackages::REPO), 'isolated-python')],
            'features-python' => [FeaturesPackages::REPO => static fn (): bool => self::retained(FeaturesPackages::REPO, FeaturesPackages::find(FeaturesPackages::REPO), 'isolated-python')],
            'pdf-reader-python' => [PdfPackages::REPO => static fn (): bool => self::retained(PdfPackages::REPO, PdfPackages::find(PdfPackages::REPO), 'isolated-python')],
            'chat-python' => [ChatPackages::REPO => static fn (): bool => self::retained(ChatPackages::REPO, ChatPackages::find(ChatPackages::REPO), 'isolated-python')],
            'catalog-laravel' => [CatalogHttpPackages::PHP_REPO => static fn (): bool => CatalogPhpHost::selected() !== []],
            'catalog-node' => [CatalogHttpPackages::REPO => static fn (): bool => self::retained(CatalogHttpPackages::REPO, CatalogHttpPackages::find(CatalogHttpPackages::REPO), 'fixture-tarball')],
            'tui-consumer' => [TuiPackages::REPO => static fn (): bool => self::retained(TuiPackages::REPO, TuiPackages::find(TuiPackages::REPO), 'fixture-tarball')],
            'audio-consumer' => [AudioPackages::REPO => static fn (): bool => self::retained(AudioPackages::REPO, AudioPackages::find(AudioPackages::REPO), 'fixture-tarball')],
            'pwa-lifecycle' => [PwaPackages::REPO => static fn (): bool => self::retained(PwaPackages::REPO, PwaPackages::find(PwaPackages::REPO), 'fixture-tarball')],
            ScreensTemplateRunner::KIND => ['fancy-template' => static function (): bool {
                try {
                    ScreensTemplateFixture::selected();

                    return true;
                } catch (RuntimeException) {
                    return false;
                }
            }],
            'code-editor' => ['fancy-code' => static function (): bool {
                try {
                    return CodeEditorFixture::selected() !== [];
                } catch (RuntimeException) {
                    return false;
                }
            }],
            'react-native' => [NativePackages::REPO => static fn (): bool => self::retained(NativePackages::REPO, NativePackages::find(NativePackages::REPO), 'fixture-tarball')],
            'devtools-panel' => [DevtoolsPackages::REPO => static fn (): bool => self::retained(DevtoolsPackages::REPO, DevtoolsPackages::find(DevtoolsPackages::REPO), 'fixture-tarball')],
            'heuristics-collector' => [CollectorPackages::REPO => static fn (): bool => self::retained(CollectorPackages::REPO, CollectorPackages::find(CollectorPackages::REPO), 'fixture-tarball')],
            'heuristics-python' => [HeuristicsPackages::REPO => static fn (): bool => self::retained(HeuristicsPackages::REPO, HeuristicsPackages::find(HeuristicsPackages::REPO), 'isolated-python')],
            'hash-chain' => [HashChainPackages::REPO => static fn (): bool => self::retained(HashChainPackages::REPO, HashChainPackages::find(HashChainPackages::REPO), 'host-path')],
            'agent-flo' => [AgentFloPackages::REPO => static fn (): bool => self::retained(AgentFloPackages::REPO, AgentFloPackages::find(AgentFloPackages::REPO), 'host-path')],
            'inertia-server' => [$c['repo'] => static fn (): bool => self::retained($c['repo'], InertiaServerPackages::find($c['repo']), InertiaServerPackages::candidateKind($c['repo']))],
            'sidecar' => self::mustLoad(SidecarRunner::mustLoad((string) ($c['sidecar'] ?? '')), SidecarPackages::find(...), new SidecarHost),
            'http-guard' => self::mustLoad(HttpGuardRunner::MUST_LOAD, HttpGuardPackages::find(...), SidecarHost::forHttpGuard()),
            'connector-forward' => [ConnectorForwardPackages::REPO => static fn (): bool => ConnectorForwardPackages::candidate() !== null],
            'map' => [MapPackages::REPO => static fn (): bool => MapCandidate::selected() !== null],
            'screens' => [ScreensPackages::REPO => static fn (): bool => ScreensCandidate::selected() !== null],
            'cli' => [CliFixture::REPO => static fn (): bool => (new CliFixture)->candidate() !== null],
            'agent-chat' => self::keyed(AgentChatPackages::hostRepos(), static fn (): array => (new AgentChatHost)->candidates())
                + self::keyed(AgentChatPackages::fixtureRepos(), static fn (): array => (new AgentChatFixture)->candidates()),
            'fun-lab' => self::keyed(FunLabPackages::hostRepos(), static fn (): array => (new FunLabHost)->candidates())
                + [FunLabFixture::REPO => static fn (): bool => (new FunLabFixture)->candidate() !== null]
                + array_fill_keys(FunLabPackages::venvRepos(), self::pythonInstalled(...)),
            'sign' => self::keyed(SignPackages::hostRepos(), static fn (): array => (new SignHost)->candidates())
                + [SignFixture::UI => static fn (): bool => (new SignFixture)->candidate() !== null],
            'pixel' => self::keyed(PixelPackages::hostRepos(), static fn (): array => (new PixelHost)->candidates())
                + [PixelFixture::PIXEL => static fn (): bool => (new PixelFixture)->candidate() !== null],
            'graph' => [GraphPackages::REPO => static fn (): bool => (new GraphFixture)->candidate() !== null]
                + (($c['adapter'] ?? false) ? [GraphAdapterCandidate::REPO => static fn (): bool => GraphAdapterCandidate::selected() !== null] : [])
                + (($c['core'] ?? false) ? [GraphCoreCandidate::REPO => static fn (): bool => GraphCoreCandidate::selected() !== null] : []),
            'template' => self::keyed(TemplatePackages::hostRepos(), static fn (): array => (new TemplateHost)->candidates())
                + (($c['builder'] ?? false) ? [BuilderFixture::UI => static fn (): bool => (new BuilderFixture)->candidate() !== null] : []),
            'passkeys' => [PasskeysFixture::UI => static fn (): bool => isset((new PasskeysFixture)->candidates()[PasskeysFixture::UI])]
                + match ($c['backend'] ?? null) {
                    'laravel' => self::host(SidecarHost::forPasskeys()),
                    'node' => [PasskeysFixture::JS => static fn (): bool => isset((new PasskeysFixture)->candidates()[PasskeysFixture::JS])],
                    'python' => [PasskeysRunner::PYTHON => static fn (): bool => self::retained(PasskeysRunner::PYTHON, PasskeysPackages::find(PasskeysRunner::PYTHON), 'isolated-python')],
                    default => throw new RuntimeException('unknown passkeys backend.'),
                },
            'cowork' => self::keyed(array_keys(CoworkPackages::SITE_PROJECT), static fn (): array => (new CoworkFixture)->candidates())
                + match ($c['backend'] ?? null) {
                    'laravel' => self::host(SidecarHost::forCowork()),
                    'node' => [CoworkNodeHost::REPO => static fn (): bool => (new CoworkNodeHost)->candidate() !== null],
                    'python' => [CoworkRunner::PYTHON => static fn (): bool => self::retained(CoworkRunner::PYTHON, CoworkPackages::find(CoworkRunner::PYTHON), 'isolated-python')],
                    default => throw new RuntimeException('unknown cowork backend.'),
                },
            'language-twins' => self::languageTwins((string) ($c['family'] ?? '')),
            'git-adapter' => self::gitAdapter((string) ($c['provider'] ?? '')),
            'laravel-host' => self::host(SidecarHost::forLaravelHost((string) ($c['repo'] ?? ''))),
            'laravel-jobs' => self::mustLoad(LaravelJobsRunner::MUST_LOAD, LaravelJobsPackages::find(...), SidecarHost::forLaravelJobs()),
            default => throw new RuntimeException("no candidate requirements are declared for benchmark kind '{$kind}'."),
        };
    }

    /** @return array<string, Closure():bool> */
    private static function host(SidecarHost $host): array
    {
        return [$host->repo() => static fn (): bool => $host->candidate() !== null];
    }

    /**
     * @param  list<string>  $repos
     * @param  Closure():array<string,mixed>  $candidates
     * @return array<string, Closure():bool>
     */
    private static function keyed(array $repos, Closure $candidates): array
    {
        $out = [];
        foreach ($repos as $repo) {
            $out[$repo] = static fn (): bool => isset($candidates()[$repo]);
        }

        return $out;
    }

    /** @return array<string, Closure():bool> */
    private static function languageTwins(string $family): array
    {
        $out = [];
        foreach (TwinPackages::targets($family) as $repo) {
            $out[$repo] = static fn (): bool => TwinPackages::installed($family, $repo, (new CandidateInstaller)->state());
        }

        return $out;
    }

    /** @return array<string, Closure():bool> */
    private static function gitAdapter(string $provider): array
    {
        $host = GitAdapterPackages::adapter($provider, 'host');
        $fixture = GitAdapterPackages::adapter($provider, 'fixture');

        return [
            $host => static fn (): bool => isset((new GitAdapterHost($provider))->candidates()[$host]),
            $fixture => static fn (): bool => isset((new GitAdapterFixture($provider))->candidates()[$fixture]),
        ];
    }

    /**
     * @param  list<array{backend:string}>  $briefs
     * @return list<array{backend:string}>
     */
    private static function backends(array $briefs): array
    {
        return array_map(static fn (string $b): array => ['backend' => $b], array_values(array_unique(array_column($briefs, 'backend'))));
    }

    private static function pythonInstalled(): bool
    {
        try {
            FunLabRunner::pythonCandidate();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * A runner's must-load list, each repo checked where that runner loads it
     * from: the host's Composer candidate, or the retained Python or npm
     * environment FixtureRuntime selects. Without a retained environment the
     * runtime falls back to the lanes venv or the lab's node_modules, which hold
     * none of these, so only a retained candidate counts. FixtureRuntime is not
     * called itself: for job-board it builds a peer runtime, and the plan is
     * read-only.
     *
     * @param  list<string>  $repos
     * @param  Closure(string):(array{ecosystem:string, name:string}|null)  $find
     * @return array<string, Closure():bool>
     */
    private static function mustLoad(array $repos, Closure $find, SidecarHost $host): array
    {
        $out = [];
        foreach ($repos as $repo) {
            $package = $find($repo) ?? throw new RuntimeException("{$repo} must load, but its benchmark's package map does not place it.");
            $out += match ($package['ecosystem']) {
                'packagist' => $repo === $host->repo() ? self::host($host)
                    : throw new RuntimeException("{$repo} must load, but the benchmark's host requires ".$host->repo().'.'),
                'pypi' => [$repo => static fn (): bool => self::retained($repo, $package, 'isolated-python')],
                'npm' => [$repo => static fn (): bool => self::retained($repo, $package, 'isolated-npm')],
                default => throw new RuntimeException("{$repo} must load from {$package['ecosystem']}, which no candidate check covers."),
            };
        }

        return $out;
    }

    /** @param array{ecosystem:string, name:string} $package */
    private static function retained(string $repo, array $package, string $kind): bool
    {
        $entry = (new CandidateInstaller)->state()[$repo] ?? null;

        return is_array($entry) && ($entry['kind'] ?? null) === $kind
            && ($entry['ecosystem'] ?? null) === $package['ecosystem'] && ($entry['name'] ?? null) === $package['name'];
    }
}
