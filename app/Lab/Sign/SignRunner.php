<?php

declare(strict_types=1);

namespace App\Lab\Sign;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\ReactFancyCandidate;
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
 * One lane of the `sign` benchmark: a real envelope through fancy-sign, end to
 * end, in a real browser against a real Laravel host.
 *
 * 1. The host (SignHost: the starter kit + the fancy-sign and fine-print
 *    candidates) is migrated into a fresh SQLite database.
 * 2. The fixture (SignFixture) holds the browser app built from the
 *    fancy-sign-ui candidate.
 * 3. The driver (lanes/sign/driver.mjs) runs the use case in the sidecar's
 *    headless browser: the org admin, the sender, the signer with email codes,
 *    the record, an independent re-verification, the package's verifier.
 * 4. SignChecks judges; what the run used is derived from what LOADED: the
 *    host's PHP class log and the browser's V8 coverage.
 *
 * Zero paid: no model is called. A fresh Ed25519 seal key is made per run, so
 * no key outlives the run.
 */
class SignRunner
{
    public const REFERENCE = 'sign-v1';

    public const KIND = 'sign';

    public const HOST = 'sign.localhost';

    public const FILES = [
        'sign-job.json', 'sign-result.json', 'sign-events.log', 'sign-mail.log', 'sign-hook.log', 'driver.log', 'classes.log', 'migrate.log', 'host.sqlite',
        'final.pdf', 'completion.json', 'events.json', 'storage/logs/laravel.log',
    ];

    public const MUST_LOAD = ['fancy-sign-php', 'fine-print', 'fancy-sign-ui'];

    public function __construct(private readonly ?SignHost $host = null, private readonly ?SignFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = SignBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php',
            'browser' => BrowserLabel::current()];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The sign runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the sign benchmark runs only its zero-paid scripted browser (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a sign lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $log?->append('sign.fixture', ['message' => 'Preparing the browser fixture']);
            $fixture = ($this->fixture ?? new SignFixture)->ensure(fn (string $m) => $log?->append('sign.fixture', ['message' => $m]));
            $log?->append('sign.host', ['message' => 'Preparing the Laravel host']);
            $host = ($this->host ?? new SignHost)->ensure(fn (string $m) => $log?->append('sign.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The sign fixture or host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $hostDir = (string) $host['dir'];
        $fixtureDir = (string) $fixture['dir'];
        $stack += ['host' => $host['key'], 'starter' => $host['starter_commit'], 'fixture' => $fixture['key']];
        $detail += ['project_dir' => $hostDir,
            'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']],
            'fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidate' => $fixture['candidate']]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        foreach (['storage/app', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'screenshots'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['sign-events.log', 'sign-mail.log', 'sign-hook.log', 'classes.log', 'host.sqlite'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];

        $driver = ['scenarios' => [], 'errors' => []];
        try {
            $job = $this->job($runDir, $fixtureDir, $hostDir);
            $t = microtime(true);
            $driver = $this->drive($runDir, $job);
            $timing['drive_s'] = round(microtime(true) - $t, 1);
        } catch (Throwable $e) {
            $driver['errors'][] = $e::class.': '.$e->getMessage();
        }

        $requests = [];
        foreach (preg_split('/\R/', (string) @file_get_contents($runDir.'/sign-events.log')) ?: [] as $line) {
            $decoded = trim($line) === '' ? null : json_decode($line, true);
            if (is_array($decoded)) {
                $requests[] = $decoded;
            }
        }
        // What the package's host hook delivered (fancy-sign 0.2.0): one JSON line per event.
        $hook = [];
        foreach (preg_split('/\R/', (string) @file_get_contents($runDir.'/sign-hook.log')) ?: [] as $line) {
            $decoded = trim($line) === '' ? null : json_decode($line, true);
            if (is_array($decoded)) {
                $hook[] = $decoded;
            }
        }
        $judged = SignChecks::evaluate($driver, $requests, $hook);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, each at the commit that ran
        $browser = array_values(array_map('strval', (array) ($driver['coverage']['packages'] ?? [])));
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        try {
            $used = [...UsedPackages::projectUsage($hostDir, $php['loaded'])['used'], ...$this->npmUsed($fixtureDir, $browser, $fixture['react_fancy_candidate'] ?? null)];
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
            ? Verdict::pass("All {$passed} checks passed: an org admin turned per-page initials on; a quote was sent from the starter kit under web + auth; the customer, with no account, opened the mailed link, was refused a wrong view code (redacted on the wire, recorded in the chain), consented, opened the document, viewed every page, was refused the view code as the accept code, and signed with a fresh accept code; per-page initials sat on every authored page and never on the final one; every event is in one hash chain; the seal, token, chain, final hash and as-sent prefix verified independently with node:crypto; the package's verifier named each tampering; and no code or token reached the record.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'loaded' => $php['loaded'],
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'browser' => $driver['coverage'] ?? null, 'used' => $used],
            'used_packages' => $used,
            'origin' => $driver['origin'] ?? null,
            'mail' => $driver['mail'] ?? [],
            'browser_version' => $driver['browser'] ?? null,
            'steps' => $steps,
            'failures' => $failures,
            'timing' => $timing,
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack, self::KIND);
    }

    /**
     * @param  list<string>  $names
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    private function npmUsed(string $fixtureDir, array $names, ?array $peer = null): array
    {
        $lock = json_decode((string) @file_get_contents($fixtureDir.'/package-lock.json'), true)['packages'] ?? [];
        $inFixture = [];
        $inLab = [];
        foreach (array_unique($names) as $name) {
            isset($lock['node_modules/'.$name]) ? $inFixture[] = $name : $inLab[] = $name;
        }
        $candidates = app(CandidateInstaller::class)->state();

        return [
            ...ReactFancyCandidate::usage($fixtureDir, $inFixture, $candidates, $peer),
            ...UsedPackages::fromLabNpm(base_path(), $inLab, $candidates),
        ];
    }

    /** @return array<string,mixed> */
    private function job(string $runDir, string $fixtureDir, string $hostDir): array
    {
        $env = KitProcessEnv::make($runDir.'/host.sqlite', [
            'LARAVEL_STORAGE_PATH' => $runDir.'/storage', 'APP_DEBUG' => 'false', 'LOG_STACK' => 'single',
            'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'MAIL_MAILER' => 'array',
            'FANCY_SIGN_SEAL_KEY' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
            'SIGN_EVENTS' => $runDir.'/sign-events.log', 'SIGN_MAIL' => $runDir.'/sign-mail.log', 'SIGN_HOOK' => $runDir.'/sign-hook.log',
            'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
        ]);
        $migrate = new Process([(string) config('lab.kit_site.php'), 'artisan', 'migrate', '--force', '--no-interaction'], $hostDir, $env, null, 300);
        $migrate->run();
        File::put($runDir.'/migrate.log', 'exit '.var_export($migrate->getExitCode(), true)."\n".$migrate->getOutput().$migrate->getErrorOutput());
        if (! $migrate->isSuccessful()) {
            throw new RuntimeException('Migrating the host database failed: '.substr($migrate->getErrorOutput().$migrate->getOutput(), -1000));
        }

        return [
            'playwright' => (string) config('lab.kit_site.playwright'),
            ...((string) config('lab.kit_site.channel') !== '' ? ['channel' => (string) config('lab.kit_site.channel')] : []),
            ...(config('lab.kit_site.executable') ? ['executablePath' => (string) config('lab.kit_site.executable')] : []),
            'dist' => $fixtureDir.'/dist',
            'out' => $runDir,
            'host' => self::HOST,
            'mail' => $runDir.'/sign-mail.log',
            'start' => [
                'command' => [(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'), '-S', '127.0.0.1:{port}', base_path('lanes/sign/laravel-router.php')],
                'cwd' => $hostDir,
                'env' => array_filter($env, static fn ($v): bool => $v !== false),
            ],
        ];
    }

    /** @param array<string,mixed> $job
     * @return array<string,mixed> */
    private function drive(string $runDir, array $job): array
    {
        File::put($runDir.'/sign-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/sign/driver.mjs'), $runDir.'/sign-job.json', $runDir.'/sign-result.json'],
            base_path(), KitProcessEnv::make($runDir.'/driver-unused.sqlite'), null, (int) config('lab.sign.timeout'));
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/sign-result.json') ? json_decode((string) file_get_contents($runDir.'/sign-result.json'), true) : null;
        if (! is_array($result)) {
            return ['scenarios' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
