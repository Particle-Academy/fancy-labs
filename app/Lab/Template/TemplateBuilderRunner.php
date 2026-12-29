<?php

declare(strict_types=1);

namespace App\Lab\Template;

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
 * Runs a `template` lane on the `template-builder-v1` reference: a person builds
 * a quote template from nothing in the @particle-academy/fancy-template-ui
 * candidate, in a headless browser, and the template it saves is rendered by the
 * fancy-template candidate (PHP) and written by fine-print, using its candidate
 * when one is installed.
 *
 * 1. TemplateHost: the Composer host (fancy-template candidate + fine-print);
 *    BuilderFixture: the browser app, built against the fancy-template-ui candidate.
 * 2. The driver (lanes/template-builder/driver.mjs) serves the app and proxies
 *    /preview, /pages and /verify to `php -S` running lanes/template-builder/router.php
 *    in the host, with the class recorder prepended.
 * 3. TemplateBuilderChecks judges; what the run used is what LOADED: the host's
 *    PHP class log and the browser's V8 coverage.
 *
 * Zero paid: no model is called.
 */
class TemplateBuilderRunner
{
    public const REFERENCE = 'template-builder-v1';

    public const FILES = ['template-builder-job.json', 'template-builder-result.json', 'driver.log', 'classes.log'];

    public const MUST_LOAD = ['fancy-template', 'fancy-template-ui'];

    public function __construct(private readonly ?TemplateHost $host = null, private readonly ?BuilderFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = TemplateBriefs::find((string) $test->slug);
        $stack = ['instrument' => TemplateRunner::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php',
            'browser' => BrowserLabel::current()];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, TemplateRunner::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The template-builder runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the template-builder benchmark runs only its zero-paid scripted browser (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a template-builder lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $expression = ExpressionCandidate::selected();
            $log?->append('template-builder.fixture', ['message' => 'Preparing the browser fixture']);
            $fixture = ($this->fixture ?? new BuilderFixture)->ensure(fn (string $m) => $log?->append('template-builder.fixture', ['message' => $m]));
            $log?->append('template.host', ['message' => 'Preparing the Composer host']);
            $host = ($this->host ?? new TemplateHost)->ensure(fn (string $m) => $log?->append('template.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The template-builder fixture or host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, TemplateRunner::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $hostDir = (string) $host['dir'];
        $fixtureDir = (string) $fixture['dir'];
        $stack += ['host' => $host['key'], 'fixture' => $fixture['key']];
        $detail += ['project_dir' => $hostDir,
            'host' => ['key' => $host['key'], 'fine_print' => $host['fine_print'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']],
            'fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidate' => $fixture['candidate'], 'releases' => $fixture['releases'] ?? null]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir.'/screenshots');
        File::put($runDir.'/classes.log', '');
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];

        $driver = ['steps' => [], 'errors' => []];
        try {
            $t = microtime(true);
            $driver = $this->drive($runDir, $this->job($runDir, $fixtureDir, $hostDir));
            $timing['drive_s'] = round(microtime(true) - $t, 1);
        } catch (Throwable $e) {
            $driver['errors'][] = $e::class.': '.$e->getMessage();
        }

        $judged = TemplateBuilderChecks::evaluate($driver);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, each at the commit that ran
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $browser = array_values(array_map('strval', (array) ($driver['coverage']['packages'] ?? [])));
        try {
            $used = [...UsedPackages::projectUsage($hostDir, $php['loaded'])['used'], ...$this->npmUsed($fixtureDir, $browser, $fixture['react_fancy_candidate'] ?? null, $fixture['expression_candidate'] ?? null, $fixture['shared_npm_candidates'] ?? [])];
            if ($expression !== null) {
                ExpressionCandidate::verifyPhp($hostDir, array_values(array_filter($used, static fn (array $entry): bool => $entry['ecosystem'] === 'packagist')), $expression);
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
            ? Verdict::pass("All {$passed} checks passed: a quote template was built from nothing in the builder (a letterhead with a field and page-number chips, a heading and text with field chips, typed braces kept literal, a picture, a line-items repeat with a page each, the required totals block moved with the keyboard), its exact preview was a direct fancy-template + fine-print render page for page, staged agent edits changed nothing until accepted, and reopening it changed nothing.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'selected_expr' => ExpressionCandidate::fingerprint($expression),
            'expression_fixture' => $fixtureDir,
            'loaded' => $php['loaded'],
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'browser' => $driver['coverage'] ?? null, 'used' => $used],
            'used_packages' => $used,
            'steps' => $steps,
            'failures' => $failures,
            'timing' => $timing,
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack, TemplateRunner::KIND);
    }

    /**
     * @param  list<string>  $names
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    private function npmUsed(string $fixtureDir, array $names, ?array $peer = null, ?array $expression = null, array $cores = []): array
    {
        $lock = json_decode((string) @file_get_contents($fixtureDir.'/package-lock.json'), true)['packages'] ?? [];
        $inFixture = [];
        $inLab = [];
        foreach (array_unique($names) as $name) {
            isset($lock['node_modules/'.$name]) ? $inFixture[] = $name : $inLab[] = $name;
        }
        $candidates = app(CandidateInstaller::class)->state();
        if ($expression !== null) {
            ExpressionCandidate::verifyNpm($fixtureDir, $expression);
            $candidates[ExpressionCandidate::REPO] = ExpressionCandidate::npmRecord($expression);
        }

        return [
            ...SharedNpmCandidates::usage($fixtureDir, $inFixture, $candidates, $cores, $peer),
            ...UsedPackages::fromLabNpm(base_path(), $inLab, array_diff_key($candidates, SharedNpmPackages::NAMES)),
        ];
    }

    /** @return array<string,mixed> */
    private function job(string $runDir, string $fixtureDir, string $hostDir): array
    {
        $env = KitProcessEnv::make($runDir.'/unused.sqlite', [
            'TB_RUN_DIR' => $runDir,
            'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
        ]);

        return [
            'playwright' => (string) config('lab.kit_site.playwright'),
            ...((string) config('lab.kit_site.channel') !== '' ? ['channel' => (string) config('lab.kit_site.channel')] : []),
            ...(config('lab.kit_site.executable') ? ['executablePath' => (string) config('lab.kit_site.executable')] : []),
            'dist' => $fixtureDir.'/dist',
            'out' => $runDir,
            'start' => [
                'command' => [(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'), '-S', '127.0.0.1:{port}', base_path('lanes/template-builder/router.php')],
                'cwd' => $hostDir,
                'env' => array_filter($env, static fn ($v): bool => $v !== false),
            ],
        ];
    }

    /** @param array<string,mixed> $job
     * @return array<string,mixed> */
    private function drive(string $runDir, array $job): array
    {
        File::put($runDir.'/template-builder-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/template-builder/driver.mjs'), $runDir.'/template-builder-job.json', $runDir.'/template-builder-result.json'],
            base_path(), KitProcessEnv::make($runDir.'/driver-unused.sqlite'), null, (int) config('lab.template.builder_timeout'));
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/template-builder-result.json') ? json_decode((string) file_get_contents($runDir.'/template-builder-result.json'), true) : null;
        if (! is_array($result)) {
            return ['steps' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
