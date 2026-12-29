<?php

declare(strict_types=1);

namespace App\Lab\ChartMail;

use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use LabChartMail\Cases;
use LabChartMail\Provenance;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class ChartMailRunner
{
    public const KIND = 'chart-mail';

    public const REFERENCE = 'chart-image-mail-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId || $test->kind !== self::KIND
            || $test->slug !== ChartMailBrief::SLUG || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: chart mail runs only its own zero-paid PHP reference with --review-policy=checks.'), $detail, $stack, self::KIND);
        }
        $dir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $host = (new ChartMailHost)->ensure(fn (string $message) => $log?->append('chart-mail.host', ['message' => $message]));
            $capture = $this->capture($host, $dir);
            $judged = ChartMailChecks::evaluate($dir, $capture['result'], $capture['exit']);
            $detail += ['project_dir' => $host['dir'], 'run_dir' => $dir, 'host' => $host['key'], 'driver_exit' => $capture['exit'],
                'steps' => $judged['steps'], 'failures' => $judged['failures']];
            if ($judged['failures'] !== []) {
                return new KitSiteReport($test, Verdict::fail('Queued chart mail failed its independent checks.', array_column($judged['failures'], 'detail')), $detail, $stack, self::KIND);
            }
            $detail['used_packages'] = ChartMailUsage::collect($detail);
            $detail['version_floor_review'] = ChartMailHost::floorReview($detail['used_packages']);

            return new KitSiteReport($test, Verdict::pass('Queued inline chart PNGs, missing-data gaps, numeric fallbacks and refusals passed.'), $detail, $stack, self::KIND);
        } catch (Throwable $error) {
            return new KitSiteReport($test, Verdict::fail('The chart-mail consumer failed.', [$error->getMessage()]), $detail + ['run_dir' => $dir], $stack, self::KIND);
        }
    }

    public function capture(array $host, string $dir): array
    {
        ChartMailHost::verify($host['dir']);
        require_once ChartMailHost::overlay().'/Cases.php';
        if (file_exists($dir)) {
            throw new RuntimeException('Existing chart-mail capture is preserved; use a fresh run directory.');
        }
        File::ensureDirectoryExists($dir.'/images');
        File::ensureDirectoryExists($dir.'/mail');
        $settings = (array) config('lab.chart_mail');
        foreach ($settings as $key => $value) {
            if (is_numeric($value) && (! is_finite((float) $value) || (float) $value <= 0)) {
                throw new RuntimeException('Invalid chart-mail configured bound: '.$key.'.');
            }
        }
        $nonce = bin2hex(random_bytes(24));
        File::put($dir.'/chart-mail-job.json', json_encode(['nonce' => $nonce, 'settings' => $settings], JSON_THROW_ON_ERROR));
        touch($dir.'/queue.sqlite');
        $env = KitProcessEnv::make($dir.'/queue.sqlite', ['CHART_MAIL_RUN' => $dir, 'APP_ENV' => 'testing', 'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);
        $exit = 0;
        $processes = [];
        foreach (['produce', 'work'] as $command) {
            $process = new Process([(string) config('lab.kit_site.php'), $host['dir'].'/app/command.php', $command], $host['dir'], $env, null, (float) $settings['timeout']);
            try {
                $process->start();
                $pid = $process->getPid();
                $process->wait();
                $code = $process->getExitCode() ?? -1;
            } catch (Throwable $error) {
                $code = -1;
                File::put($dir.'/chart-mail-error.txt', $error->getMessage());
            } finally {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
                File::put($dir.'/chart-mail-'.$command.'.log', $process->getOutput().$process->getErrorOutput());
            }
            $child = $code === 0 ? self::identity($process->getOutput(), $command, $nonce) : null;
            $processes[$command] = ['pid' => $child, 'launcher_pid' => $pid ?? null, 'exit' => $code];
            if ($code !== 0) {
                $exit = $code;
                break;
            }
        }
        $producer = is_file($dir.'/chart-mail-producer.json') ? Provenance::json($dir.'/chart-mail-producer.json') : [];
        $worker = is_file($dir.'/chart-mail-worker.json') ? Provenance::json($dir.'/chart-mail-worker.json') : [];
        $result = ['nonce' => $nonce, 'producer_pid' => $producer['pid'] ?? null, 'worker_pid' => $worker['pid'] ?? null,
            'queued' => $producer['queued'] ?? null, 'remaining' => $worker['remaining'] ?? null, 'failed_jobs' => $worker['failed_jobs'] ?? null, 'cases' => []];
        foreach (Cases::IDS as $id) {
            if (is_file($dir.'/case-'.$id.'.json')) {
                $result['cases'][$id] = json_decode(ChartMailChecks::read($dir.'/case-'.$id.'.json', $settings['max_artifact_bytes']), true, flags: JSON_THROW_ON_ERROR);
            }
        }
        File::put($dir.'/chart-mail-exit.json', json_encode(['exit' => $exit, 'processes' => $processes], JSON_THROW_ON_ERROR));
        File::put($dir.'/chart-mail-result.json', json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        ChartMailHost::verify($host['dir']);

        return ['result' => $result, 'exit' => $exit];
    }

    /** Symfony's Windows launcher can be a shell: bind the actual PHP child by its nonce handshake. */
    public static function identity(string $stdout, string $phase, string $nonce): int
    {
        $records = [];
        foreach (explode("\n", $stdout) as $line) {
            if (str_starts_with($line, '@chart-mail ')) {
                $records[] = json_decode(substr(trim($line), strlen('@chart-mail ')), true, flags: JSON_THROW_ON_ERROR);
            }
        }
        $record = $records[0] ?? [];
        if (count($records) !== 1 || ($record['phase'] ?? null) !== $phase || ($record['nonce'] ?? null) !== $nonce
            || ! is_int($record['pid'] ?? null) || $record['pid'] < 1) {
            throw new RuntimeException('Chart-mail PHP process identity is missing, duplicated or belongs to another run.');
        }

        return $record['pid'];
    }
}
