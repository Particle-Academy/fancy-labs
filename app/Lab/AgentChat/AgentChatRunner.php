<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\SharedNpmCandidates;
use App\Lab\Certify\SharedNpmPackages;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\BrowserLabel;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\KitSite\LoadedClasses;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * One lane of the `agent-chat` benchmark: a person and a scripted agent share
 * one chat surface, in a real headless browser, over a real Laravel host.
 *
 * 1. The host (AgentChatHost): the starter kit plus the fancy-chat-php
 *    candidate (Prism Harness comes with it) and prism-graph, migrated into a fresh
 *    SQLite database per run.
 * 2. The fixture (AgentChatFixture): the browser app built from the
 *    fancy-chat-ui and fancy-chat-js candidates.
 * 3. The driver (lanes/agent-chat/driver.mjs) starts the host under `php -S`
 *    (lanes/agent-chat/laravel-router.php) and a queue worker
 *    (lanes/agent-chat/worker.php), both binding the host side the packages
 *    leave to a consumer (lanes/agent-chat/lab-host.php): the actor and access
 *    resolvers, the scripted agent, the undo hooks, the knowledge bridge and
 *    the listeners that write chat-events.log. Then it runs every scenario.
 * 4. AgentChatChecks judges; what the run used is what LOADED: the host's PHP
 *    class log (both processes), and the browser's V8 coverage mapped through
 *    the bundle's source maps.
 *
 * Zero paid: no model is called. The agent is a scripted Harness session; the
 * host's environment carries no provider key (KitProcessEnv clears every
 * variable outside its short whitelist), the host blanks Prism's provider
 * keys in its configuration, and it refuses to boot if one is set
 * (lanes/agent-chat/lab-host.php).
 */
class AgentChatRunner
{
    public const REFERENCE = 'agent-chat-v1';

    public const KIND = 'agent-chat';

    /** Every file a lane writes into its run directory (screenshots and gates aside). */
    public const FILES = [
        'agent-chat-job.json', 'agent-chat-result.json', 'chat-events.log', 'driver.log', 'classes.log', 'migrate.log',
        'host.sqlite', 'knowledge.sqlite', 'server.log', 'worker.log', 'storage/logs/laravel.log',
        'graph-execution.ndjson',
    ];

    /** The repos a run must load, or it measured nothing about them. */
    public const MUST_LOAD = ['fancy-chat-php', 'fancy-chat-js', 'fancy-chat-ui'];

    public function __construct(private readonly ?AgentChatHost $host = null, private readonly ?AgentChatFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = AgentChatBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php', 'backend' => $brief['backend'],
            'browser' => BrowserLabel::current()];
        $detail = ['brief' => $brief['slug'], 'backend' => $brief['backend']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The agent-chat runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the agent-chat benchmark runs only its zero-paid scripted browser and scripted agent (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: an agent-chat lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $log?->append('agent-chat.fixture', ['message' => 'Preparing the fixture project']);
            $fixture = ($this->fixture ?? new AgentChatFixture)->ensure(fn (string $m) => $log?->append('agent-chat.fixture', ['message' => $m]));
            $log?->append('agent-chat.host', ['message' => 'Preparing the Laravel host']);
            $host = ($this->host ?? new AgentChatHost)->ensure(fn (string $m) => $log?->append('agent-chat.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The agent-chat fixture or host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $fixtureDir = (string) $fixture['dir'];
        $hostDir = (string) $host['dir'];
        $graph = $host['graph_candidate'] ?? null;
        $stack += ['fixture' => $fixture['key'], 'host' => $host['key'], 'starter' => $host['starter_commit']];
        $detail += ['project_dir' => $hostDir,
            'fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidates' => $fixture['candidates'], 'react_fancy' => $fixture['react_fancy'] ?? null],
            'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']]];
        if ($graph !== null) {
            $detail += ['graph_candidate' => AgentChatGraphCandidate::fingerprint($graph), 'graph_lock_difference' => $host['graph_lock_difference']];
        }

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        foreach (['storage/app', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'screenshots', 'gates'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['chat-events.log', 'classes.log', 'host.sqlite'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];

        $driver = ['scenarios' => [], 'errors' => []];
        try {
            $env = $this->env($runDir, $hostDir, $graph !== null);
            $this->migrate($hostDir, $env, $runDir);
            $t = microtime(true);
            $driver = $this->drive($runDir, $this->job($runDir, $fixtureDir, $hostDir, $env));
            $timing['drive_s'] = round(microtime(true) - $t, 1);
        } catch (Throwable $e) {
            $driver['errors'][] = $e::class.': '.$e->getMessage();
        }

        // ---- judge
        $events = [];
        foreach (preg_split('/\R/', (string) @file_get_contents($runDir.'/chat-events.log')) ?: [] as $line) {
            $decoded = trim($line) === '' ? null : json_decode($line, true);
            if (is_array($decoded)) {
                $events[] = $decoded;
            }
        }
        $judged = AgentChatChecks::evaluate($driver, $events);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used
        $browser = array_values(array_map('strval', (array) ($driver['coverage']['packages'] ?? [])));
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        try {
            $used = [
                ...UsedPackages::projectUsage($hostDir, $php['loaded'])['used'],
                ...$this->npmUsed($fixtureDir, $browser, $fixture['react_fancy_candidate'] ?? null, $fixture['shared_npm_candidates'] ?? []),
            ];
            if ($graph !== null) {
                AgentChatGraphCandidate::assertCurrent($graph);
                $detail['graph_provenance'] = AgentChatGraphProvenance::execution($hostDir, $runDir.'/graph-execution.ndjson', $graph,
                    (array) config('lab.agent_chat.graph_execution'));
                $used = AgentChatGraphProvenance::verifyReceipt($detail + ['run_dir' => $runDir], $used);
            }
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        foreach (self::MUST_LOAD as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed in a real browser over Laravel with a scripted Harness agent: streamed a turn in order with inline tool output, replayed it across a disconnect from the last seq, kept every decision human-only (approval, question, undo), opened, reverted and committed undo windows once each, retried a failed turn with its original input, settled a length finish as failed, held approvals until the park and resumed on an early decision, kept a collapsed timeline's failure visible, fired ChatTurnSettled once per turn, rendered agent markup safely, and served the knowledge explorer as scoped g282.1 listings while refusing an unknown version.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED. The
            // npm ones are credited here (from the fixture's lockfile).
            'loaded' => $php['loaded'],
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'browser' => $driver['coverage'] ?? null, 'used' => $used],
            'used_packages' => $used,
            'browser_version' => $driver['browser'] ?? null,
            'steps' => $steps,
            'failures' => $failures,
            'timing' => $timing + (array) ($driver['timing'] ?? []),
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack, self::KIND);
    }

    /**
     * The host's environment for this run. `false` values CLEAR an inherited
     * variable (KitProcessEnv), so neither the shell's database nor any provider
     * key can reach the host.
     *
     * @return array<string,string|false>
     */
    private function env(string $runDir, string $hostDir, bool $selectedGraph = false): array
    {
        $graph = $selectedGraph ? ['AC_GRAPH_EXECUTION' => $runDir.'/graph-execution.ndjson',
            'AC_GRAPH_OBSERVER' => app_path('Lab/AgentChat/GraphExecutionStatement.php'),
            'AC_GRAPH_BYTES' => (string) config('lab.agent_chat.graph_execution.bytes'),
            'AC_GRAPH_EVENTS' => (string) config('lab.agent_chat.graph_execution.events'),
            'AC_GRAPH_TRACE_DEPTH' => (string) config('lab.agent_chat.graph_execution.trace_depth')]
            : array_fill_keys(['AC_GRAPH_EXECUTION', 'AC_GRAPH_OBSERVER', 'AC_GRAPH_BYTES', 'AC_GRAPH_EVENTS', 'AC_GRAPH_TRACE_DEPTH'], false);

        return KitProcessEnv::make($runDir.'/host.sqlite', $graph + [
            'LARAVEL_STORAGE_PATH' => $runDir.'/storage', 'APP_DEBUG' => 'true', 'LOG_STACK' => 'single',
            'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'database',
            'AC_EVENTS' => $runDir.'/chat-events.log', 'AC_GATES' => $runDir.'/gates', 'AC_KNOWLEDGE_DB' => $runDir.'/knowledge.sqlite',
            'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
        ]);
    }

    /** @param array<string,string|false> $env */
    private function migrate(string $hostDir, array $env, string $runDir): void
    {
        $migrate = new Process([(string) config('lab.kit_site.php'), 'artisan', 'migrate', '--force', '--no-interaction'], $hostDir, $env, null, 300);
        $migrate->run();
        File::put($runDir.'/migrate.log', 'exit '.var_export($migrate->getExitCode(), true)."\n".$migrate->getOutput().$migrate->getErrorOutput());
        if (! $migrate->isSuccessful()) {
            throw new RuntimeException('Migrating the host database failed: '.substr($migrate->getErrorOutput().$migrate->getOutput(), -1000));
        }
    }

    /**
     * @param  array<string,string|false>  $env
     * @return array<string,mixed> the driver's job
     */
    private function job(string $runDir, string $fixtureDir, string $hostDir, array $env): array
    {
        $php = (string) config('lab.kit_site.php');
        $prepend = '-d auto_prepend_file='.resource_path('kit-site/record-classes.php');

        return [
            'playwright' => (string) config('lab.kit_site.playwright'),
            ...((string) config('lab.kit_site.channel') !== '' ? ['channel' => (string) config('lab.kit_site.channel')] : []),
            ...(config('lab.kit_site.executable') ? ['executablePath' => (string) config('lab.kit_site.executable')] : []),
            'dist' => $fixtureDir.'/dist',
            'out' => $runDir,
            'host_dir' => $hostDir,
            'gates' => $runDir.'/gates',
            'events' => $runDir.'/chat-events.log',
            // The driver spawns with these on top of its own environment; the
            // cleared names are listed so it can drop them (JSON has no `false`).
            'env' => array_filter($env, static fn ($v): bool => $v !== false),
            'clear_env' => array_keys(array_filter($env, static fn ($v): bool => $v === false)),
            'server' => [$php, ...explode(' ', $prepend, 2), '-S', '127.0.0.1:{port}', base_path('lanes/agent-chat/laravel-router.php')],
            'worker' => [$php, ...explode(' ', $prepend, 2), base_path('lanes/agent-chat/worker.php')],
            'human' => AgentChatChecks::HUMAN,
            'tool_output' => AgentChatChecks::TOOL_OUTPUT,
            'failure_text' => AgentChatChecks::FAILURE_TEXT,
            'unknown_version' => AgentChatChecks::UNKNOWN_VERSION,
            'timeout_ms' => (int) config('lab.agent_chat.timeout') * 1000,
        ];
    }

    /**
     * npm packages that ran, credited from whichever tree holds them: the
     * fixture's (the candidates, checked against their packed integrity, and
     * react-fancy at its pin) or the lab's own (React).
     *
     * @param  list<string>  $names
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    private function npmUsed(string $fixtureDir, array $names, ?array $peer = null, array $cores = []): array
    {
        $lock = json_decode((string) @file_get_contents($fixtureDir.'/package-lock.json'), true)['packages'] ?? [];
        $inFixture = [];
        $inLab = [];
        foreach (array_unique($names) as $name) {
            isset($lock['node_modules/'.$name]) ? $inFixture[] = $name : $inLab[] = $name;
        }
        $candidates = app(CandidateInstaller::class)->state();

        return [
            ...SharedNpmCandidates::usage($fixtureDir, $inFixture, $candidates, $cores, $peer),
            ...UsedPackages::fromLabNpm(base_path(), $inLab, array_diff_key($candidates, SharedNpmPackages::NAMES)),
        ];
    }

    /** @param array<string,mixed> $job
     * @return array<string,mixed> */
    private function drive(string $runDir, array $job): array
    {
        File::put($runDir.'/agent-chat-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/agent-chat/driver.mjs'), $runDir.'/agent-chat-job.json', $runDir.'/agent-chat-result.json'],
            base_path(), null, null, (int) config('lab.agent_chat.timeout'));
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/agent-chat-result.json') ? json_decode((string) file_get_contents($runDir.'/agent-chat-result.json'), true) : null;
        if (! is_array($result)) {
            return ['scenarios' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
