<?php

declare(strict_types=1);

namespace App\Lab\Template;

use App\Lab\Certify\UsedPackages;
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
 * Runs a `template` lane: a quote with a page per pricing model rendered
 * through the candidate fancy-template and written by fine-print, in the
 * Composer host TemplateHost built, judged by TemplateChecks.
 *
 * Zero paid: no model, no browser. The candidate is credited at the commit
 * that ran, from the host's class log and lab-candidates.json.
 */
class TemplateRunner
{
    public const REFERENCE = 'template-v1';

    public const KIND = 'template';

    public const FILES = ['template-job.json', 'template-result.json', 'driver.log', 'classes.log'];

    public const MUST_LOAD = ['fancy-template'];

    public function __construct(private readonly ?TemplateHost $host = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = TemplateBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php'];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The template runner needs its own lane.');
        }
        // The builder benchmark (template-builder-v1) is the same kind with its own runner.
        if ($lane->builder === 'reference' && $lane->reference === TemplateBuilderRunner::REFERENCE) {
            return app(TemplateBuilderRunner::class)->run($laneId, $test, $log);
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the template benchmark runs only its zero-paid scripted quote (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a template lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $expression = ExpressionCandidate::selected();
            $log?->append('template.host', ['message' => 'Preparing the Composer host']);
            $host = ($this->host ?? new TemplateHost)->ensure(fn (string $m) => $log?->append('template.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The template host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $hostDir = (string) $host['dir'];
        $stack += ['host' => $host['key']];
        $detail += ['project_dir' => $hostDir,
            'host' => ['key' => $host['key'], 'fine_print' => $host['fine_print'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir);
        File::put($runDir.'/classes.log', '');
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];

        $t = microtime(true);
        try {
            $driver = $this->drive($runDir, $hostDir);
        } catch (Throwable $e) {
            $driver = ['observations' => [], 'errors' => [$e::class.': '.$e->getMessage()]];
        }
        $timing['php_s'] = round(microtime(true) - $t, 1);

        $judged = TemplateChecks::evaluate($driver);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, at the commit that ran
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $used = [];
        try {
            $used = UsedPackages::projectUsage($hostDir, $php['loaded'])['used'];
        } catch (RuntimeException $e) {
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        foreach (self::MUST_LOAD as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }
        if ($expression !== null) {
            try {
                ExpressionCandidate::verifyPhp($hostDir, $used, $expression);
            } catch (RuntimeException $error) {
                $used = array_values(array_filter($used, static fn (array $entry): bool => $entry['repo'] !== ExpressionCandidate::REPO));
                $failures[] = ['check' => 'candidate-identity', 'step' => null, 'detail' => $error->getMessage()];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed: a quote with a \$spread per pricing model and a builder's editor key inspected clean, rendered one page per model in order (a page break before every model but the first, a heading, a lines table from a nested \$each, a subtotal), with every amount written by the money filter, the editor key untouched and out of the output, its own size bound enforced, and fine-print validated, linted and wrote it as three pages.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'selected_expr' => ExpressionCandidate::fingerprint($expression),
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED.
            'loaded' => $php['loaded'],
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'used' => $used],
            'used_packages' => $used,
            'candidate_versions' => ['php' => isset($driver['version']) ? (string) $driver['version'] : null],
            'steps' => $steps,
            'failures' => $failures,
            'timing' => $timing,
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack, self::KIND);
    }

    /** @return array<string,mixed> */
    private function drive(string $runDir, string $hostDir): array
    {
        $env = KitProcessEnv::make($runDir.'/unused.sqlite', [
            'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
        ]);
        File::put($runDir.'/template-job.json', json_encode(['host_dir' => $hostDir], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'),
            base_path('lanes/template/quote.php'), $runDir.'/template-job.json', $runDir.'/template-result.json'], $hostDir, $env, null, (int) config('lab.template.timeout'));
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/template-result.json') ? json_decode((string) file_get_contents($runDir.'/template-result.json'), true) : null;
        if (! is_array($result)) {
            return ['observations' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
