<?php

declare(strict_types=1);

namespace App\Lab\Terminal;

use App\Lab\Gc\SafePaths;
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

/** The PHP site-lane controller drives an isolated real Node consumer, with no model. */
class TerminalRunner
{
    public const KINDS = ['terminal-host', 'terminal-pty'];

    public const FILES = ['terminal-job.json', 'terminal-result.json', 'terminal-driver.log', 'host.log'];

    public function __construct(private readonly ?TerminalFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The terminal consumer needs its own lab lane.');
        }
        $kind = (string) $test->kind;
        $focus = TerminalPackages::focus($kind);
        $stack = ['instrument' => $kind, 'runtime' => 'php', 'consumer_runtime' => 'node', 'builder' => $lane->builder, 'reference' => $lane->reference];
        $detail = ['brief' => $test->slug, 'cost_usd' => 0, 'external_model_calls' => 0, 'loaded' => [], 'loaded_npm' => [], 'used_packages' => []];
        $refuse = static fn (string $reason): KitSiteReport => new KitSiteReport($test, Verdict::unknown('Refused: '.$reason), $detail, $stack, $kind);
        if ($focus === null || $test->slug !== $kind.'-v1' || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== $kind.'-v1' || $lane->model !== null || $run->review_policy !== 'checks') {
            return $refuse('The terminal consumer runs only its own zero-paid controller reference with --review-policy=checks.');
        }
        TerminalBriefs::find((string) $test->slug);
        try {
            $fixture = ($this->fixture ?? new TerminalFixture)->ensure($focus, [], fn (string $message) => $log?->append('terminal.fixture', ['message' => $message]));
        } catch (KitHostBuildFailed $error) {
            return new KitSiteReport($test, Verdict::fail('The isolated terminal fixture did not install.', [$error->getMessage()]),
                $detail + ['build_log' => $error->log], $stack, $kind);
        } catch (RuntimeException $error) {
            return $refuse($error->getMessage());
        }
        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $capture = $this->capture($fixture, $runDir);
            $parserLimits = $capture['parser_limits'] ?? TerminalPackages::DEFAULT_PARSER;
            $judged = TerminalChecks::evaluate($capture['report'], $fixture['selected'], $focus, $capture['exit'], $runDir, $parserLimits);
            $used = $judged['failures'] === [] ? TerminalUsage::collect($fixture, $capture['report'], $capture['exit'], $runDir, $parserLimits) : [];
        } catch (Throwable $error) {
            return new KitSiteReport($test, Verdict::fail('The terminal consumer capture failed.', [$error->getMessage()]),
                $detail + ['run_dir' => $runDir, 'project_dir' => $fixture['dir']], $stack, $kind);
        }
        $structural = $judged['failures'] === []
            ? Verdict::pass('All real terminal, selected-byte execution and owned-process cleanup checks passed.')
            : Verdict::fail('The terminal consumer failed its structural checks.', array_map(
                static fn (array $failure): string => '['.$failure['check'].'] '.$failure['detail'], $judged['failures']));
        $detail = array_replace($detail, ['run_dir' => $runDir, 'project_dir' => $fixture['dir'], 'driver_exit' => $capture['exit'],
            'terminal_fixture' => $fixture, 'terminal_receipt' => $capture['report'], 'used_packages' => $used,
            'terminal_parser_limits' => $parserLimits,
            'steps' => $judged['steps'], 'failures' => $judged['failures']]);
        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning]);

        return new KitSiteReport($test, $structural, $detail, $stack + ['fixture' => $fixture['key']], $kind);
    }

    /** A bounded finite process with a native exit and retained evidence, never a Genie service. */
    public function capture(array $fixture, string $runDir): array
    {
        (new TerminalFixture)->assertRetained($fixture);
        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs';
        File::ensureDirectoryExists($root);
        if (SafePaths::isLink($root) || ! preg_match('/^lane-[1-9][0-9]*$/D', basename($runDir))
            || strcasecmp(str_replace('\\', '/', (string) realpath(dirname($runDir))), str_replace('\\', '/', (string) realpath($root))) !== 0) {
            throw new RuntimeException('The terminal capture requires an owned lane directory under the configured run root.');
        }
        if (file_exists($runDir) || is_link($runDir)) {
            if (SafePaths::isLink($runDir) || array_diff(scandir($runDir) ?: [], ['.', '..']) !== []) {
                throw new RuntimeException('Existing terminal capture evidence is preserved at '.$runDir.'.');
            }
        }
        $settings = TerminalPackages::config();
        $limit = $settings['max_receipt_bytes'];
        $timeout = $settings['capture_timeout_seconds'];
        if ($limit < 1 || $timeout <= 0) {
            throw new RuntimeException('Terminal receipt bounds and capture timeout must be positive.');
        }
        File::ensureDirectoryExists($runDir.'/coverage');
        if ((new SafePaths($root))->contained($runDir) === null) {
            throw new RuntimeException('The terminal run directory leaves its configured root.');
        }
        $tag = 'flabs-'.bin2hex(random_bytes(8));
        $job = ['schema' => 'terminal-job-v1', 'focus' => $fixture['focus'], 'tag' => $tag,
            'run_dir' => realpath($runDir), 'project_dir' => $fixture['dir'], 'selected' => $fixture['selected'], 'limits' => TerminalPackages::limits()];
        File::put($runDir.'/.terminal-run.json', json_encode(['tag' => $tag, 'project_dir' => realpath($fixture['dir'])], JSON_THROW_ON_ERROR));
        File::put($runDir.'/terminal-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
        $environment = array_replace(KitProcessEnv::make(':memory:'), ['NODE_V8_COVERAGE' => $runDir.'/coverage']);
        $process = $this->process([(string) config('lab.lanes.node'), $fixture['dir'].'/driver/capture.mjs', $runDir.'/terminal-job.json'],
            $fixture['dir'], $environment, $timeout);
        $result = fopen($runDir.'/terminal-result.json', 'xb');
        $log = fopen($runDir.'/terminal-driver.log', 'xb');
        if ($result === false || $log === false) {
            throw new RuntimeException('Cannot create the private terminal receipt files.');
        }
        $bytes = 0;
        $error = null;
        try {
            $process->run(static function (string $type, string $buffer) use ($result, $log, $limit, &$bytes): void {
                $bytes += strlen($buffer);
                if ($bytes > $limit) {
                    throw new RuntimeException('Terminal child output exceeds the configured receipt bound.');
                }
                fwrite($type === Process::OUT ? $result : $log, $buffer);
            });
        } catch (Throwable $failure) {
            $error = $failure->getMessage();
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
            fclose($result);
            fclose($log);
        }
        $exit = $error === null ? ($process->getExitCode() ?? -1) : -1;
        $report = [];
        if ($error === null) {
            try {
                $report = json_decode(File::get($runDir.'/terminal-result.json'), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($report)) {
                    throw new RuntimeException('The terminal child wrote no complete JSON object.');
                }
            } catch (Throwable $failure) {
                $error = $failure->getMessage();
                $exit = -1;
                $report = [];
            }
        }
        File::append($runDir.'/terminal-driver.log', "\nexit ".$exit."\n".($error ?? ''));

        return ['report' => $report, 'exit' => $exit, 'parser_limits' => $job['limits']['parser']];
    }

    protected function process(array $command, string $cwd, array $environment, float $timeout): Process
    {
        return new Process($command, $cwd, $environment, null, $timeout);
    }
}
