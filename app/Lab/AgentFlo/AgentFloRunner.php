<?php

declare(strict_types=1);

namespace App\Lab\AgentFlo;

use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** One selected package in a real Laravel consumer, with no external model calls. */
class AgentFloRunner
{
    public const KIND = 'agent-flo';

    public const REFERENCE = 'agent-flo-v1';

    public const FILES = ['agent-flo-job.json', 'agent-flo-result.json', 'agent-flo-error.json', 'agent-flo-driver.log'];

    public function __construct(private readonly ?AgentFloHost $host = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The agent-flo runner needs its own lane.');
        }
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => $lane->builder, 'reference' => $lane->reference];
        $detail = ['brief' => $test->slug, 'cost_usd' => 0, 'external_model_calls' => 0, 'loaded' => [], 'used_packages' => []];
        $refuse = static fn (string $reason): KitSiteReport => new KitSiteReport($test, Verdict::unknown('Refused: '.$reason), $detail, $stack, self::KIND);
        if ($test->kind !== self::KIND || $test->slug !== AgentFloBriefs::SLUG || $lane->runtime !== 'php'
            || $lane->builder !== 'reference' || $lane->reference !== self::REFERENCE || $lane->model !== null
            || $run->review_policy !== 'checks') {
            return $refuse('agent-flo runs only its own zero-paid PHP reference with --review-policy=checks.');
        }
        try {
            $host = ($this->host ?? new AgentFloHost)->ensure(fn (string $text) => $log?->append('agent-flo.host', ['message' => $text]));
        } catch (KitHostBuildFailed $error) {
            return new KitSiteReport($test, Verdict::fail('The independent agent-flo consumer did not build.', [$error->getMessage()]),
                $detail + ['build_log' => $error->log], $stack, self::KIND);
        } catch (RuntimeException $error) {
            return $refuse($error->getMessage());
        }
        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $capture = $this->capture($host, $runDir);
            $judged = AgentFloChecks::evaluate($capture['matrix'], $host['candidate'], $capture['exit']);
            $used = $judged['failures'] === [] ? UsedPackages::fromProject($host['dir'], [AgentFloPackages::NAME]) : [];
            if ($judged['failures'] === [] && (count($used) !== 1 || $used[0]['repo'] !== AgentFloPackages::REPO
                || $used[0]['reference'] !== $host['candidate']['commit'])) {
                throw new RuntimeException('The verified native consumer did not credit the selected agent-flo commit.');
            }
        } catch (Throwable $error) {
            return new KitSiteReport($test, Verdict::fail('The agent-flo capture failed.', [$error->getMessage()]),
                $detail + ['run_dir' => $runDir, 'project_dir' => $host['dir']], $stack, self::KIND);
        }
        $structural = $judged['failures'] === []
            ? Verdict::pass('All 20 native controls passed over the memory and scoped SQLite consumers at the selected commit.')
            : Verdict::fail('The agent-flo native matrix failed.', array_map(static fn (array $failure): string => '['.$failure['backend'].':'.$failure['check'].'] '.$failure['detail'], $judged['failures']));
        $detail = array_replace($detail, ['run_dir' => $runDir, 'project_dir' => $host['dir'], 'host' => $host['key'],
            'loaded' => $used === [] ? [] : [AgentFloPackages::NAME], 'used_packages' => $used,
            'steps' => $judged['steps'], 'failures' => $judged['failures'], 'driver_exit' => $capture['exit'],
            'candidate_provenance' => array_map(static fn (array $backend): array => $backend['candidate'] ?? [], $capture['matrix']['captures'] ?? [])]);
        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);

        return new KitSiteReport($test, $structural, $detail, $stack + ['host' => $host['key']], self::KIND);
    }

    /** Preserve the native exit even if a child writes a plausible complete matrix. */
    public function capture(array $host, string $runDir): array
    {
        if (is_dir($runDir) && File::files($runDir) !== []) {
            throw new RuntimeException('Existing agent-flo capture evidence is preserved at '.$runDir.'.');
        }
        File::ensureDirectoryExists($runDir);
        $limits = [];
        foreach (['max_steps', 'max_responses', 'max_result_bytes', 'max_evidence_bytes', 'race_timeout', 'race_poll_ms', 'sqlite_busy_timeout_ms'] as $name) {
            $limits[$name] = (int) config('lab.agent_flo.'.$name);
            if ($limits[$name] < 1) {
                throw new RuntimeException('Invalid agent-flo driver bound: '.$name.'.');
            }
        }
        $job = ['host' => $host['dir'], 'candidate' => $host['candidate'], 'run_dir' => $runDir, 'limits' => $limits];
        File::put($runDir.'/agent-flo-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
        $process = new Process([(string) config('lab.kit_site.php'), $host['dir'].'/app/run-capture.php', $runDir.'/agent-flo-job.json'],
            $host['dir'], KitProcessEnv::make($runDir.'/unused.sqlite'), null, (float) config('lab.agent_flo.timeout'));
        $error = null;
        try {
            $process->run();
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
        $exit = $process->getExitCode() ?? -1;
        File::put($runDir.'/agent-flo-driver.log', $process->getOutput().$process->getErrorOutput()."\nexit ".$exit."\n".($error ?? ''));
        $file = $runDir.'/agent-flo-result.json';
        if (is_file($file) && filesize($file) > $limits['max_evidence_bytes']) {
            throw new RuntimeException('Agent-flo result exceeds the configured evidence bound.');
        }
        $matrix = is_file($file) ? json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR) : [];

        return ['matrix' => is_array($matrix) ? $matrix : [], 'exit' => $error === null ? $exit : -1];
    }
}
