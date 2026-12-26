<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\PythonCandidate;
use App\Lab\Heuristics\HeuristicsBrief;
use App\Lab\Heuristics\HeuristicsChecks;
use App\Lab\Heuristics\HeuristicsRunner;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

final class HeuristicsPythonLaneTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_new_zero_paid_test_waits_for_approval_and_has_one_candidate_path(): void
    {
        $test = (new LabTests)->findBySlug('heuristics-python-v1');
        $this->assertNotNull($test);
        $this->assertSame(['sites', 'heuristics-python', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $this->assertSame(HeuristicsBrief::get()['structural'], $test['structural']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertSame([['php', 'reference', null, 'heuristics-python-v1']], array_map(
            static fn (array $lane): array => [$lane['runtime'], $lane['builder'], $lane['model'], $lane['reference']], $lanes));
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-heuristics', 'repo' => 'fancy-heuristics-py'], (new CandidateInstaller)->resolve('fancy-heuristics-py'));
        $this->assertSame(['fancy-heuristics-py'], BenchmarkCandidates::declared('heuristics-python'));
        $this->assertTrue((new CoverageApplicability)->assess('fancy-heuristics-py', $test, $lanes)['can_load']);
        $this->assertFalse((new CoverageApplicability)->assess('fancy-heuristics', $test, $lanes)['can_load']);
        $before = DB::table('lab_tests')->orderBy('id')->get()->toJson();
        (require database_path('migrations/2026_12_24_001000_add_python_heuristics_test.php'))->up();
        $this->assertSame($before, DB::table('lab_tests')->orderBy('id')->get()->toJson());
    }

    public function test_judgement_recomputes_from_transport_and_stored_rows(): void
    {
        $judged = HeuristicsChecks::evaluate(self::control());
        $this->assertSame([], $judged['failures']);
        $this->assertCount(9, $judged['steps']);
        $this->assertSame(9, count(array_filter($judged['steps'], static fn (array $step): bool => $step['pass'])));
    }

    public function test_the_raw_http_bridge_preserves_headers_and_routes_options(): void
    {
        $process = Process::run([(string) config('lab.lanes.python'), '-I', '-S', '-B', base_path('tests/Support/check_raw_python_bridge.py')]);
        $this->assertSame(0, $process->exitCode(), $process->errorOutput());
        $this->assertStringContainsString('no response headers added', $process->output());
    }

    public function test_the_browser_driver_never_intercepts_cors_requests(): void
    {
        $source = (string) File::get(base_path('lanes/heuristics/driver.mjs'));
        $this->assertDoesNotMatchRegularExpression('/\.(?:route|routeFromHAR)\s*\(/', $source);
        $this->assertStringContainsString('--host-resolver-rules=MAP * ~NOTFOUND', $source);
    }

    public function test_the_zero_paid_reference_cannot_be_reused_as_a_model_or_another_kind(): void
    {
        $test = (new LabTests)->findBySlug('heuristics-python-v1');
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'heuristics-python-v1'];
        $this->assertSame([], LaneCatalog::errors($lane, $test));
        $this->assertNotEmpty(LaneCatalog::errors($lane, array_replace($test, ['kind' => 'site'])));
        $this->assertNotEmpty(LaneCatalog::errors(array_replace($lane, ['builder' => 'model', 'model' => 'claude-sonnet-5']), $test));
        $this->assertNotEmpty(LaneCatalog::errors(array_replace($lane, ['reference' => 'kit-v1']), $test));
    }

    public function test_only_the_measured_python_candidate_commit_earns_credit(): void
    {
        [$candidate, $report, $path] = $this->measurement();
        [$credit] = $candidate->proven([$path]);
        $this->assertSame(['repo' => 'fancy-heuristics-py', 'name' => 'fancy-heuristics', 'ecosystem' => 'pypi', 'version' => '1.2.3', 'reference' => str_repeat('a', 40)], $credit);
        $report['behaviour']['distributions'] = [];
        File::put($path, json_encode($report, JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No request ran any fancy-heuristics-py code');
        $candidate->proven([$path]);
    }

    public function test_certification_declares_this_test_even_before_its_first_run(): void
    {
        $tests = new LabTests;
        $test = $tests->findBySlug('heuristics-python-v1');
        $tests->approve($test['id']);
        $plan = (new LabCertification)->plan('fancy-heuristics-py');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
    }

    public function test_the_runner_passes_measured_python_credit_to_the_lane_persistence_path(): void
    {
        Queue::fake();
        [, $measurement] = $this->measurement();
        $runner = new class($measurement) extends HeuristicsRunner
        {
            public function __construct(private array $measurement) {}

            public function execute(string $python, string $directory): array
            {
                File::ensureDirectoryExists($directory);
                File::put($directory.'/heuristics-python.json', json_encode($this->measurement, JSON_THROW_ON_ERROR));

                return HeuristicsPythonLaneTest::control();
            }
        };
        config(['lab.kit_site.root' => dirname((string) config('lab.certify.candidates')).'/kit']);
        $tests = new LabTests;
        $row = $tests->findBySlug('heuristics-python-v1');
        $tests->approve($row['id']);
        $row = $tests->find($row['id']);
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'heuristics-python-v1']], reviewPolicy: 'checks');
        $laneId = $run['lanes'][0]['id'];
        $report = $runner->run($laneId, LabTest::fromRow($row));
        $this->assertTrue($report->isClean(), json_encode($report->toArray()));
        $used = (new ReflectionMethod(RunLaneJob::class, 'used'))->invoke(new RunLaneJob($laneId), $report->stack, $report->toArray());
        $this->assertSame([['repo' => 'fancy-heuristics-py', 'name' => 'fancy-heuristics', 'ecosystem' => 'pypi', 'version' => '1.2.3', 'reference' => str_repeat('a', 40)]], $used);
    }

    public function test_another_commit_or_changed_candidate_bytes_cannot_be_credited(): void
    {
        [$candidate, $report, $path] = $this->measurement();
        File::append($report['distributions'][0]['files'][0], "# tampered\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no longer matches its recorded bytes');
        $candidate->proven([$path]);
    }

    public function test_a_measurement_for_another_commit_cannot_be_credited(): void
    {
        [$candidate, $report, $path] = $this->measurement();
        foreach (['installed', 'distributions'] as $key) {
            $report[$key][0]['commit'] = str_repeat('b', 40);
        }
        $report['behaviour']['distributions'][0]['commit'] = str_repeat('b', 40);
        File::put($path, json_encode($report, JSON_THROW_ON_ERROR));
        $this->expectException(RuntimeException::class);
        $candidate->proven([$path]);
    }

    private function measurement(): array
    {
        $root = storage_path('framework/testing/heuristics-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($root);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($root));
        config(['lab.heuristics_python.root' => $root, 'lab.certify.candidates' => $root.'/lab-candidates.json']);
        $candidates = (new SidecarCandidates)->root('fancy-heuristics-py');
        $report = PythonBehaviourFixture::report($candidates.'/install-one/venv', 'fancy-heuristics', str_repeat('a', 40), 'fancy-heuristics-py');
        $binary = $candidates.'/install-one/venv/'.(PHP_OS_FAMILY === 'Windows' ? 'Scripts/python.exe' : 'bin/python');
        File::ensureDirectoryExists(dirname($binary));
        File::put($binary, 'unit-only interpreter placeholder; never executed');
        $entry = ['ecosystem' => 'pypi', 'name' => 'fancy-heuristics', 'kind' => 'isolated-python', 'path' => $candidates.'/install-one',
            'version' => '1.2.3', 'commit' => str_repeat('a', 40)];
        $entry['artifact'] = (new FixtureCandidateHistory($candidates))->snapshot($entry);
        File::put((string) config('lab.certify.candidates'), json_encode(['fancy-heuristics-py' => $entry], JSON_THROW_ON_ERROR));
        $path = $root.'/measurement.json';
        File::put($path, json_encode($report, JSON_THROW_ON_ERROR));

        return [PythonCandidate::selected('fancy-heuristics-py', 'fancy-heuristics'), $report, $path];
    }

    #[DataProvider('defects')]
    public function test_planted_defects_fail_the_named_check(callable $spoil, string $check): void
    {
        $result = self::control();
        $spoil($result);
        $this->assertContains($check, array_column(HeuristicsChecks::evaluate($result)['failures'], 'check'));
    }

    public static function defects(): array
    {
        return [
            'credentials dropped' => [static function (array &$r): void {
                unset($r['state']['requests'][0]['cors']['access-control-allow-credentials']);
            }, 'cors'],
            'allowed preflight bypassed' => [static function (array &$r): void {
                array_shift($r['state']['requests']);
            }, 'cors'],
            'denied post reaches server' => [static function (array &$r): void {
                $r['state']['requests'][] = ['method' => 'POST', 'origin' => $r['denied_origin'], 'cors' => []];
            }, 'denied-origin'],
            'full pixel path stored' => [static function (array &$r): void {
                $r['state']['pings'][1]['path'] = '/fixture?private#private';
            }, 'pixel-privacy'],
            'replay inserts' => [static function (array &$r): void {
                $r['after_replay']['events'][] = $r['after_replay']['events'][0];
            }, 'replay'],
            'wrong session total' => [static function (array &$r): void {
                $r['state']['sessions'][0]['events'] = 99;
            }, 'session'],
            'wrong heatmap weight' => [static function (array &$r): void {
                $r['state']['heatmap']['cells'][1]['weight'] = 0.1;
            }, 'heatmap'],
            'raw ip saved' => [static function (array &$r): void {
                $r['state']['database_no_raw_ip'] = false;
            }, 'ip-privacy'],
            'denied origin granted' => [static function (array &$r): void {
                $r['state']['requests'][2]['cors']['access-control-allow-origin'] = $r['denied_origin'];
            }, 'denied-origin'],
            'host killed' => [static function (array &$r): void {
                $r['teardown']['host_exit'] = 1;
            }, 'instrument'],
            'not v2' => [static function (array &$r): void {
                $r['state']['events'][0]['schema_version'] = 1;
            }, 'v2'],
        ];
    }

    public static function control(): array
    {
        $origin = 'http://localhost:4001';
        $cors = ['access-control-allow-origin' => $origin, 'access-control-allow-credentials' => 'true', 'vary' => 'Origin'];
        $events = [];
        foreach (['ui.view', 'ui.activate', 'pointer.sample', 'pointer.sample'] as $i => $name) {
            $events[] = ['site_key' => 'browser-site', 'session_id' => 'browser-session', 'event_id' => 'event-'.$i,
                'schema_version' => 2, 'name' => $name, 'path' => '/fixture'];
        }
        $session = ['site_key' => 'browser-site', 'session_id' => 'browser-session', 'events' => 4, 'pageviews' => 1,
            'started_at' => 1000, 'last_event_at' => 3000, 'duration_ms' => 2000, 'landing_path' => '/fixture', 'exit_path' => '/fixture'];
        $state = ['events' => $events, 'sessions' => [$session],
            'heatmap' => ['grid_size' => 2, 'sample_count' => 3, 'max' => 2, 'cells' => [
                ['x' => 0, 'y' => 0, 'count' => 2, 'weight' => 1], ['x' => 1, 'y' => 1, 'count' => 1, 'weight' => 0.5]]],
            'pings' => [['site_key' => 'pixel-site', 'path' => '/fixture', 'ip_hash' => str_repeat('a', 64)],
                ['site_key' => 'pixel-adversarial', 'path' => '/fixture', 'ip_hash' => str_repeat('a', 64)]],
            'requests' => [['method' => 'OPTIONS', 'path' => '/heuristics/collect', 'origin' => $origin, 'status' => 204, 'cors' => $cors],
                ['method' => 'POST', 'path' => '/heuristics/collect', 'origin' => $origin, 'status' => 202, 'credential' => true, 'cors' => $cors],
                ['method' => 'OPTIONS', 'path' => '/heuristics/collect', 'origin' => 'http://127.0.0.1:4001', 'status' => 204, 'cors' => ['vary' => 'Origin']]],
            'database_no_raw_ip' => true, 'database_files_checked' => 1, 'database_size' => 1024];
        foreach ($state['requests'] as &$request) {
            $request['headers'] = array_map(static fn (string $name, string $value): array => [$name, $value], array_keys($request['cors']), array_values($request['cors']));
        }
        unset($request);

        return ['schema' => 'flabs.heuristics-browser.v1', 'origin' => $origin, 'server_origin' => 'http://localhost:4002',
            'denied_origin' => 'http://127.0.0.1:4001', 'errors' => [], 'before_replay' => ['events' => $events, 'sessions' => [$session]],
            'after_replay' => ['events' => $events, 'sessions' => [$session]], 'replay' => ['status' => 202, 'body' => ['replayed' => true, 'accepted' => 4, 'rejected' => 0]],
            'denied_blocked' => true, 'state' => $state, 'releases' => ['collector' => '0.4.0', 'pixel' => '0.6.0'],
            'teardown' => ['host_exit' => 0, 'frontend_closed' => true, 'browser_closed' => true]];
    }
}
