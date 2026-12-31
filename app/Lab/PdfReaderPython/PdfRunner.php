<?php

declare(strict_types=1);

namespace App\Lab\PdfReaderPython;

use App\Lab\Certify\PythonCandidate;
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

class PdfRunner
{
    public const KIND = 'pdf-reader-python';

    public const REFERENCE = 'pdf-reader-python-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'python', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The PDF consumer needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid PDF reference is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $candidate = PythonCandidate::selected(PdfPackages::REPO, PdfPackages::NAME)
                ?? throw new RuntimeException('Install an exact fine-print-py candidate first.');
            $capture = $this->execute($candidate->python(), $directory);
            $judged = PdfChecks::evaluate($capture['result'], PdfUsage::oracle($directory), $capture['exit']);
            $summary = ['run_dir' => $directory, 'driver_exit' => $capture['exit'], 'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = PdfUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('All ten Python PDF upload checks passed on the selected candidate.')
                : Verdict::fail('The Python PDF upload consumer failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The Python PDF consumer did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(string $python, string $directory): array
    {
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing PDF run evidence is preserved.');
        }
        $timeout = (int) config('lab.pdf_reader_python.timeout');
        $bound = (int) config('lab.pdf_reader_python.max_file_bytes');
        if ($timeout < 1 || $bound < 1) {
            throw new RuntimeException('A positive process deadline and upload byte bound are required.');
        }
        $producer = rtrim((string) config('lab.pdf_reader_python.root'), '/\\').'/producers/'.hash('sha256', $directory);
        if (file_exists($producer) || is_link($producer)) {
            throw new RuntimeException('Existing PDF producer evidence is preserved.');
        }
        File::ensureDirectoryExists($directory);
        File::ensureDirectoryExists($producer);
        File::put($producer.'/composer.json', json_encode(['require' => ['particle-academy/fine-print' => (string) config('lab.pdf_reader_python.php_version')]], JSON_THROW_ON_ERROR));
        $this->process([(string) config('lab.pdf_reader_python.composer'), 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--no-scripts', '--no-progress'],
            $producer, $directory.'/pdf-reader-composer.log', $timeout);
        File::put($directory.'/pdf-reader-producer-job.json', json_encode(['autoload' => $producer.'/vendor/autoload.php', 'directory' => $directory], JSON_THROW_ON_ERROR));
        $this->process([(string) config('lab.pdf_reader_python.php'), base_path('lanes/pdf-reader-python/produce.php'), $directory.'/pdf-reader-producer-job.json'],
            base_path(), $directory.'/pdf-reader-producer.log', $timeout);
        $inputs = [];
        foreach (['plain', 'hidden', 'encrypted', 'damaged'] as $case) {
            $inputs[$case] = $directory.'/inputs/'.$case.'.pdf';
        }
        File::put($directory.'/pdf-reader-job.json', json_encode(['inputs' => $inputs, 'max_file_bytes' => $bound], JSON_THROW_ON_ERROR));
        $exit = $this->process([$python, '-I', '-B', base_path('lanes/pdf-reader-python/app.py'), $directory.'/pdf-reader-job.json', $directory.'/pdf-reader-result.json'],
            base_path(), $directory.'/pdf-reader-driver.log', $timeout, allowFailure: true);
        $result = is_file($directory.'/pdf-reader-result.json') ? json_decode(File::get($directory.'/pdf-reader-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The PDF consumer wrote no result; see pdf-reader-driver.log.');
        }

        return ['result' => $result, 'exit' => $exit];
    }

    private function process(array $command, string $cwd, string $log, int $timeout, bool $allowFailure = false): int
    {
        $process = new Process($command, $cwd, KitProcessEnv::make(dirname($log).'/unused.sqlite'), null, $timeout);
        try {
            $process->run();
        } finally {
            File::put($log, 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        }
        $exit = $process->getExitCode() ?? -1;
        if ($exit !== 0 && ! $allowFailure) {
            throw new RuntimeException('PDF fixture setup failed; see '.basename($log).'.');
        }

        return $exit;
    }
}
