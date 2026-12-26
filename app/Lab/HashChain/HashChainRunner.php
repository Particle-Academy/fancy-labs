<?php

declare(strict_types=1);

namespace App\Lab\HashChain;

use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use LabHashChain\PostgresDatabase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** One selected package in an independent PHP consumer, with no external model calls. */
class HashChainRunner
{
    public const KIND = 'hash-chain';

    public const REFERENCE = 'hash-chain-v1';

    public const FILES = ['hash-chain-job.json', 'hash-chain-result.json', 'hash-chain-postgres.json', 'hash-chain-error.json', 'hash-chain-driver.log'];

    public function __construct(private readonly ?HashChainHost $host = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The hash-chain runner needs its own lane.');
        }
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => $lane->builder, 'reference' => $lane->reference];
        $detail = ['brief' => $test->slug, 'cost_usd' => 0, 'external_model_calls' => 0, 'loaded' => [], 'used_packages' => []];
        $refuse = static fn (string $reason): KitSiteReport => new KitSiteReport($test, Verdict::unknown('Refused: '.$reason), $detail, $stack, self::KIND);
        if ($test->kind !== self::KIND || $test->slug !== HashChainBrief::SLUG || $lane->runtime !== 'php'
            || $lane->builder !== 'reference' || $lane->reference !== self::REFERENCE || $lane->model !== null
            || $run->review_policy !== 'checks') {
            return $refuse('hash-chain runs only its own zero-paid PHP reference with --review-policy=checks.');
        }
        try {
            $host = ($this->host ?? new HashChainHost)->ensure(fn (string $text) => $log?->append('hash-chain.host', ['message' => $text]));
        } catch (KitHostBuildFailed $error) {
            return new KitSiteReport($test, Verdict::fail('The independent hash-chain consumer did not build.', [$error->getMessage()]),
                $detail + ['build_log' => $error->log], $stack, self::KIND);
        } catch (RuntimeException $error) {
            return $refuse($error->getMessage());
        }
        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $capture = $this->capture($host, $runDir);
            $judged = HashChainChecks::evaluate($capture['matrix'], $host['candidate'], $capture['exit']);
            $used = $judged['failures'] === [] ? UsedPackages::fromProject($host['dir'], [HashChainPackages::NAME]) : [];
            if ($judged['failures'] === [] && (count($used) !== 1 || $used[0]['repo'] !== HashChainPackages::REPO
                || $used[0]['reference'] !== $host['candidate']['commit'])) {
                throw new RuntimeException('The verified native consumer did not credit the selected hash-chain commit.');
            }
        } catch (Throwable $error) {
            return new KitSiteReport($test, Verdict::fail('The hash-chain capture failed.', [$error->getMessage()]),
                $detail + ['run_dir' => $runDir, 'project_dir' => $host['dir']], $stack, self::KIND);
        }
        $structural = $judged['failures'] === []
            ? Verdict::pass('The selected package passed its isolated database, corruption, retained-anchor and type/refusal controls.')
            : Verdict::fail('The hash-chain native matrix failed.', array_map(static fn (array $failure): string => '['.$failure['backend'].':'.$failure['check'].'] '.$failure['detail'], $judged['failures']));
        $detail = array_replace($detail, ['run_dir' => $runDir, 'project_dir' => $host['dir'], 'host' => $host['key'],
            'loaded' => $used === [] ? [] : [HashChainPackages::NAME], 'used_packages' => $used,
            'steps' => $judged['steps'], 'failures' => $judged['failures'], 'driver_exit' => $capture['exit'],
            'candidate_provenance' => $host['candidate'], 'postgres' => $capture['matrix']['postgres'] ?? []]);
        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);

        return new KitSiteReport($test, $structural, $detail, $stack + ['host' => $host['key']], self::KIND);
    }

    /** Preserve the native exit even if a child writes a plausible complete matrix. */
    public function capture(array $host, string $runDir): array
    {
        if (is_dir($runDir) && File::files($runDir) !== []) {
            throw new RuntimeException('Existing hash-chain capture evidence is preserved at '.$runDir.'.');
        }
        File::ensureDirectoryExists($runDir);
        $limits = [];
        foreach (['max_result_bytes', 'max_evidence_bytes', 'process_timeout', 'poll_ms', 'sqlite_busy_timeout_ms', 'postgres_start_timeout', 'postgres_stop_timeout', 'connect_timeout', 'database_timeout_ms'] as $name) {
            $limits[$name] = (int) config('lab.hash_chain.'.$name);
            if ($limits[$name] < 1) {
                throw new RuntimeException('Invalid hash-chain driver bound: '.$name.'.');
            }
        }
        require_once HashChainHost::overlay().'/Command.php';
        require_once HashChainHost::overlay().'/Connection.php';
        require_once HashChainHost::overlay().'/PostgresDatabase.php';
        $postgres = PostgresDatabase::open($runDir, $limits, (string) config('lab.hash_chain.postgres_bin'), (array) config('lab.hash_chain.postgres_admin'));
        $process = null;
        $error = null;
        try {
            $job = ['host' => $host['dir'], 'candidate' => $host['candidate'], 'run_dir' => $runDir, 'limits' => $limits, 'postgres' => $postgres->info()];
            File::put($runDir.'/hash-chain-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
            $process = new Process([(string) config('lab.kit_site.php'), $host['dir'].'/app/run-capture.php', $runDir.'/hash-chain-job.json'],
                $host['dir'], KitProcessEnv::make($runDir.'/unused.sqlite'), json_encode($postgres->transport(), JSON_THROW_ON_ERROR), (float) config('lab.hash_chain.timeout'));
            try {
                $process->run();
            } catch (Throwable $failure) {
                $error = $failure->getMessage();
            }
        } finally {
            try {
                if ($process?->isRunning()) {
                    $process->stop(0);
                }
            } finally {
                $postgresInfo = $postgres->close();
                File::put($runDir.'/hash-chain-postgres.json', json_encode($postgresInfo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
            }
        }
        $exit = $process->getExitCode() ?? -1;
        File::put($runDir.'/hash-chain-driver.log', $process->getOutput().$process->getErrorOutput()."\nexit ".$exit."\n".($error ?? ''));
        $file = $runDir.'/hash-chain-result.json';
        if (is_file($file) && filesize($file) > $limits['max_evidence_bytes']) {
            throw new RuntimeException('Hash-chain result exceeds the configured evidence bound.');
        }
        $matrix = is_file($file) ? json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR) : [];
        if (is_array($matrix)) {
            $matrix['postgres'] = $postgresInfo;
            File::put($file, json_encode($matrix, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
        }

        return ['matrix' => is_array($matrix) ? $matrix : [], 'exit' => $error === null ? $exit : -1];
    }
}
