<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Advisor\AdvisorRunner;
use App\Lab\AgentChat\AgentChatGraphProvenance;
use App\Lab\AgentChat\AgentChatRunner;
use App\Lab\AgentFlo\AgentFloRunner;
use App\Lab\Audio\AudioRunner;
use App\Lab\Audio\AudioUsage;
use App\Lab\CatalogHttp\CatalogRunner as CatalogHttpRunner;
use App\Lab\CatalogHttp\CatalogUsage as CatalogHttpUsage;
use App\Lab\CatalogPython\CatalogRunner;
use App\Lab\CatalogPython\CatalogUsage;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\ChartMail\ChartMailRunner;
use App\Lab\ChartMail\ChartMailUsage;
use App\Lab\ChatPython\ChatRunner;
use App\Lab\ChatPython\ChatUsage;
use App\Lab\Cli\CliRunner;
use App\Lab\CodeEditor\CodeEditorRunner;
use App\Lab\CodeEditor\CodeEditorUsage;
use App\Lab\ConnectorForward\ConnectorForwardRunner;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\Cowork\SocketCandidates;
use App\Lab\Devtools\DevtoolsRunner;
use App\Lab\Devtools\DevtoolsUsage;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\Docs\Stack;
use App\Lab\FeaturesPython\FeaturesRunner;
use App\Lab\FeaturesPython\FeaturesUsage;
use App\Lab\Feedback\LabError;
use App\Lab\Feedback\ZeroLearningReporter;
use App\Lab\FlowMcp\FlowMcpRunner;
use App\Lab\FlowMcp\FlowMcpUsage;
use App\Lab\FlowTools;
use App\Lab\FlowUx\FlowUxControl;
use App\Lab\FlowUx\FlowUxReference;
use App\Lab\FunLab\FunLabRunner;
use App\Lab\GitAdapter\GitAdapterRunner;
use App\Lab\Graph\GraphRunner;
use App\Lab\HashChain\HashChainRunner;
use App\Lab\HashChain\HashChainUsage;
use App\Lab\Hermetic;
use App\Lab\Heuristics\CollectorRunner;
use App\Lab\Heuristics\CollectorUsage;
use App\Lab\Heuristics\HeuristicsRunner;
use App\Lab\HttpGuard\HttpGuardRunner;
use App\Lab\InertiaServer\InertiaServerJsRunner;
use App\Lab\InertiaServer\InertiaServerRunner;
use App\Lab\KitSite\KitCopilotRunner;
use App\Lab\KitSite\KitSiteRunner;
use App\Lab\LabRunner;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneActivity;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\LaneRuntime;
use App\Lab\Lanes\NodeRootOperations;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Lanes\RustJsonHost;
use App\Lab\LanguageTwins\TwinRunner;
use App\Lab\LaravelHost\AuditLogCandidate;
use App\Lab\LaravelHost\CoursesCandidates;
use App\Lab\LaravelHost\CoursesFinePrintCandidate;
use App\Lab\LaravelHost\FmsHttpChecks;
use App\Lab\LaravelHost\FmsHttpRunner;
use App\Lab\LaravelHost\FmsHttpUsage;
use App\Lab\LaravelHost\LaravelHostRunner;
use App\Lab\LaravelHost\TeachersAidChecks;
use App\Lab\LaravelHost\TeachersAidUsage;
use App\Lab\LaravelJobs\LaravelJobsRunner;
use App\Lab\LearningFiler;
use App\Lab\Map\MapRunner;
use App\Lab\NativeUi\NativeRunner;
use App\Lab\NativeUi\NativeUsage;
use App\Lab\Passkeys\PasskeysRunner;
use App\Lab\PdfReaderPython\PdfRunner;
use App\Lab\PdfReaderPython\PdfUsage;
use App\Lab\Pixel\PixelRunner;
use App\Lab\Pwa\PwaRunner;
use App\Lab\Pwa\PwaUsage;
use App\Lab\RunLog;
use App\Lab\Screens\ScreensRunner;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use App\Lab\Sidecar\SidecarRunner;
use App\Lab\Sign\SignRunner;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Spend\StreamTiming;
use App\Lab\Template\ExpressionCandidate;
use App\Lab\Template\TemplateBuilderRunner;
use App\Lab\Template\TemplateRunner;
use App\Lab\Terminal\TerminalRunner;
use App\Lab\Terminal\TerminalUsage;
use App\Lab\Tests\LabTest;
use App\Lab\TradingCore\TradingCoreRunner;
use App\Lab\TradingCore\TradingCoreUsage;
use App\Lab\Tui\TuiRunner;
use App\Lab\Tui\TuiUsage;
use App\Lab\WatchedBuild;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * One lane: a test, run on one runtime by one builder, judged blind.
 *
 * ## What a lane changes, and what it must not
 *
 * The BUILDER -- a model, or a control -- and the runtime the build goes
 * through. Never the reviewer: every lane of a test is judged by the same
 * reviewer, on the same evidence read from the artifact, and the reviewer is not
 * told which lane it is judging. That is what makes lanes comparable side by side
 * rather than a set of unrelated runs that happen to share a title.
 *
 * ## The only way a test runs
 *
 * There used to be four: a flow single run, a documents single run, a lane, and
 * the CLI, each persisting something different. Every run of every test is now a
 * lane of a run, from whatever surface started it.
 *
 * ## Every step is an activity row
 *
 * The runners narrate each step into a run log; this lane's log is mirrored into
 * `lab_lane_activities`, which the run room polls. A lane that dies still leaves
 * its steps and a terminal status, from `failed()` if nowhere else -- and in
 * every case its run is ADVANCED, so a queue never stalls behind a lane that
 * crashed.
 */
final class RunLaneJob implements ShouldQueue
{
    use Queueable;

    /** A lane is a model conversation; a silent retry would bill twice. */
    public int $tries = 1;

    // Keep the worker bound beyond the configured transport and settlement margin.
    public int $timeout;

    /**
     * Instruments whose runner records measured npm packages in `used_packages`,
     * from its own fixture or retained environment and execution coverage.
     * Persist that result: looking it up again in shared node_modules would
     * describe a different installation, possibly installed after the run.
     */
    public const SELF_CREDITING_NPM = [NativeRunner::KIND, CodeEditorRunner::KIND, AudioRunner::KIND, TuiRunner::KIND, CatalogHttpRunner::PHP_KIND, CatalogHttpRunner::NODE_KIND, FeaturesRunner::KIND, PdfRunner::KIND, ChatRunner::KIND, CatalogRunner::KIND, TradingCoreRunner::KIND, FlowMcpRunner::KIND, PwaRunner::KIND, ScreensTemplateRunner::KIND, DevtoolsRunner::KIND, CollectorRunner::KIND, HeuristicsRunner::KIND, SidecarRunner::KIND, HttpGuardRunner::KIND, PasskeysRunner::KIND, CoworkRunner::KIND, AgentChatRunner::KIND, FunLabRunner::KIND, SignRunner::KIND, PixelRunner::KIND, GraphRunner::KIND, MapRunner::KIND, ScreensRunner::KIND, TemplateRunner::KIND, GitAdapterRunner::KIND, LaravelJobsRunner::KIND, ConnectorForwardRunner::KIND, InertiaServerRunner::KIND, TwinRunner::KIND];

    public function __construct(
        public readonly int $laneId,
    ) {
        $this->timeout = StreamTiming::jobTimeoutSeconds();
    }

    public function handle(): void
    {
        $lane = DB::table('lab_lanes')->find($this->laneId);

        if ($lane === null || $lane->status !== 'queued') {
            // Cancelled while it waited, or already handled by another worker.
            return;
        }

        $run = DB::table('lab_runs')->find($lane->run_id);

        try {
            // The gate, again, at the moment of running: a queue can outlive a
            // revision, and a lane run against words nobody approved is a
            // verdict about nothing in particular.
            $test = LabTest::fromRow(LabRuns::assertRunnable((int) $run->test_id));
        } catch (RuntimeException $e) {
            $this->markFailed('Refused: '.$e->getMessage());
            LabRuns::advance((int) $lane->run_id);

            return;
        }

        $started = DB::table('lab_lanes')->where('id', $this->laneId)->where('status', 'queued')->update([
            'status' => 'running',
            'started_at' => now(),
            'updated_at' => now(),
        ]);
        if ($started === 0) {
            return;
        }
        LaneActivity::record($this->laneId, 'lane.started', 'Started: '.LaneCatalog::label((array) $lane, $test->lab).'.');

        $log = RunLog::start('lane-'.$this->laneId)
            ->mirrorTo(function (string $type, array $entry): void {
                LaneActivity::fromLog($this->laneId, $type, $entry);
                $this->showVerdictNow($type, $entry);
            });

        // The runtime the lane's work goes through. The writer tools and the
        // graph executor read it from the container, the same way they already
        // read the run's artifact directory.
        app()->instance(LaneRuntime::class, new LaneRuntime((string) $lane->runtime));
        app()->instance(NodeRootOperations::class, new NodeRootOperations($this->laneId));

        try {
            match (true) {
                $test->isSites() => $this->sites($test, $log),
                $test->isDocuments() => $this->documents($lane, $run, $test, $log),
                default => $this->flow($lane, $run, $test, $log),
            };
        } catch (Throwable $e) {
            $this->markFailed($e::class.': '.$e->getMessage());
            $this->reportLabError('A lane crashed', $e, $lane, $test);

            throw $e;
        } finally {
            app()->forgetInstance(LaneRuntime::class);
            app()->forgetInstance(NodeRootOperations::class);
            LabRuns::advance((int) $lane->run_id);
        }
    }

    public function failed(?Throwable $e): void
    {
        $lane = DB::table('lab_lanes')->find($this->laneId);

        if ($lane !== null && in_array($lane->status, ['queued', 'running'], true)) {
            $this->markFailed('The lane did not finish: '.($e?->getMessage() ?? 'unknown'));
            LabRuns::advance((int) $lane->run_id);

            // A worker killed mid-lane (timeout, memory, a deploy) never reaches
            // handle()'s catch, so this is the only place it can be reported.
            $this->reportLabError(
                'A lane did not finish',
                $e ?? new RuntimeException('the worker stopped without an exception'),
                $lane,
                null,
            );
        }
    }

    /**
     * Report the lab's own failure as a [0L] issue, and never fail doing it.
     *
     * Queued, so GitHub's latency is not the failing lane's. If the queue itself
     * is what broke -- the database it lives in, say -- the report is made
     * here, synchronously, rather than lost with the dispatch.
     */
    private function reportLabError(string $summary, Throwable $e, object $lane, ?LabTest $test): void
    {
        if (! config('flabs.report_lab_errors', true)) {
            return;
        }

        try {
            $config = ['runtime' => (string) $lane->runtime, 'builder' => (string) $lane->builder, 'model' => $lane->model, 'reference' => $lane->reference];
            $context = array_filter([
                'lane_id' => (int) $lane->id,
                'run_id' => (int) $lane->run_id,
                'url' => url('/runs/'.$lane->run_id.'?lane='.$lane->id),
                'lane' => LaneCatalog::label($config, $test->lab ?? 'documents'),
                'test_id' => $test?->testId,
                'test' => $test?->title,
                'lab' => $test?->lab,
                'runtime' => (string) $lane->runtime,
                'builder' => (string) $lane->builder,
                'model' => $lane->model,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');

            $error = LabError::fromThrowable(LabError::SOURCE_LANE, $summary, $e, $context);
        } catch (Throwable) {
            return;
        }

        try {
            ReportZeroLearningJob::dispatch($error);
        } catch (Throwable) {
            try {
                (new ReportZeroLearningJob($error))->handle(app(ZeroLearningReporter::class));
            } catch (Throwable) {
                // Nothing left to tell. The lane's own row already carries the error.
            }
        }
    }

    private function sites(LabTest $test, RunLog $log): void
    {
        if ($test->kind === ChartMailRunner::KIND) {
            $report = app(ChartMailRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === HashChainRunner::KIND) {
            $report = app(HashChainRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === AgentFloRunner::KIND) {
            $report = app(AgentFloRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === 'advisor') {
            $report = app(AdvisorRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === 'site') {
            // A whole kit site. The reference lane is a control: a hand-written
            // site has no semantic verdict to reach, so it settles on its
            // structural one, as a flow control does.
            $report = app(KitSiteRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === 'copilot') {
            // A scripted MCP client drives a kit site over bridges: a control,
            // settled on its structural verdict like the kit reference lane.
            $report = app(KitCopilotRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === CliRunner::KIND) {
            // The candidate fancy-cli run as a consumer runs it, in a scratch
            // Vite + React project: a control, settled on its structural verdict.
            $report = app(CliRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === 'passkeys') {
            // A scripted browser with a virtual authenticator against a real
            // passkey backend: a control, settled on its structural verdict.
            $report = app(PasskeysRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === 'cowork') {
            // Two scripted browser peers over a real Laravel host and Reverb:
            // a control, settled on its structural verdict.
            $report = app(CoworkRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === SignRunner::KIND) {
            // A real e-signature envelope through the candidate fancy-sign
            // (and fine-print) in the starter kit, signed in a headless browser
            // built from the candidate fancy-sign-ui: a control, settled on its
            // structural verdict. Credited from the class log and the browser.
            $report = app(SignRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === TradingCoreRunner::KIND) {
            $report = app(TradingCoreRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === FlowMcpRunner::KIND) {
            $report = app(FlowMcpRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === CatalogRunner::KIND) {
            $report = app(CatalogRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === FeaturesRunner::KIND) {
            $report = app(FeaturesRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === PdfRunner::KIND) {
            $report = app(PdfRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === ChatRunner::KIND) {
            $report = app(ChatRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if (isset(CatalogHttpRunner::REFERENCES[$test->kind])) {
            $report = app(CatalogHttpRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === TuiRunner::KIND) {
            $report = app(TuiRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === AudioRunner::KIND) {
            $report = app(AudioRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === PwaRunner::KIND) {
            $report = app(PwaRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === ScreensTemplateRunner::KIND) {
            $report = app(ScreensTemplateRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === CodeEditorRunner::KIND) {
            $report = app(CodeEditorRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === NativeRunner::KIND) {
            $report = app(NativeRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === DevtoolsRunner::KIND) {
            $report = app(DevtoolsRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === CollectorRunner::KIND) {
            $report = app(CollectorRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }
        if ($test->kind === HeuristicsRunner::KIND) {
            $report = app(HeuristicsRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === PixelRunner::KIND) {
            // The Fancy badge and beacon embedded on a host page in a headless
            // browser through the candidate fancy-pixel, and verified by the
            // candidate fancy-heuristics' detector: a control, settled on its
            // structural verdict. Credited from browser coverage and the class log.
            $report = app(PixelRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === ScreensRunner::KIND) {
            $report = app(ScreensRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === MapRunner::KIND) {
            // A consumer page using the candidate fancy-map in a headless browser:
            // a control, settled on its structural verdict. Credited from browser coverage.
            $report = app(MapRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === GraphRunner::KIND) {
            // Every built-in fancy-graph view, 2D and 3D, in a headless browser
            // through the candidate's public API: a control, settled on its
            // structural verdict. Credited from browser coverage.
            $report = app(GraphRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if (in_array($test->kind, TerminalRunner::KINDS, true)) {
            $report = app(TerminalRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === GitAdapterRunner::KIND) {
            // One provider's fancy-git adapter twins (TypeScript and PHP) driven
            // through the same scenarios against the lab's fake provider server:
            // a control, settled on its structural verdict. Credited from the
            // class log and the Node coverage (loaded, loaded_npm).
            $report = app(GitAdapterRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === LaravelHostRunner::KIND) {
            // One PHP package (fancy-seo, laravel-courses, fancy-mlm-php or
            // fancy-live, named by the lane's reference) in a real host (the
            // starter kit + the candidate + the host overlay), driven over HTTP
            // and in-process: a control, settled on its structural verdict.
            // Credited from the class log (loaded); no npm is loaded.
            $report = ($test->slug === FmsHttpRunner::SLUG ? app(FmsHttpRunner::class) : app(LaravelHostRunner::class))->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === ConnectorForwardRunner::KIND) {
            // fancy-connector-core's forward parser called by an Inbox host in
            // each runtime over the same inbound mail: a control, settled on its
            // structural verdict. Credited from the class log and the Node
            // coverage of the benchmark's own fixture (loaded, used_packages).
            $report = app(ConnectorForwardRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === LaravelJobsRunner::KIND) {
            // laravel-jobs in a real host (the starter kit + the candidate + the
            // host overlay) with job-board's JobsClient driven at it over HTTP:
            // a control, settled on its structural verdict. Credited from the
            // class log and the Node coverage of job-board's own runtime
            // (loaded, loaded_npm + used_packages).
            $report = app(LaravelJobsRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === TwinRunner::KIND) {
            // One family of packages that promise the same behaviour in several
            // languages, each doing the same job: a control, settled on its
            // structural verdict. Credited from the class log, the Node
            // coverage and the Python behaviour report, once proven.
            $report = app(TwinRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === InertiaServerRunner::KIND) {
            // One package per test: the Python package on an ASGI host, or the
            // npm package on a Node host. Both zero-paid.
            $runner = $test->slug === InertiaServerJsRunner::SLUG ? InertiaServerJsRunner::class : InertiaServerRunner::class;
            $report = app($runner)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === HttpGuardRunner::KIND) {
            // The request guards and the one error envelope over a real Laravel
            // host and a real FastAPI host, normalised in Node by the candidate
            // fancy-http-errors: a control, settled on its structural verdict.
            // Credited from the class log, the Python module report and the
            // Node coverage (loaded, loaded_python, loaded_npm), as sidecar-auth.
            $report = app(HttpGuardRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === TemplateRunner::KIND) {
            // A quote rendered through the candidate fancy-template and written
            // by fine-print, in a bare Composer host: a control, settled on its
            // structural verdict. Credited from the host's class log.
            $report = app(TemplateRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === FunLabRunner::KIND) {
            // A scripted gamification season through the candidate
            // laravel-fun-lab in the starter kit: a control, settled on its
            // structural verdict. Credited from the host's class log.
            $report = app(FunLabRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === 'agent-chat') {
            // A scripted browser and a scripted Harness agent over a real
            // Laravel host: a control, settled on its structural verdict.
            $report = app(AgentChatRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        if ($test->kind === 'sidecar') {
            // A scripted Laravel caller against a real sidecar process: a
            // control, settled on its structural verdict.
            $report = app(SidecarRunner::class)->run($this->laneId, $test, $log);
            $this->markFinished($report->isClean(), $report->toArray(), $report->stack, control: true);

            return;
        }

        $report = app(SiteLabRunner::class)->run($this->laneId, $test, $log);
        $this->markFinished($report->isClean(), $report->toArray(), $report->stack);
    }

    private function documents(object $lane, object $run, LabTest $test, RunLog $log): void
    {
        $artifacts = new Artifacts(storage_path('app/lab-artifacts/lane-'.$this->laneId.'-'.bin2hex(random_bytes(3))));
        app()->instance(Artifacts::class, $artifacts);

        $stack = $this->stackFor(Stack::capture((string) $test->kind), $lane, (string) $test->kind);
        // Every paid call books under this lane, so the spend tracker sees it.
        $runner = (new DocLabRunner($artifacts))->forLane($this->laneId, (int) $run->id);

        $report = $lane->builder === LaneCatalog::BUILDER_REFERENCE
            ? $runner->control($test, (string) $lane->reference, now(), $log)
            : $runner->run($test, now(), $log, (string) ($run->guidance ?? ''), (string) $lane->model);

        if ($report->labError !== null) {
            // The build THREW. Nothing was built, so nothing was judged: this is
            // the lab breaking, and recording it as "structural: fail" sent a
            // reader to debug a writer that never got to run.
            $this->markFailed('The lab broke before it could judge: '.$report->labError::class.': '.$report->labError->getMessage());
            $this->reportLabError('A documents lane build crashed', $report->labError, $lane, $test);

            return;
        }

        $this->markFinished($report->isClean(), $report->toArray(), $stack);
    }

    private function flow(object $lane, object $run, LabTest $test, RunLog $log): void
    {
        if ($lane->reference === FlowUxReference::NAME) {
            if ($lane->runtime !== 'node' || $lane->builder !== 'reference' || $lane->model !== null || $run->review_policy !== 'checks') {
                throw new RuntimeException('Flow UX requires its Node reference lane and checks-only policy.');
            }
            FlowUxReference::assertTest($test, (array) $lane);
            $result = app(FlowUxControl::class)->run($test);
            $stack = ['runtime' => 'node', 'builder' => 'reference', 'model' => null, 'reference' => $lane->reference,
                'instrument' => 'flow-ux', 'definition_digest' => $test->digest, 'local_test_id' => $test->testId, 'engine' => $result['engine']];
            $log->append('built', ['control' => true, 'transcript' => '(batch graph and measured FlowRunnerUx; no agent involved)']);
            $log->append('verdict', ['structural' => $result['report']['structural'], 'semantic' => $result['report']['semantic'], 'control' => true]);
            $this->markFinished($result['clean'], $result['report'], $stack, control: true);

            return;
        }
        Hermetic::install();
        $tools = FlowTools::resolve();

        $stack = [
            'runtime' => (string) $lane->runtime,
            'builder' => (string) $lane->builder,
            'model' => $lane->model,
            'reference' => $lane->reference,
            'tool_mode' => $tools->mode(),
            // The engine that RAN the graph, by package and version. The
            // authoring tools are PHP on every lane; a verdict is about the
            // engine named here.
            'engine' => RuntimeExecutors::flow((string) $lane->runtime)->package(),
            // The authoring tools a model lane builds through, by commit, so a
            // lab-run certificate for fancy-flow-mcp has something to match.
            // A reference control records them too but never calls them, which
            // is why lab:certify counts only model lanes for this package.
            'tools' => [
                'name' => 'particle-academy/fancy-flow-mcp',
                'version' => Stack::version('particle-academy/fancy-flow-mcp'),
                'reference' => Stack::reference('particle-academy/fancy-flow-mcp'),
            ],
        ];

        if ($lane->builder === LaneCatalog::BUILDER_REFERENCE) {
            $log->append('built', ['control' => true, 'transcript' => '(control: the reference graph -- no agent involved)']);
            $report = (new LabRunner)->runReference($test, (array) $test->referenceGraph, new \DateTimeImmutable);
            $log->append('verdict', [
                'structural' => $report->toArray()['structural'],
                'semantic' => $report->toArray()['semantic'],
                'kindsUsed' => $report->kindsUsed,
                'control' => true,
            ]);
            // A flow control's semantic verdict is UNKNOWN by construction -- the
            // graph was authored to the expectation -- so the lane settles on
            // its structural verdict. Read as "unjudged", a control that works
            // looks exactly like one that could not be read.
            if ($report->engineEvidence !== null) {
                $stack['engine'] = $report->engineEvidence;
            }
            $this->markFinished($report->structural->outcome->value === 'pass', $report->toArray(), $stack, control: true);

            return;
        }

        // The flow lab builds through Prism with `lab.model`. The lane sets the
        // BUILDER's model for its own run and pins the reviewer to the one it
        // would have used anyway, so changing lanes never changes the judge.
        $builder = config('lab.model');
        $reviewer = config('lab.reviewer_model');
        config(['lab.model' => (string) $lane->model, 'lab.reviewer_model' => $reviewer ?: $builder]);

        // WHEN the agent looked, which is not when the finding is written. The
        // two are minutes apart here and can be hours apart behind a queue.
        $observedAt = new \DateTimeImmutable;

        try {
            $build = (new WatchedBuild)->run($test, $tools, $log, (string) ($run->guidance ?? ''), 'flow-lab-run-'.$run->id);

            if ($build['exception'] !== null && ! $build['refused']) {
                // The build THREW -- a provider, the harness, the database -- so
                // the agent never finished and there is no graph to judge. Judged
                // anyway it read as "the agent did not produce a workflow", and
                // was filed as a finding about the TOOLS.
                $this->markFailed('The lab broke before it could judge: '.$build['exception']::class.': '.$build['exception']->getMessage());
                $this->reportLabError('A flow lane build crashed', $build['exception'], $lane, $test);

                return;
            }

            $report = (new LabRunner)->judge($test, $build, $tools, new \DateTimeImmutable);
        } finally {
            config(['lab.model' => $builder, 'lab.reviewer_model' => $reviewer]);
        }

        // Every BUILT flow lane files its 0L, as every flow run always did (see
        // LearningFiler: a run that leaves no trace is gone when the tab closes).
        // A lane is now a run a person chose to start, not one cell of a forced
        // matrix, and a clean one is filed at `info` so it does not compete with
        // a finding. Controls file nothing: nobody's agent was involved.
        $learningId = config('lab.file_learnings', true)
            ? (new LearningFiler)->file($report, new \DateTimeImmutable, $observedAt)
            : null;

        $summary = $report->toArray() + ['learning_id' => $learningId];

        // The verdict ON the record, where the inspector reads the lane's steps.
        // An empty entry said "a verdict happened" and nothing about which.
        $log->append('verdict', [
            'structural' => $summary['structural'],
            'semantic' => $summary['semantic'],
            'kindsUsed' => $report->kindsUsed,
            'learningId' => $learningId,
        ]);

        if ($report->engineEvidence !== null) {
            $stack['engine'] = $report->engineEvidence;
        }
        $this->markFinished($report->isClean(), $summary, $stack);
    }

    /**
     * @param  array<string,mixed>  $stack
     * @return array<string,mixed>
     */
    private function stackFor(array $stack, object $lane, string $kind): array
    {
        $stack['builder'] = (string) $lane->builder;
        $stack['model'] = $lane->model;
        $stack['reference'] = $lane->reference;
        $stack['runtime'] = (string) $lane->runtime;

        // The writer is the RUNTIME's package. A Node lane's verdict recorded
        // against the PHP package's version would be attributed to code that
        // never touched the document.
        if ($lane->runtime !== 'php') {
            $stack['writer'] = RuntimeExecutors::documents((string) $lane->runtime)->package($kind);
        }

        return $stack;
    }

    /**
     * @param  array<string,mixed>  $summary
     * @param  array<string,mixed>  $stack
     */
    /**
     * A verdict reaches the lane row the moment it is known.
     *
     * Verdicts were written only when the whole lane settled, so the page said
     * "structural: pending" beside a log line reading "Structural check: pass"
     * for as long as the semantic and rubric reviews took. The lane is still
     * running; only the verdict columns move. markFinished() writes the final
     * values over these.
     *
     * @param  array<string, mixed>  $entry
     */
    private function showVerdictNow(string $type, array $entry): void
    {
        if (! in_array($type, ['structural', 'semantic'], true) || ! is_string($entry['outcome'] ?? null)) {
            return;
        }

        DB::table('lab_lanes')->where('id', $this->laneId)->where('status', 'running')->update([
            $type.'_outcome' => $entry['outcome'],
            $type.'_reasoning' => is_string($entry['reasoning'] ?? null) ? $entry['reasoning'] : null,
            'updated_at' => now(),
        ]);
    }

    private function markFinished(bool $clean, array $summary, array $stack, bool $control = false): void
    {
        $operations = NodeRootOperations::current();
        if ($operations?->laneId !== $this->laneId) {
            $operations = new NodeRootOperations($this->laneId);
        }
        $stack = $operations->apply($stack);
        $used = $this->used($stack, $summary);
        $candidateError = in_array($stack['instrument'] ?? null, ['advisor', CodeEditorRunner::KIND, ChartMailRunner::KIND, HashChainRunner::KIND, AgentFloRunner::KIND, ...TerminalRunner::KINDS], true)
            && is_string($used['error'] ?? null) ? $used['error'] : null;
        $primaryError = $candidateError;
        if ($candidateError !== null) {
            $existingError = DB::table('lab_lanes')->where('id', $this->laneId)->value('error');
            if (is_string($existingError) && $existingError !== '') {
                $primaryError = $existingError;
            } elseif (($summary['structural']['outcome'] ?? null) === 'fail') {
                $messages = [$summary['structural']['reasoning'] ?? null, ...($summary['structural']['evidence'] ?? [])];
                $originalError = implode("\n", array_filter($messages, static fn ($message): bool => is_string($message) && $message !== ''));
                if ($originalError !== '') {
                    $primaryError = $originalError;
                }
            }
            $clean = false;
            $summary['candidate_provenance_error'] = $candidateError;
            $summary['provenance_original_structural'] ??= $summary['structural'] ?? null;
            if (($summary['structural']['outcome'] ?? null) !== 'fail') {
                $label = match (true) {
                    ($stack['instrument'] ?? null) === CodeEditorRunner::KIND => 'Editor',
                    ($stack['instrument'] ?? null) === ChartMailRunner::KIND => 'Chart mail',
                    ($stack['instrument'] ?? null) === HashChainRunner::KIND => 'Hash-chain',
                    ($stack['instrument'] ?? null) === AgentFloRunner::KIND => 'Agent-flo',
                    in_array($stack['instrument'] ?? null, TerminalRunner::KINDS, true) => 'Terminal',
                    default => 'Advisor',
                };
                $summary['structural'] = ['outcome' => 'fail', 'reasoning' => $label.' candidate provenance mismatch at settlement.', 'evidence' => [$candidateError]];
            }
            $summary['clean'] = false;
        }
        // Three outcomes, not two. A verdict the reviewer could not REACH is an
        // open question: marking the lane "failed" for it would report a defect
        // nobody observed.
        $outcomes = [$summary['structural']['outcome'] ?? null, $summary['semantic']['outcome'] ?? null];
        $judged = $control ? [$outcomes[0]] : $outcomes;
        $status = $clean ? 'clean' : (in_array('fail', $judged, true) ? 'failed' : 'unjudged');
        DB::table('lab_lanes')->where('id', $this->laneId)->update([
            // Beside the stack, never in it: a site stack is an instrument
            // identity SiteRsi hashes, and a new key there reads as a new
            // instrument.
            'used' => json_encode($used, JSON_UNESCAPED_SLASHES),
            'status' => $status,
            'structural_outcome' => $summary['structural']['outcome'] ?? null,
            'structural_reasoning' => $summary['structural']['reasoning'] ?? null,
            'semantic_outcome' => $summary['semantic']['outcome'] ?? null,
            'semantic_reasoning' => $summary['semantic']['reasoning'] ?? null,
            'report' => json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'stack' => json_encode($stack),
            'finished_at' => now(),
            'updated_at' => now(),
            ...($candidateError === null ? [] : ['error' => $primaryError]),
        ]);

        LaneActivity::record(
            $this->laneId,
            'lane.'.$status,
            match ($status) {
                'clean' => $control ? 'The control passed on this runtime: structural pass. A semantic verdict does not apply to a hand-authored reference.' : 'Both verdicts passed.',
                'unjudged' => 'Not judged: a verdict could not be reached from the evidence. Structural '.($outcomes[0] ?? '?').', semantic '.($outcomes[1] ?? '?').'.',
                default => 'Not clean: structural '.($outcomes[0] ?? '?').', semantic '.($outcomes[1] ?? '?').'.',
            },
            null,
            match ($status) {
                'clean' => 'good',
                'unjudged' => 'info',
                default => 'bad',
            },
        );
    }

    /**
     * `used`: every first-party package the lane exercised, with the commit that
     * was installed (App\Lab\Certify\UsedPackages). It is what a lab-run
     * certificate is matched against, and what makes a benchmark's coverage
     * derived rather than declared. A lane whose build produced a whole project
     * (`project_dir` in its report) adds what that project's lockfiles and
     * imports used.
     *
     * Never allowed to break the lane: a derivation that throws records why
     * (`{"error": ...}`), and certification then falls back to the stack's own
     * named packages.
     *
     * @param  array<string,mixed>  $stack
     * @param  array<string,mixed>  $summary
     * @return list<array<string,mixed>>|array{error:string}
     */
    private function used(array $stack, array $summary): array
    {
        try {
            if (($stack['instrument'] ?? null) === LaravelHostRunner::KIND && (($summary['package'] ?? null) === TeachersAidChecks::REPO
                || ($stack['reference'] ?? null) === TeachersAidChecks::REFERENCE)) {
                return TeachersAidUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === LaravelHostRunner::KIND && (($summary['package'] ?? null) === FmsHttpChecks::REPO
                || ($stack['reference'] ?? null) === FmsHttpRunner::REFERENCE)) {
                return FmsHttpUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === CoworkRunner::KIND) {
                SocketCandidates::verifyReceipt($summary, $stack);
            }
            if (($stack['instrument'] ?? null) === TradingCoreRunner::KIND) {
                return TradingCoreUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === FlowMcpRunner::KIND) {
                return FlowMcpUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === CatalogRunner::KIND) {
                return CatalogUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === FeaturesRunner::KIND) {
                return FeaturesUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === PdfRunner::KIND) {
                return PdfUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === ChatRunner::KIND) {
                return ChatUsage::collect($summary);
            }
            if (isset(CatalogHttpRunner::REFERENCES[$stack['instrument'] ?? ''])) {
                return CatalogHttpUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === TuiRunner::KIND) {
                return TuiUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === AudioRunner::KIND) {
                return AudioUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === PwaRunner::KIND) {
                return PwaUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === ScreensTemplateRunner::KIND) {
                return ScreensTemplateRunner::used($summary);
            }
            if (($stack['instrument'] ?? null) === CodeEditorRunner::KIND) {
                return CodeEditorUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === NativeRunner::KIND) {
                return NativeUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === DevtoolsRunner::KIND) {
                return DevtoolsUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === CollectorRunner::KIND) {
                return CollectorUsage::collect($summary);
            }
            if (($stack['instrument'] ?? null) === ChartMailRunner::KIND) {
                return ($summary['structural']['outcome'] ?? null) === 'pass' ? ChartMailUsage::collect($summary) : [];
            }
            if (($stack['instrument'] ?? null) === HashChainRunner::KIND) {
                if (($summary['structural']['outcome'] ?? null) !== 'pass') {
                    return [];
                }
                if (! is_string($summary['project_dir'] ?? null) || ! is_string($summary['run_dir'] ?? null) || ! is_int($summary['driver_exit'] ?? null)) {
                    throw new RuntimeException('The hash-chain lane has no complete selected-candidate database receipt.');
                }

                return HashChainUsage::collect($summary['project_dir'], $summary['run_dir'], $summary['driver_exit']);
            }
            if (in_array($stack['instrument'] ?? null, TerminalRunner::KINDS, true)) {
                if (($summary['structural']['outcome'] ?? null) !== 'pass') {
                    return [];
                }
                if (! is_array($summary['terminal_fixture'] ?? null) || ! is_array($summary['terminal_receipt'] ?? null)
                    || ! is_array($summary['terminal_parser_limits'] ?? null)
                    || ! is_int($summary['driver_exit'] ?? null) || ! is_string($summary['run_dir'] ?? null)) {
                    throw new RuntimeException('The terminal lane has no complete captured selected-byte execution receipt.');
                }

                return TerminalUsage::collect($summary['terminal_fixture'], $summary['terminal_receipt'], $summary['driver_exit'], $summary['run_dir'],
                    $summary['terminal_parser_limits']);
            }
            $lane = DB::table('lab_lanes')->find($this->laneId);
            $run = DB::table('lab_runs')->find($lane->run_id);
            $used = ($stack['instrument'] ?? null) === HeuristicsRunner::KIND ? []
                : UsedPackages::forLane((string) $run->lab, (string) $lane->runtime, (string) $lane->builder, (string) ($run->review_policy ?? 'model'), $stack);
            if ($run->lab === 'flow' && $lane->runtime === 'rust') {
                $selectedJson = RustJsonHost::selected();
                if ($selectedJson === null && isset($summary['engine_identity']['json'])) {
                    throw new RuntimeException('The Rust JSON selection was removed before its usage could be persisted.');
                }
                if ($selectedJson !== null) {
                    RustJsonHost::existing($selectedJson);
                    $json = RustJsonHost::verifyIdentity($selectedJson, (array) ($summary['engine_identity']['json'] ?? []));
                    $used = [...array_values(array_filter($used, static fn (array $entry): bool => ($entry['repo'] ?? null) !== 'fancy-json-rs')), $json];
                }
            }

            // A project's lockfiles count only where the run measured the code
            // LOADING (`loaded`, from coverage); never the lockfile closure.
            $project = $summary['project_dir'] ?? null;
            if (is_string($project) && is_dir($project)) {
                $projectUsed = UsedPackages::fromProject($project, is_array($summary['loaded'] ?? null) ? $summary['loaded'] : null);
                if (($stack['instrument'] ?? null) === 'template') {
                    ExpressionCandidate::verifyReceipt($summary, $projectUsed, ($stack['reference'] ?? null) === TemplateBuilderRunner::REFERENCE);
                }
                if (($stack['instrument'] ?? null) === LaravelHostRunner::KIND) {
                    CoursesFinePrintCandidate::verifyReceipt($summary, $projectUsed);
                    if (($summary['package'] ?? null) === 'laravel-courses') {
                        CoursesCandidates::verifyReceipt($summary, $projectUsed);
                    }
                    AuditLogCandidate::verifyReceipt($summary, $projectUsed);
                }
                if (($stack['instrument'] ?? null) === 'advisor') {
                    $credit = AdvisorProvenance::assertReceipt($project, $summary['candidate_provenance'] ?? [], $projectUsed,
                        $summary['candidate_provenance_shutdown'] ?? []);
                    $projectUsed = $credit['used'];
                }
                if (($stack['instrument'] ?? null) === AgentChatRunner::KIND) {
                    $projectUsed = AgentChatGraphProvenance::verifyReceipt($summary, $projectUsed);
                }
                $used = [...$used, ...$projectUsed];
            }

            // A sidecar lane's other processes: what the Python one reported
            // importing, and what the Node one's coverage showed executing.
            if (is_array($summary['loaded_python'] ?? null)) {
                $used = [...$used, ...UsedPackages::fromPythonReport($summary['loaded_python'])];
            }
            $selfCreditingNpm = in_array($stack['instrument'] ?? null, self::SELF_CREDITING_NPM, true);
            if (is_array($summary['loaded_npm'] ?? null) && $summary['loaded_npm'] !== []) {
                if ($selfCreditingNpm) {
                    if (! is_array($summary['used_packages'] ?? null)) {
                        throw new RuntimeException('The fixture did not provide its measured npm provenance; shared-module fallback refused.');
                    }
                } else {
                    $used = [...$used, ...UsedPackages::fromLabNpm(base_path(), $summary['loaded_npm'], app(CandidateInstaller::class)->state())];
                }
            }

            // A cli lane credits the CLI it RAN, from its own fixture project
            // (App\Lab\Cli\CliRunner::credit); `fancy-cli` is unscoped, so the
            // @particle-academy filter in fromLabNpm would drop it.
            if (($stack['instrument'] ?? null) === CliRunner::KIND && is_array($summary['used_packages'] ?? null)) {
                $used = [...$used, ...array_values(array_filter($summary['used_packages'], static fn (mixed $u): bool => is_array($u) && ($u['ecosystem'] ?? null) === 'npm'))];
            }

            // A passkeys lane credits its npm packages itself, from its own
            // fixture project's lockfile (App\Lab\Passkeys\PasskeysRunner).
            // A cowork lane does the same from its fixture (App\Lab\Cowork\CoworkRunner).
            // An agent-chat lane too (App\Lab\AgentChat\AgentChatRunner), and a
            // sign lane, for fancy-sign-ui (App\Lab\Sign\SignRunner).
            if ($selfCreditingNpm && is_array($summary['used_packages'] ?? null)) {
                $used = [...$used, ...array_values(array_filter($summary['used_packages'], static fn (mixed $u): bool => is_array($u) && ($u['ecosystem'] ?? null) === 'npm'))];
            }

            $byKey = [];
            foreach ($used as $entry) {
                $byKey[$entry['ecosystem'].':'.$entry['name']] ??= $entry;
            }
            ksort($byKey);

            return array_values($byKey);
        } catch (Throwable $e) {
            return ['error' => $e::class.': '.$e->getMessage()];
        }
    }

    private function markFailed(string $message): void
    {
        DB::table('lab_lanes')->where('id', $this->laneId)->update([
            'status' => 'failed',
            'error' => $message,
            'finished_at' => now(),
            'updated_at' => now(),
        ]);

        LaneActivity::record($this->laneId, 'lane.error', $message, null, 'bad');
    }
}
