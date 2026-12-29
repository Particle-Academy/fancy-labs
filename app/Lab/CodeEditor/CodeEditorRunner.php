<?php

declare(strict_types=1);

namespace App\Lab\CodeEditor;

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

class CodeEditorRunner
{
    public const KIND = 'code-editor';

    public const REFERENCE = 'code-editor-browser-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The code-editor runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid code-editor reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = self::directory($laneId);
        try {
            $fixture = (new CodeEditorFixture)->prepare(rtrim((string) config('lab.code_editor.root'), '/\\').'/hosts/lane-'.$laneId.'/fixture');
            self::publishFixture($fixture, $directory);
            $capture = $this->execute($fixture, $directory);
            $judged = CodeEditorChecks::evaluate($capture['result'], $capture['exit']);
            $summary = ['code_editor_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = CodeEditorUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('Real key edits, undo/redo, visible caret and megabyte correctness passed in Chromium and WebKit.')
                : Verdict::fail('Editor browser controls failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used, 'not_tested' => $capture['result']['not_tested'] ?? [],
                ...self::observations($capture['result'])]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The editor instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public static function observations(array $capture): array
    {
        $browsers = $capture['browsers'] ?? [];

        return [
            'browser_timings_ms' => array_map(static fn (array $o): array => $o['large']['timings_ms'] ?? [], $browsers),
            'renderer_memory' => array_map(static fn (array $o): array => $o['renderer_memory'] ?? ['status' => 'not_recorded'], $browsers),
        ];
    }

    public const FIXTURE_RECEIPTS = ['index.html', 'main.jsx', 'vite.config.mjs', 'package.json', 'package-lock.json', 'install.log', 'build.log', 'dist/code-editor-modules.json'];

    public static function directory(int $laneId): string
    {
        return rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
    }

    public static function publishFixture(array $fixture, string $directory): void
    {
        foreach (self::FIXTURE_RECEIPTS as $relative) {
            $source = $fixture['dir'].'/'.$relative;
            if (! is_file($source) || is_link($source)) {
                throw new RuntimeException('The editor consumer is missing an original receipt: '.$relative);
            }
            $target = $directory.'/fixture/'.$relative;
            File::ensureDirectoryExists(dirname($target));
            File::copy($source, $target);
        }
    }

    public function execute(array $fixture, string $directory): array
    {
        if (($fixture['candidate'] ?? null) !== CodeEditorFixture::selected()
            || CodeEditorFixture::modules($fixture['dir'], $fixture['candidate']) !== ($fixture['modules'] ?? null)
            || CodeEditorFixture::bundles($fixture['dir']) !== ($fixture['bundles'] ?? null)) {
            throw new RuntimeException('Editor candidate bytes changed before the browser started.');
        }
        File::ensureDirectoryExists($directory);
        if (file_exists($directory.'/code-editor-result.json')) {
            throw new RuntimeException('Existing code-editor capture evidence is preserved.');
        }
        $job = ['nonce' => bin2hex(random_bytes(24)), 'driver_sha256' => hash_file('sha256', base_path('lanes/code-editor/driver.mjs')), 'fixture' => $fixture, 'playwright' => (string) config('lab.kit_site.playwright'), 'scenarios' => base_path('lanes/code-editor/scenarios.json')];
        foreach (['ready_timeout', 'width', 'height', 'max_console_entries', 'long_lines', 'gutter_viewport_height', 'max_gutter_rows', 'max_colour_nodes'] as $key) {
            $job[$key] = (int) config('lab.code_editor.'.$key);
            if ($job[$key] < 1) {
                throw new RuntimeException('Invalid code-editor driver bound: '.$key);
            }
        }

        File::put($directory.'/code-editor-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        File::put($directory.'/code-editor-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/code-editor/driver.mjs'), $directory.'/code-editor-job.json', $directory.'/code-editor-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.code_editor.timeout'));
        $pid = null;
        try {
            $process->start();
            $pid = $process->getPid();
            $process->wait();
        } finally {
            if ($process->isRunning()) {
                $process->stop(0);
            }
            File::put($directory.'/code-editor-exit.json', json_encode(['exit' => $process->getExitCode() ?? -1, 'pid' => $pid], JSON_THROW_ON_ERROR));
        }
        File::put($directory.'/code-editor-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $result = is_file($directory.'/code-editor-result.json') ? json_decode(File::get($directory.'/code-editor-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The code-editor driver wrote no result; see code-editor-driver.log.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
