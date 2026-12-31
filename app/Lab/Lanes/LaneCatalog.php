<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\AgentFlo\AgentFloBriefs;
use App\Lab\Audio\AudioRunner;
use App\Lab\CatalogHttp\CatalogRunner as CatalogHttpRunner;
use App\Lab\CatalogPython\CatalogRunner;
use App\Lab\ChartMail\ChartMailRunner;
use App\Lab\ChatPython\ChatRunner;
use App\Lab\CodeEditor\CodeEditorRunner;
use App\Lab\Devtools\DevtoolsRunner;
use App\Lab\FeaturesPython\FeaturesRunner;
use App\Lab\FlowMcp\FlowMcpRunner;
use App\Lab\FlowUx\FlowUxReference;
use App\Lab\HashChain\HashChainBrief;
use App\Lab\HashChain\HashChainRunner;
use App\Lab\Heuristics\CollectorRunner;
use App\Lab\Heuristics\HeuristicsRunner;
use App\Lab\LaravelHost\FmsHttpRunner;
use App\Lab\LaravelHost\TeachersAidChecks;
use App\Lab\NativeUi\NativeRunner;
use App\Lab\PdfReaderPython\PdfRunner;
use App\Lab\Pwa\PwaRunner;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use App\Lab\Tests\TestSpec;
use App\Lab\TradingCore\TradingCoreRunner;
use App\Lab\Tui\TuiRunner;

/**
 * What a lane may be in each lab, and whether this machine can run it.
 *
 * ## A lane is a runtime and a builder
 *
 * | Lab | Runtime means |
 * |---|---|
 * | documents | the writer + reader implementation the build's writes go through |
 * | flow | the engine that executes the graph that was built |
 *
 * The BUILDER is either a model (`builder = model`) or a control
 * (`builder = reference`): the flow test's own reference graph, or the
 * documents kind's premium or plain reference document. A control is how a red
 * lane is told apart from a broken lab -- the reference must pass on the same
 * runtime, through the same checker -- so it is a lane like any other rather
 * than a separate button with a separate history.
 *
 * Harness and provider are not part of a lane. They were stored, hashed and
 * displayed on every lane and never selected anything; flabs has one of each.
 *
 * ## Preflight refuses what cannot run
 *
 * Prism's warning, from their own lab: do not describe lanes you cannot execute.
 * A lane whose runtime has no executor on this machine -- or, for a flow test,
 * whose engine cannot execute a kind the test requires -- is refused when it is
 * started, with the reason, instead of failing late and reading as a verdict.
 */
final class LaneCatalog
{
    public const BUILDER_MODEL = 'model';

    public const BUILDER_REFERENCE = 'reference';

    /** The models a lane may run, as provider model ids. */
    public const MODELS = [
        // The current generation (document-builder plan, 2026-10-18): Haiku 5.5 is
        // a tenth of Haiku 4.5's price, which the owner's per-document ceiling
        // makes decisive. The earlier ids stay so past lanes still resolve.
        // Owner, 2026-11-13 (q_b389c15e-8276-42bb-af37-e5a0575da661): its tool-use
        // token count is provisional; see lab.prices.models.claude-fable-5-2.
        'claude-fable-5-2' => 'Fable 5.2',
        'claude-opus-5-5' => 'Opus 5.5',
        'claude-sonnet-5-5' => 'Sonnet 5.5',
        'claude-haiku-5-5' => 'Haiku 5.5',
        'claude-opus-5' => 'Opus 5',
        'claude-sonnet-5' => 'Sonnet 5',
        'claude-haiku-4-5-20251001' => 'Haiku 4.5',
    ];

    /** @var array<string, list<string>> */
    public const RUNTIMES = [
        TestSpec::LAB_DOCUMENTS => ['php', 'node', 'python'],
        TestSpec::LAB_FLOW => ['php', 'node', 'python', 'rust'],
        // The page is held server-side and every op goes through fancy-cms's PHP
        // reducer, so there is one runtime. (The browser applies the same ops
        // with fancy-cms-ui, and parity between the two is fancy-cms's suite.)
        TestSpec::LAB_SITES => ['php'],
    ];

    /**
     * The controls a lane may run, per lab.
     *
     * @var array<string, array<string,string>>
     */
    public const REFERENCES = [
        TestSpec::LAB_FLOW => ['graph' => 'Reference graph', FlowUxReference::NAME => 'Batch graph and FlowRunnerUx effect/activity (Node, zero paid)'],
        TestSpec::LAB_DOCUMENTS => [
            'premium' => 'Premium reference (must pass)',
            'plain' => 'Plain reference (must read as plain)',
        ],
        TestSpec::LAB_SITES => [
            HeuristicsRunner::REFERENCE => 'Python heuristics: cross-origin browser collection through the ASGI test bridge (zero paid)',
            'terminal-host-v1' => 'Terminal host: real Node consumer, private host, shell cwd and retained replay (zero paid)',
            'terminal-pty-v1' => 'PTY: real Node consumer, command, resize, exit and ordinary argument control (zero paid)',
            'inertia-server-v1' => 'Inertia server: real ASGI host and browser client (zero paid, certifies packages)',
            'inertia-server-js-v1' => 'Inertia server: real Node host and browser client (zero paid, certifies packages)',
            // A language-twins test (kind `language-twins`): one family of packages
            // in every language it ships in (App\Lab\LanguageTwins).
            'language-twins-v1' => 'language-twins: one family of packages doing the same job in PHP, Node and Python, each held to the same hand-written answers (zero paid, certifies packages)',
            TradingCoreRunner::REFERENCE => 'Trading core: exact money, approvals, order lifecycle and position arithmetic (zero paid)',
            FlowMcpRunner::REFERENCE => 'Node MCP: external stdio authoring, execution and exact candidate bytes (zero paid)',
            CatalogRunner::REFERENCE => 'Python catalog: money, immutable prices and checkout over HTTP (zero paid)',
            FeaturesRunner::REFERENCE => 'Python features: metered-resource gating over HTTP (zero paid)',
            PdfRunner::REFERENCE => 'Python PDF uploads: guarded reading, geometry and explicit sources (zero paid)',
            ChatRunner::REFERENCE => 'Python chat: a streamed turn, approvals, a stop and reload from storage over HTTP (zero paid)',
            CatalogHttpRunner::REFERENCES[CatalogHttpRunner::PHP_KIND] => 'Laravel catalog: exact money, unchanged resync and checkout over HTTP (zero paid)',
            CatalogHttpRunner::REFERENCES[CatalogHttpRunner::NODE_KIND] => 'Node catalog: exact money, unchanged resync and checkout over HTTP (zero paid)',
            TuiRunner::REFERENCE => 'Fancy TUI: real keyboard, scrollback, themes and external MCP (zero paid)',
            AudioRunner::REFERENCE => 'Fancy Audio: generated tones, real worklet and analysis (zero paid)',
            PwaRunner::REFERENCE => 'PWA: production worker first control, accepted updates, multiple tabs and offline app shell (zero paid)',
            ScreensTemplateRunner::REFERENCE => 'Saved screen: selected PHP and Node template runtimes in the real kit (zero paid)',
            CodeEditorRunner::REFERENCE => 'Editor: real Chromium/WebKit keyboard undo, visible caret and megabyte correctness (zero paid)',
            NativeRunner::REFERENCE => 'Native UI: packed Expo consumer and exact Android/iOS device workflow (zero paid)',
            DevtoolsRunner::REFERENCE => 'Devtools panel: packed consumer diagnostics, Human+ bridge and token colours in light and dark hosts (zero paid)',
            CollectorRunner::REFERENCE => 'Heuristics collector: browser consent, navigation, address policy and stored analytics (zero paid)',
            ChartMailRunner::REFERENCE => 'Chart images: real queued Laravel mail, inline PNGs and numeric fallbacks (zero paid)',
            HashChainRunner::REFERENCE => 'Hash chains: isolated database persistence, streaming integrity and retained anchors (zero paid)',
            AgentFloBriefs::REFERENCE => 'agent-flo: scoped proposals, persistence and native tool replay in a scripted PHP consumer (zero paid)',
            'showcase-advisor-v1' => 'Package advisor: real showcase chat and model (PAID; separate owner run approval required)',
            'premium' => 'Premium reference page (must pass)',
            'plain' => 'Plain reference page (must read as plain)',
            'mobile-overflow' => 'Specimen: mobile overflow',
            'low-contrast' => 'Specimen: low contrast',
            'invented-fact' => 'Specimen: invented fact',
            'missing-fact' => 'Specimen: missing required fact',
            'broken-hierarchy' => 'Specimen: broken heading hierarchy',
            'missing-alt' => 'Specimen: missing image alternative',
            'premium-v2' => 'Premium reference page v2 (must pass)',
            'plain-v2' => 'Plain reference page v2 (must read as plain)',
            'mobile-overflow-v2' => 'Specimen v2: mobile overflow',
            'low-contrast-v2' => 'Specimen v2: low contrast',
            'invented-fact-v2' => 'Specimen v2: invented fact',
            'missing-fact-v2' => 'Specimen v2: missing required fact',
            'broken-hierarchy-v2' => 'Specimen v2: broken heading hierarchy',
            'missing-alt-v2' => 'Specimen v2: missing image alternative',
            'premium-v4' => 'Premium reference page v4 (optional; does not replace the v3 target)',
            'premium-v3' => 'Premium reference page v3 (must pass)',
            'plain-v3' => 'Plain reference page v3 (must read as plain)',
            'mobile-overflow-v3' => 'Specimen v3: mobile overflow',
            'low-contrast-v3' => 'Specimen v3: low contrast',
            'invented-fact-v3' => 'Specimen v3: invented fact',
            'missing-fact-v3' => 'Specimen v3: missing required fact',
            'broken-hierarchy-v3' => 'Specimen v3: broken heading hierarchy',
            'missing-alt-v3' => 'Specimen v3: missing image alternative',
            // A whole kit site (kind `site`): the brief's committed reference,
            // served with the whole kit and checked in a browser. Zero paid;
            // the lane that certifies packages.
            'kit-v1' => 'Kit reference site (zero paid, certifies packages)',
            // A copilot test (kind `copilot`): the lab's scripted MCP client
            // drives a kit reference site through agent-integrations bridges.
            'copilot-v1' => 'Human+ copilot: scripted MCP client over bridges (zero paid, certifies packages)',
            // A sidecar test (kind `sidecar`): the starter kit calls a real
            // Python or Node sidecar with service tokens (App\Lab\Sidecar).
            'sidecar-v1' => 'Sidecar auth: scripted Laravel caller against a real sidecar (zero paid, certifies packages)',
            // A passkeys test (kind `passkeys`): a headless browser with a virtual
            // WebAuthn authenticator against a Laravel or Node passkey backend.
            'passkeys-v1' => 'Passkeys: scripted browser with a virtual authenticator against a real backend (zero paid, certifies packages)',
            // A cowork test (kind `cowork`): two headless browser peers over a
            // Laravel host with fancy-cowork and Reverb (App\Lab\Cowork).
            'cowork-v1' => 'Co-work: two scripted browser peers over Laravel and Reverb (zero paid, certifies packages)',
            // A cli test (kind `cli`): the candidate fancy-cli in a scratch Vite +
            // React project against a loopback registry (App\Lab\Cli).
            'cli-v1' => 'fancy-cli: the candidate CLI vendors into a scratch Vite + React app, which then builds (zero paid, certifies packages)',
            // An agent-chat test (kind `agent-chat`): a headless browser and a
            // scripted Harness agent over Laravel (App\Lab\AgentChat).
            'agent-chat-v1' => 'Agent chat: scripted browser and scripted Harness agent over Laravel (zero paid, certifies packages)',
            // A fun-lab test (kind `fun-lab`): a scripted gamification season
            // through laravel-fun-lab in the starter kit (App\Lab\FunLab).
            'fun-lab-v1' => 'fun-lab: one scripted gamification season through laravel-fun-lab in the starter kit and its Node and Python twins (zero paid, certifies packages)',
            // A sign test (kind `sign`): a real e-signature envelope through
            // fancy-sign in the starter kit, signed in a headless browser (App\Lab\Sign).
            'sign-v1' => 'sign: a quote sent, signed by email code and verified, through fancy-sign in the starter kit and fancy-sign-ui in a headless browser (zero paid, certifies packages)',
            // A pixel test (kind `pixel`): the Fancy badge and beacon embedded on a
            // host page in a headless browser, verified by fancy-heuristics (App\Lab\Pixel).
            'pixel-v1' => 'pixel: the Fancy badge and beacon embedded on a host page through fancy-pixel in a headless browser, and verified by fancy-heuristics (zero paid, certifies packages)',
            // A graph test (kind `graph`): every built-in fancy-graph view, 2D and
            // 3D, in a headless browser through its public API (App\Lab\Graph).
            'graph-v1' => 'graph: every built-in fancy-graph view, 2D and 3D on fancy-3d-three, in a headless browser through its public API: picking, focus stepping, camera, labels, neighbourhood mode and both themes (zero paid, certifies packages)',
            // A map test (kind `map`): a consumer page using fancy-map (App\Lab\Map).
            'map-v1' => 'map: a consumer page using fancy-map with Leaflet: themed pins, a controlled camera, markers, live tracking, unmount and server render, with no network (zero paid, certifies packages)',
            'screens-v1' => 'screens: a real React consumer exercises addressable surfaces, scoped stores, schema, DocTree, presence, navigation, lifecycle, SSR and idle settling (zero paid, certifies packages)',
            // A template test (kind `template`): a quote with a page per pricing
            // model through fancy-template, written by fine-print (App\Lab\Template).
            // template-builder-v1: a person builds a quote template in fancy-template-ui
            // (App\Lab\Template\TemplateBuilderRunner), same `template` kind.
            'template-builder-v1' => 'template: a quote template built from nothing in the fancy-template-ui builder in a headless browser, its exact preview checked page for page against a direct fancy-template + fine-print render (zero paid, certifies packages)',
            'template-v1' => 'template: a quote with a page per pricing model rendered through fancy-template and written by fine-print (zero paid, certifies packages)',
            // An http-guard test (kind `http-guard`): fancy-conformance http rows sent
            // to a Laravel and a FastAPI host, normalised by fancy-http-errors (App\Lab\HttpGuard).
            'http-guard-v1' => 'http-guard: request guards and one error envelope over a real Laravel host (fancy-http-guard) and a real FastAPI host (fancy-http-guard-py), every response normalised by fancy-http-errors in Node (zero paid, certifies packages)',
            // A git-adapter test (kind `git-adapter`): one provider's fancy-git
            // adapter twins against the lab's fake provider server (App\Lab\GitAdapter).
            'git-adapter-v1' => 'git-adapter: one provider\'s fancy-git adapter twins (TypeScript and PHP) driven through the same scenarios against the lab\'s own fake provider server: pagination, errors, retries, hostile headers and self-hosted base URLs, with cross-twin parity (zero paid, certifies packages)',
            // A connector-forward test (kind `connector-forward`): fancy-connector-core's
            // forward parser in an Inbox host per runtime (App\Lab\ConnectorForward).
            'connector-forward-v1' => 'connector-forward: fancy-connector-core\'s forward parser called by an Inbox host in PHP (Forward::parse) and in Node (parseForward) over the same inbound mail: the client recorded as the sender, none passed through, untrusted forwards kept, hostile time bounds, cross-twin parity (zero paid, certifies packages)',
            // A laravel-jobs test (kind `laravel-jobs`): the package in a real host
            // and job-board's client over HTTP (App\Lab\LaravelJobs).
            // The laravel-host tests (kind `laravel-host`): one PHP package each
            // in a real host, driven over HTTP and in-process (App\Lab\LaravelHost).
            'audit-log-v1' => 'Audit-log candidate in a real Laravel HTTP host: authentication, tenant isolation, default-deny reads, full artisan verification, erasure and pruning (zero paid)',
            FmsHttpRunner::REFERENCE => 'FMS: real Laravel feature middleware and serial app-persisted quota for two subjects over HTTP (zero paid)',
            TeachersAidChecks::REFERENCE => 'Teachers-aid: reviewed plans and unfinished scripted turns over HTTP (zero paid)',
            'fancy-seo-v1' => 'fancy-seo: particle-academy/fancy-seo in a real Laravel host with the host half a consumer writes: the rendered head and JSON-LD, sitemap, robots, llms, well-known files, per-page Markdown and the validate command (zero paid, certifies packages)',
            'laravel-courses-v1' => 'laravel-courses: particle-academy/laravel-courses in a real Laravel host with the host half a consumer writes: authoring, enrolment, learner identity, progress, scoring, attendance, certificates and the answer key (zero paid, certifies packages)',
            'fancy-mlm-v1' => 'fancy-mlm: particle-academy/fancy-mlm in a real Laravel host with the host half a consumer writes: commission math over every tree, referral attribution across a real sign-up, sponsor permanence, audited corrections and privacy (zero paid, certifies packages)',
            'fancy-x-files-v1' => 'fancy-x-files: selected PHP candidate in a real Laravel HTTP host serving robots, security, llms and sitemap files, with protected paths, hostile matching and line-break injection checks (zero paid, certifies packages)',
            'fancy-live-v1' => 'fancy-live: particle-academy/fancy-live in a real Laravel host publishing to the lab\'s fake Pusher HTTP API: channel authorization, presence identity, signed publishing, limits, failures and secret hygiene (zero paid, certifies packages)',
            'laravel-jobs-v1' => 'laravel-jobs: particle-academy/laravel-jobs in a real Laravel host with the host half a consumer writes, and job-board\'s JobsClient driven at it over HTTP: publish gate, candidate identity, events, listener isolation, resume access, routes (zero paid, certifies packages)',
        ],
    ];

    /**
     * The references that can make NO paid call: scripted lanes whose runners
     * refuse any review policy but `checks`. A test whose every lane is one of
     * these is zero-paid, and an agent may approve it (owner, 2026-11-15,
     * q_0c6611d8). A test equal to the catalogue's "(zero paid" labels.
     */
    public const ZERO_PAID_REFERENCES = [NativeRunner::REFERENCE, TeachersAidChecks::REFERENCE, CodeEditorRunner::REFERENCE, ChartMailRunner::REFERENCE, FmsHttpRunner::REFERENCE, AudioRunner::REFERENCE, TuiRunner::REFERENCE, CatalogHttpRunner::REFERENCES[CatalogHttpRunner::PHP_KIND], CatalogHttpRunner::REFERENCES[CatalogHttpRunner::NODE_KIND], FeaturesRunner::REFERENCE, PdfRunner::REFERENCE, ChatRunner::REFERENCE, CatalogRunner::REFERENCE, TradingCoreRunner::REFERENCE, FlowMcpRunner::REFERENCE, PwaRunner::REFERENCE, ScreensTemplateRunner::REFERENCE, DevtoolsRunner::REFERENCE, HashChainRunner::REFERENCE, CollectorRunner::REFERENCE, HeuristicsRunner::REFERENCE, AgentFloBriefs::REFERENCE, 'terminal-host-v1', 'terminal-pty-v1', FlowUxReference::NAME, 'kit-v1', 'copilot-v1', 'sidecar-v1', 'passkeys-v1', 'cowork-v1', 'agent-chat-v1', 'cli-v1', 'fun-lab-v1', 'sign-v1', 'template-v1', 'pixel-v1', 'graph-v1', 'map-v1', 'screens-v1', 'template-builder-v1', 'http-guard-v1', 'git-adapter-v1', 'laravel-jobs-v1', 'audit-log-v1', 'fancy-seo-v1', 'laravel-courses-v1', 'fancy-mlm-v1', 'fancy-live-v1', 'fancy-x-files-v1', 'connector-forward-v1', 'inertia-server-v1', 'inertia-server-js-v1', 'language-twins-v1'];

    public function __construct(
        private readonly RuntimeExecutors $executors = new RuntimeExecutors,
    ) {}

    /** The lane a new test starts with: PHP, built by the lab's own model. */
    public static function starter(): array
    {
        $model = (string) config('lab.model');

        return [
            'runtime' => 'php',
            'builder' => self::BUILDER_MODEL,
            'model' => array_key_exists($model, self::MODELS) ? $model : 'claude-sonnet-5',
            'reference' => null,
        ];
    }

    /**
     * Why this lane cannot be stored for this test, or an empty list. About the
     * SHAPE: whether this machine can run it is preflight's question.
     *
     * @param  array<string,mixed>  $lane  `runtime`, `builder`, `model`, `reference`
     * @param  array<string,mixed>  $test  a shaped test row
     * @return list<string>
     */
    public static function errors(array $lane, array $test): array
    {
        $lab = (string) $test['lab'];
        $errors = [];
        $runtime = (string) ($lane['runtime'] ?? '');
        $builder = (string) ($lane['builder'] ?? self::BUILDER_MODEL);

        if ((($test['slug'] ?? null) === TeachersAidChecks::SLUG || ($lane['reference'] ?? null) === TeachersAidChecks::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === 'laravel-host' && ($test['slug'] ?? null) === TeachersAidChecks::SLUG
                && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === TeachersAidChecks::REFERENCE)) {
            $errors[] = 'Teachers-aid accepts only its named zero-paid Laravel HTTP reference and no model.';
        }

        if ((($test['slug'] ?? null) === FmsHttpRunner::SLUG || ($lane['reference'] ?? null) === FmsHttpRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === 'laravel-host' && ($test['slug'] ?? null) === FmsHttpRunner::SLUG
                && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === FmsHttpRunner::REFERENCE)) {
            $errors[] = 'FMS accepts only its named zero-paid Laravel HTTP reference and no model.';
        }

        if ((($test['kind'] ?? null) === TradingCoreRunner::KIND || ($lane['reference'] ?? null) === TradingCoreRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === TradingCoreRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === TradingCoreRunner::REFERENCE)) {
            $errors[] = 'The trading core accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === FlowMcpRunner::KIND || ($lane['reference'] ?? null) === FlowMcpRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === FlowMcpRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === FlowMcpRunner::REFERENCE)) {
            $errors[] = 'The Node MCP test accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === CatalogRunner::KIND || ($lane['reference'] ?? null) === CatalogRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === CatalogRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === CatalogRunner::REFERENCE)) {
            $errors[] = 'The Node catalog test accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === FeaturesRunner::KIND || ($lane['reference'] ?? null) === FeaturesRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === FeaturesRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === FeaturesRunner::REFERENCE)) {
            $errors[] = 'The Python features test accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === PdfRunner::KIND || ($lane['reference'] ?? null) === PdfRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === PdfRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === PdfRunner::REFERENCE)) {
            $errors[] = 'The Python PDF test accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === ChatRunner::KIND || ($lane['reference'] ?? null) === ChatRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === ChatRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === ChatRunner::REFERENCE)) {
            $errors[] = 'The Python chat test accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === CatalogHttpRunner::NODE_KIND || ($lane['reference'] ?? null) === CatalogHttpRunner::REFERENCES[CatalogHttpRunner::NODE_KIND])
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === CatalogHttpRunner::NODE_KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === CatalogHttpRunner::REFERENCES[CatalogHttpRunner::NODE_KIND])) {
            $errors[] = 'The Python catalog test accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === CatalogHttpRunner::PHP_KIND || ($lane['reference'] ?? null) === CatalogHttpRunner::REFERENCES[CatalogHttpRunner::PHP_KIND])
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === CatalogHttpRunner::PHP_KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === CatalogHttpRunner::REFERENCES[CatalogHttpRunner::PHP_KIND])) {
            $errors[] = 'The Laravel catalog test accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === TuiRunner::KIND || ($lane['reference'] ?? null) === TuiRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === TuiRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === TuiRunner::REFERENCE)) {
            $errors[] = 'The TUI consumer accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === AudioRunner::KIND || ($lane['reference'] ?? null) === AudioRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === AudioRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === AudioRunner::REFERENCE)) {
            $errors[] = 'The audio consumer accepts only its named zero-paid reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === PwaRunner::KIND || ($lane['reference'] ?? null) === PwaRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === PwaRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === PwaRunner::REFERENCE)) {
            $errors[] = 'The PWA test accepts only its zero-paid PHP reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === ScreensTemplateRunner::KIND || ($lane['reference'] ?? null) === ScreensTemplateRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === ScreensTemplateRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === ScreensTemplateRunner::REFERENCE)) {
            $errors[] = 'Only the named zero-paid saved-screen reference is supported.';
        }
        if ((($test['kind'] ?? null) === CodeEditorRunner::KIND || ($lane['reference'] ?? null) === CodeEditorRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === CodeEditorRunner::KIND
                && (($test['status'] ?? null) === 'draft' || ($test['slug'] ?? null) === CodeEditorRunner::REFERENCE)
                && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === CodeEditorRunner::REFERENCE)) {
            $errors[] = 'The editor test accepts only its named zero-paid PHP reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === NativeRunner::KIND || ($lane['reference'] ?? null) === NativeRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === NativeRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE
                && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === NativeRunner::REFERENCE)) {
            $errors[] = 'Only the named zero-paid native consumer reference is supported.';
        }
        if ((($test['kind'] ?? null) === DevtoolsRunner::KIND || ($lane['reference'] ?? null) === DevtoolsRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === DevtoolsRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === DevtoolsRunner::REFERENCE)) {
            $errors[] = 'The devtools test accepts only its zero-paid PHP reference wrapper and no model.';
        }
        if ((($test['kind'] ?? null) === CollectorRunner::KIND || ($lane['reference'] ?? null) === CollectorRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === CollectorRunner::KIND && $runtime === 'php' && $builder === self::BUILDER_REFERENCE && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === CollectorRunner::REFERENCE)) {
            $errors[] = 'The heuristics collector requires its own zero-paid reference lane.';
        }
        if (($test['kind'] ?? null) === HeuristicsRunner::KIND || ($lane['reference'] ?? null) === HeuristicsRunner::REFERENCE) {
            if ($lab !== TestSpec::LAB_SITES || ($test['kind'] ?? null) !== HeuristicsRunner::KIND
                || $runtime !== 'php' || $builder !== self::BUILDER_REFERENCE || ($lane['model'] ?? null) !== null || ($lane['reference'] ?? null) !== HeuristicsRunner::REFERENCE) {
                $errors[] = 'Python heuristics runs only its own named zero-paid reference.';
            }
        }

        if ((($test['kind'] ?? null) === 'chart-mail' || ($lane['reference'] ?? null) === 'chart-image-mail-v1')
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === 'chart-mail'
                && (($test['status'] ?? null) === 'draft' || ($test['slug'] ?? null) === 'chart-image-mail-v1')
                && ($lane['runtime'] ?? null) === 'php' && ($lane['builder'] ?? null) === 'reference'
                && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === 'chart-image-mail-v1')) {
            $errors[] = 'The chart-mail reference belongs only to its reviewed zero-paid PHP consumer.';
        }

        if ((($test['kind'] ?? null) === HashChainRunner::KIND || ($lane['reference'] ?? null) === HashChainRunner::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === HashChainRunner::KIND
                // Draft construction precedes the stable slug assignment. Drafts cannot run.
                && (($test['status'] ?? null) === 'draft' || ($test['slug'] ?? null) === HashChainBrief::SLUG) && ($lane['runtime'] ?? null) === 'php'
                && ($lane['builder'] ?? null) === 'reference' && ($lane['model'] ?? null) === null
                && ($lane['reference'] ?? null) === HashChainRunner::REFERENCE)) {
            $errors[] = 'The hash-chain zero-paid reference belongs only to its reviewed storage test.';
        }
        if ((($test['kind'] ?? null) === AgentFloBriefs::KIND || ($lane['reference'] ?? null) === AgentFloBriefs::REFERENCE)
            && ! ($lab === TestSpec::LAB_SITES && ($test['kind'] ?? null) === AgentFloBriefs::KIND
                && $runtime === 'php' && $builder === self::BUILDER_REFERENCE
                && ($lane['model'] ?? null) === null && ($lane['reference'] ?? null) === AgentFloBriefs::REFERENCE)) {
            $errors[] = 'Agent-flo runs only its own zero-paid PHP reference with checks review.';
        }

        $terminal = ['terminal-host', 'terminal-pty'];
        if (in_array($test['kind'] ?? null, $terminal, true) || in_array($lane['reference'] ?? null, ['terminal-host-v1', 'terminal-pty-v1'], true)) {
            if ($lab !== TestSpec::LAB_SITES || ! in_array($test['kind'] ?? null, $terminal, true)
                || $runtime !== 'php' || $builder !== self::BUILDER_REFERENCE || ($lane['model'] ?? null) !== null
                || ($lane['reference'] ?? null) !== $test['kind'].'-v1') {
                $errors[] = 'A terminal consumer uses only its own zero-paid PHP controller reference and no model.';
            }
        }

        if (($lane['reference'] ?? null) === FlowUxReference::NAME && ! FlowUxReference::matches($test, $lane)) {
            $errors[] = 'Flow UX is only the named Node reference for its exact reviewed definition.';
        }

        if (! in_array($runtime, self::RUNTIMES[$lab] ?? [], true)) {
            $errors[] = 'runtime must be one of '.implode(', ', self::RUNTIMES[$lab] ?? []).'.';
        }

        if ($builder === self::BUILDER_MODEL) {
            if (! array_key_exists((string) ($lane['model'] ?? ''), self::MODELS)) {
                $errors[] = 'model must be one of '.implode(', ', array_keys(self::MODELS)).'.';
            }
        } elseif ($builder === self::BUILDER_REFERENCE) {
            $reference = (string) ($lane['reference'] ?? '');

            if (! array_key_exists($reference, self::REFERENCES[$lab] ?? [])) {
                $errors[] = 'reference must be one of '.implode(', ', array_keys(self::REFERENCES[$lab] ?? [])).'.';
            } elseif ($lab === TestSpec::LAB_FLOW && ($test['reference_graph'] ?? null) === null && $reference !== FlowUxReference::NAME) {
                // A control that cannot exist would run as a failing lane and
                // read as a verdict about the reference, when there is none.
                $errors[] = 'this test has no reference graph to run as a control.';
            }
        } else {
            $errors[] = 'builder must be model or reference.';
        }

        if (($lane['page_limit_usd'] ?? null) !== null) {
            $limit = self::pageLimit($lane['page_limit_usd']);
            $ceiling = config('lab.budget.sites.session_usd');
            if ($lab !== TestSpec::LAB_SITES || $builder !== self::BUILDER_MODEL) {
                $errors[] = 'page_limit_usd applies only to a website lane built by a model.';
            } elseif ($limit === null || $limit <= 0 || ! is_numeric($ceiling) || $limit > (float) $ceiling) {
                $errors[] = 'page_limit_usd must be a positive amount no higher than the sites session cap ($'.number_format((float) $ceiling, 2).').';
            }
        }

        return $errors;
    }

    /**
     * A lane's per-page build limit override as a float, or null when it is
     * absent or not a finite number (which errors() then refuses). Numbers
     * only: a numeric string from a form is accepted, a word is not.
     */
    public static function pageLimit(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ((is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value)))) && is_finite((float) $value)) {
            return (float) $value;
        }

        return null;
    }

    /**
     * Why this machine cannot run the lane, or null.
     *
     * @param  array<string,mixed>  $lane
     * @param  list<string>  $requiredKinds  the kinds a flow test's graph must use
     */
    public function refusal(string $lab, array $lane, array $requiredKinds = []): ?string
    {
        return $this->executors->refusal($lab, (string) $lane['runtime'], $requiredKinds);
    }

    /** How a lane reads to a person: `node · Haiku 4.5`, `php · Reference graph`. */
    public static function label(array $lane, string $lab): string
    {
        $builder = ($lane['builder'] ?? self::BUILDER_MODEL) === self::BUILDER_REFERENCE
            ? (self::REFERENCES[$lab][(string) $lane['reference']] ?? (string) $lane['reference'])
            : (self::MODELS[(string) $lane['model']] ?? (string) $lane['model']);

        $limit = self::pageLimit($lane['page_limit_usd'] ?? null);

        return $lane['runtime'].' · '.$builder.($limit === null ? '' : ' · $'.number_format($limit, 2).' / page');
    }

    /**
     * Parse `runtime:model, runtime:reference:graph` as a tool or CLI argument
     * writes a list of lanes.
     *
     * @return list<array{runtime:string, builder:string, model:?string, reference:?string}>
     */
    public static function parse(string $csv): array
    {
        $lanes = [];

        foreach (array_filter(array_map('trim', explode(',', $csv))) as $spec) {
            $parts = array_map('trim', explode(':', $spec));
            $runtime = $parts[0] ?? '';

            if (($parts[1] ?? '') === self::BUILDER_REFERENCE) {
                $lanes[] = ['runtime' => $runtime, 'builder' => self::BUILDER_REFERENCE, 'model' => null, 'reference' => $parts[2] ?? ''];
            } else {
                // `php:claude-opus-5-5@2.50`: that lane's per-page build limit override.
                [$model, $limit] = array_pad(explode('@', $parts[1] ?? '', 2), 2, null);
                $lanes[] = ['runtime' => $runtime, 'builder' => self::BUILDER_MODEL, 'model' => trim((string) $model), 'reference' => null,
                    'page_limit_usd' => $limit === null ? null : (self::pageLimit(trim($limit)) ?? trim($limit))];
            }
        }

        return $lanes;
    }
}
