<?php

declare(strict_types=1);

namespace App\Lab\InertiaServer;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\UsedPackages;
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

class InertiaServerRunner
{
    public const KIND = 'inertia-server';

    public const REFERENCE = 'inertia-server-v1';

    public const SLUG = 'fancy-inertia-server-v1';

    public const REPO = InertiaServerPackages::REPO;

    public const MUST_LOAD = ['fancy-inertia-server'];

    protected const HOST = 'ASGI';

    public const FILES = ['inertia-server-result.json', 'inertia-server-job.json', 'inertia-server-driver-job.json',
        'inertia-server-driver.json', 'inertia-server-loaded.json', 'inertia-server-state.json', 'inertia-server-errors.log',
        'inertia-server-host.log', 'inertia-server-driver.log', 'inertia-server-build.log'];

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The Inertia runner needs its own lane.');
        }
        $stack = ['instrument' => self::KIND, 'builder' => $lane->builder, 'reference' => $lane->reference, 'runtime' => 'php'];
        $detail = ['brief' => $test->slug, 'cost_usd' => 0];
        $refuse = static fn (string $reason): KitSiteReport => new KitSiteReport($test, Verdict::unknown('Refused: '.$reason), $detail, $stack, self::KIND);
        if ($test->kind !== self::KIND || $test->slug !== static::SLUG
            || $lane->builder !== 'reference' || $lane->reference !== static::REFERENCE) {
            return $refuse('The Inertia fixture runs only its zero-paid scripted reference.');
        }
        if ($run->review_policy !== 'checks') {
            return $refuse('The Inertia fixture requires --review-policy=checks and calls no model.');
        }
        try {
            $selected = (new CandidateInstaller)->state()[static::REPO] ?? null;
            if (! is_array($selected) || ($selected['kind'] ?? null) !== InertiaServerPackages::candidateKind(static::REPO)) {
                return $refuse('Run lab:install-candidate '.static::REPO.' <sha> first; an isolated candidate is required.');
            }
            $runtime = new FixtureRuntime;
            $environment = $this->environment($runtime);
            $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
            $capture = $this->capture($environment, $runDir);
        } catch (RuntimeException $error) {
            return $refuse($error->getMessage());
        }
        $judged = $this->judge($capture);
        $used = [];
        $loaded = null;
        try {
            $path = $runDir.'/inertia-server-loaded.json';
            $report = is_file($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) : null;
            $this->verify($runtime, is_array($report) ? $report : null);
            $used = static::measured(is_array($report) ? $report : null, $selected);
            $loaded = $report;
        } catch (Throwable $error) {
            $judged['failures'][] = ['check' => 'provenance', 'step' => null, 'detail' => $error->getMessage()];
        }
        $verdict = $judged['failures'] === [] ? Verdict::pass('All real Inertia protocol checks passed at the measured candidate.')
            : Verdict::fail(count($judged['failures']).' Inertia check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].'] '.$f['detail'], $judged['failures']));
        $detail += ['run_dir' => $runDir, 'steps' => $judged['steps'], 'failures' => $judged['failures'],
            'http_checks' => $this->judgeHttp($capture), 'used_packages' => $used] + $this->loaded($loaded, $used);
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'reasoning' => $verdict->reasoning]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    /** What the host is started from: here the candidate's own interpreter. */
    protected function environment(FixtureRuntime $runtime): string
    {
        return $runtime->python(static::REPO);
    }

    /** @return list<string> */
    protected function hostCommand(string $environment, string $job): array
    {
        return [$environment, '-I', '-B', base_path('lanes/inertia-server/host.py'), $job];
    }

    /** What the shared driver does beyond the protocol both packages follow. @return array<string,mixed> */
    protected function driverOptions(): array
    {
        return [];
    }

    protected function judge(array $capture): array
    {
        return InertiaServerChecks::evaluate($capture);
    }

    protected function judgeHttp(array $capture): array
    {
        return InertiaServerChecks::evaluateHttp($capture);
    }

    protected function verify(FixtureRuntime $runtime, ?array $report): void
    {
        $runtime->verifyPythonReport(static::REPO, $report);
    }

    /** @return array<string,mixed> */
    protected function loaded(?array $report, array $used): array
    {
        return ['loaded_python' => $report, 'coverage' => ['python' => $report, 'used' => $used]];
    }

    public static function measured(?array $report, array $selected): array
    {
        $environment = realpath((string) ($selected['path'] ?? '').'/venv');
        if ($report === null || $environment === false || ! is_string($report['environment'] ?? null)
            || realpath($report['environment']) !== $environment || ($selected['kind'] ?? null) !== 'isolated-python'
            || ($selected['ecosystem'] ?? null) !== 'pypi' || ($selected['name'] ?? null) !== 'fancy-inertia-server') {
            throw new RuntimeException('The Python execution is outside the selected candidate environment.');
        }
        $used = array_values(array_filter(UsedPackages::fromPythonReport($report), static fn (array $u): bool => $u['repo'] === InertiaServerPackages::REPO));
        if (count($used) !== 1 || ($used[0]['reference'] ?? null) !== ($selected['commit'] ?? null)
            || ($used[0]['version'] ?? null) !== ($selected['version'] ?? null)
            || ! is_string($selected['commit'] ?? null) || preg_match('/^[0-9a-f]{40}$/', $selected['commit']) !== 1) {
            throw new RuntimeException('The executed Python package does not prove the exact selected candidate commit and version.');
        }

        return $used;
    }

    public function capture(string $python, string $runDir): array
    {
        $limits = $this->limits();
        if (is_dir($runDir) && (new \FilesystemIterator($runDir, \FilesystemIterator::SKIP_DOTS))->valid()) {
            throw new RuntimeException('The Inertia capture needs a fresh private run directory.');
        }
        File::ensureDirectoryExists($runDir);
        $env = KitProcessEnv::make($runDir.'/unused.sqlite', ['PYTHONDONTWRITEBYTECODE' => '1', 'PYTHONIOENCODING' => 'utf-8']);
        $host = null;
        $port = null;
        $result = ['schema' => 'flabs.inertia-server.v1', 'errors' => []];
        try {
            $playwright = (string) config('lab.kit_site.playwright');
            File::put($runDir.'/inertia-server-job.json', json_encode($limits + ['client' => $runDir.'/client/app.js',
                'loaded' => $runDir.'/inertia-server-loaded.json', 'state' => $runDir.'/inertia-server-state.json', 'errors' => $runDir.'/inertia-server-errors.log'], JSON_THROW_ON_ERROR));
            $host = new Process($this->hostCommand($python, $runDir.'/inertia-server-job.json'), base_path(), $env, null, null);
            $host->start();
            $deadline = microtime(true) + $limits['startup_timeout'];
            $output = '';
            while (microtime(true) < $deadline && $host->isRunning()) {
                $output .= $host->getIncrementalOutput();
                if (preg_match('/\{"listening":\s*(\d+)\}/', $output, $match) === 1) {
                    $port = (int) $match[1];
                    break;
                }
                usleep(100_000);
            }
            if ($port === null) {
                throw new RuntimeException('The isolated '.static::HOST.' host did not listen before its startup limit.');
            }
            File::put($runDir.'/inertia-server-driver-job.json', json_encode($limits + $this->driverOptions() + ['port' => $port, 'playwright' => $playwright,
                'build_client' => base_path('lanes/inertia-server/build-client.mjs'), 'client_dir' => $runDir.'/client',
                'build_log' => $runDir.'/inertia-server-build.log'], JSON_THROW_ON_ERROR));
            $driver = new Process([(string) config('lab.lanes.node'), base_path('lanes/inertia-server/driver.mjs'),
                $runDir.'/inertia-server-driver-job.json', $runDir.'/inertia-server-driver.json'], base_path(), $env, null, $limits['timeout']);
            $driver->run();
            File::put($runDir.'/inertia-server-driver.log', 'exit '.$driver->getExitCode()."\n".$driver->getOutput().$driver->getErrorOutput());
            $result = is_file($runDir.'/inertia-server-driver.json') ? json_decode(File::get($runDir.'/inertia-server-driver.json'), true, flags: JSON_THROW_ON_ERROR) : $result;
            $result['driver_exit'] = $driver->getExitCode();
            if (! $driver->isSuccessful()) {
                $result['errors'][] = 'The protocol driver exited '.$driver->getExitCode().'.';
            }
        } catch (Throwable $error) {
            $result['errors'][] = $error::class.': '.$error->getMessage();
        } finally {
            if ($host !== null) {
                if ($port !== null && $host->isRunning()) {
                    $sock = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, $limits['request_timeout']);
                    if ($sock !== false) {
                        fwrite($sock, "POST /__lab/stop HTTP/1.1\r\nhost: 127.0.0.1\r\ncontent-length: 0\r\nconnection: close\r\n\r\n");
                        stream_set_timeout($sock, $limits['request_timeout']);
                        fread($sock, 1024);
                        fclose($sock);
                    }
                }
                $deadline = microtime(true) + $limits['shutdown_timeout'];
                while ($host->isRunning() && microtime(true) < $deadline) {
                    usleep(100_000);
                }
                if ($host->isRunning()) {
                    $host->stop(1);
                    $result['errors'][] = 'The '.static::HOST.' host did not stop cleanly.';
                }
                $result['host_exit'] = $host->getExitCode();
                File::put($runDir.'/inertia-server-host.log', 'exit '.var_export($host->getExitCode(), true)."\n".$host->getOutput().$host->getErrorOutput());
            }
            $sock = $port === null ? false : @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $error, 1);
            $result['port_closed'] = $port !== null && $sock === false;
            if ($sock !== false) {
                fclose($sock);
            }
        }
        $result['host_errors'] = is_file($runDir.'/inertia-server-errors.log') ? array_values(array_filter(preg_split('/\R/', File::get($runDir.'/inertia-server-errors.log')))) : [];
        File::put($runDir.'/inertia-server-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $result;
    }

    private function limits(): array
    {
        $limits = [];
        foreach (['timeout', 'startup_timeout', 'shutdown_timeout', 'request_timeout', 'max_header_bytes', 'max_body_bytes'] as $name) {
            $value = config('lab.inertia_server.'.$name);
            if (! is_int($value) || $value < 1) {
                throw new RuntimeException('The Inertia fixture requires a positive configured '.$name.'.');
            }
            $limits[$name] = $value;
        }

        return $limits;
    }
}
