<?php

declare(strict_types=1);

namespace App\Lab\ScreensTemplate;

use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\RunLog;
use App\Lab\Template\ExpressionCandidate;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class ScreensTemplateRunner
{
    public const KIND = 'screens-template';

    public const REFERENCE = 'screens-template-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The saved-screen runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php'
            || $lane->builder !== 'reference' || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid saved-screen reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $fixture = (new ScreensTemplateFixture)->prepare($directory.'/fixture');
            $capture = $this->execute($fixture, $directory);
            $judged = ScreensTemplateChecks::evaluate($capture['result'], $capture['exit']);
            $summary = ['screens_template_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = self::used($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('Both template runtimes filled the saved screen and the real kit rendered text, markdown and a labeled chart gap.')
                : Verdict::fail('Saved-screen consumer checks failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The saved-screen instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(array $fixture, string $directory): array
    {
        File::ensureDirectoryExists($directory);
        if (file_exists($directory.'/screens-template-result.json')) {
            throw new RuntimeException('Existing saved-screen capture evidence is preserved.');
        }
        $job = ['fixture' => $fixture, 'playwright' => (string) config('lab.kit_site.playwright'), 'saved' => $directory.'/saved.json'];
        foreach (['ready_timeout', 'timeout', 'width', 'height', 'max_console_entries', 'path_samples'] as $key) {
            $job[$key] = (int) config('lab.screens_template.'.$key);
            if ($job[$key] < 1) {
                throw new RuntimeException('Invalid saved-screen driver bound: '.$key);
            }
        }
        if ($job['path_samples'] < 2) {
            throw new RuntimeException('Saved-screen path samples must include both endpoints.');
        }
        if (config('lab.kit_site.executable')) {
            $job['executablePath'] = (string) config('lab.kit_site.executable');
        }
        File::copy(base_path('lanes/screens-template/saved.json'), $job['saved']);
        File::put($directory.'/screens-template-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $php = new Process([(string) config('lab.kit_site.php'), base_path('lanes/screens-template/fill.php'), $directory.'/screens-template-job.json', $directory.'/php-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, $job['timeout']);
        $php->run();
        File::put($directory.'/php-driver.log', 'exit '.var_export($php->getExitCode(), true)."\n".$php->getOutput().$php->getErrorOutput());
        if (! $php->isSuccessful()) {
            throw new RuntimeException('The PHP saved-screen fill did not finish; see php-driver.log.');
        }
        $node = new Process([(string) config('lab.lanes.node'), base_path('lanes/screens-template/driver.mjs'), $directory.'/screens-template-job.json', $directory.'/screens-template-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, $job['timeout']);
        $node->run();
        File::put($directory.'/browser-driver.log', 'exit '.var_export($node->getExitCode(), true)."\n".$node->getOutput().$node->getErrorOutput());
        $result = is_file($directory.'/screens-template-result.json') ? json_decode(File::get($directory.'/screens-template-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The saved-screen driver wrote no result; see browser-driver.log.');
        }

        return ['result' => $result, 'exit' => $node->getExitCode() ?? -1];
    }

    public static function used(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $directory = $summary['run_dir'] ?? null;
        $fixture = $summary['screens_template_fixture'] ?? null;
        if (! is_string($directory) || ! is_array($fixture) || ! is_file($directory.'/screens-template-result.json')) {
            throw new RuntimeException('Saved-screen usage needs its original finite receipts.');
        }
        ScreensTemplateFixture::verify($fixture);
        $result = json_decode(File::get($directory.'/screens-template-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (ScreensTemplateChecks::evaluate($result, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            return [];
        }
        foreach (['php' => '/php/vendor/particle-academy/fancy-template/php/src/Template.php', 'node' => '/source/dist/index.js'] as $runtime => $relative) {
            $file = $fixture['dir'].$relative;
            $loaded = $result[$runtime]['loaded'] ?? [];
            if (realpath((string) ($loaded['file'] ?? '')) !== realpath($file) || ($loaded['sha256'] ?? null) !== hash_file('sha256', $file)) {
                throw new RuntimeException('The '.$runtime.' fill did not load the selected template runtime.');
            }
        }
        $candidate = $fixture['candidate'];

        $used = [['repo' => 'fancy-template', 'name' => 'particle-academy/fancy-template', 'ecosystem' => 'packagist', 'version' => $candidate['version'], 'reference' => $candidate['commit']],
            ['repo' => 'fancy-template', 'name' => '@particle-academy/fancy-template', 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
        if (($expression = $fixture['expression'] ?? null) !== null) {
            $file = $fixture['dir'].'/php/vendor/particle-academy/fancy-expr/php/src/Expr.php';
            $php = $result['php']['expression'] ?? [];
            if (realpath((string) ($php['file'] ?? '')) !== realpath($file) || ($php['sha256'] ?? null) !== hash_file('sha256', $file)) {
                throw new RuntimeException('The PHP fill did not load the selected fancy-expr runtime.');
            }
            $node = $result['node']['expression'] ?? [];
            if (! is_array($node) || $node === []) {
                throw new RuntimeException('The Node fill did not execute selected fancy-expr code.');
            }
            $root = realpath($fixture['dir'].'/source/node_modules/'.ExpressionCandidate::NPM);
            foreach ($node as $hit) {
                $actual = realpath((string) ($hit['file'] ?? ''));
                if ($root === false || $actual === false || ! str_starts_with($actual, $root.DIRECTORY_SEPARATOR)
                    || ($hit['sha256'] ?? null) !== hash_file('sha256', $actual) || ! is_array($hit['functions'] ?? null) || $hit['functions'] === []) {
                    throw new RuntimeException('The Node fill executed a different fancy-expr runtime.');
                }
            }
            foreach (['packagist' => ExpressionCandidate::COMPOSER, 'npm' => ExpressionCandidate::NPM] as $ecosystem => $name) {
                $used[] = ['repo' => ExpressionCandidate::REPO, 'name' => $name, 'ecosystem' => $ecosystem,
                    'version' => $expression['version'], 'reference' => $expression['commit']];
            }
        }

        return $used;
    }
}
