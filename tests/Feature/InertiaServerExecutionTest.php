<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\UsedPackages;
use App\Lab\InertiaServer\InertiaServerChecks;
use App\Lab\InertiaServer\InertiaServerRunner;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\RunLog;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;
use Throwable;

final class InertiaServerExecutionTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/inertia-'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($this->root);
        config(['lab.certify.candidates' => $this->root.'/registry.json', 'lab.inertia_server.root' => $this->root,
            'lab.kit_site.root' => $this->root.'/kit']);
    }

    protected function tearDown(): void
    {
        $safe = realpath(storage_path('framework/testing'));
        $target = realpath($this->root);
        self::assertIsString($safe);
        self::assertIsString($target);
        self::assertStringStartsWith($safe.DIRECTORY_SEPARATOR, $target);
        self::assertFalse(is_link($target));
        File::deleteDirectory($target);
        parent::tearDown();
    }

    private function candidate(string $letter = 'a'): array
    {
        $path = $this->root.'/candidates/install-'.$letter;
        $report = PythonBehaviourFixture::report($path.'/venv', 'fancy-inertia-server', str_repeat($letter, 40), 'fancy-inertia-server');
        File::ensureDirectoryExists($path.'/venv/Scripts');
        File::put($path.'/venv/Scripts/python.exe', 'unit fixture; never executed');
        File::ensureDirectoryExists($path.'/venv/bin');
        File::put($path.'/venv/bin/python', 'unit fixture; never executed');
        $entry = ['ecosystem' => 'pypi', 'name' => 'fancy-inertia-server', 'kind' => 'isolated-python', 'path' => $path,
            'commit' => str_repeat($letter, 40), 'version' => '1.2.3', 'original' => ''];
        $history = new FixtureCandidateHistory($this->root.'/candidates');
        $entry['artifact'] = $history->snapshot($entry);
        $entry['restore'] = $history->remember(null);

        return [$entry, $report];
    }

    private function lane(): array
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('fancy-inertia-server-v1');
        if ($test['status'] !== 'approved') {
            $test = (new LabTests)->approveAsAgent($test['id'], 'test', 'zero-paid fixture');
        }
        $config = ['runtime' => 'php', 'builder' => 'reference', 'reference' => InertiaServerRunner::REFERENCE];
        $run = (new LabRuns)->adhoc($test['id'], [$config], reviewPolicy: 'checks');

        return [$run['lanes'][0]['id'], LabTest::fromRow($test)];
    }

    private function neverCapture(): InertiaServerRunner
    {
        return new class extends InertiaServerRunner
        {
            public function capture(string $python, string $runDir): array
            {
                throw new \LogicException('A refused lane must not start a process.');
            }
        };
    }

    public function test_the_exact_executed_candidate_is_credited(): void
    {
        [$entry, $report] = $this->candidate();
        self::assertSame([['repo' => 'fancy-inertia-server', 'name' => 'fancy-inertia-server', 'ecosystem' => 'pypi',
            'version' => '1.2.3', 'reference' => str_repeat('a', 40)]], InertiaServerRunner::measured($report, $entry));
    }

    public function test_import_only_is_not_credit(): void
    {
        [$entry, $report] = $this->candidate();
        $report['behaviour']['distributions'] = [];
        $this->expectException(RuntimeException::class);
        InertiaServerRunner::measured($report, $entry);
    }

    public function test_a_different_commit_is_not_credit(): void
    {
        [$entry, $report] = $this->candidate();
        $entry['commit'] = str_repeat('b', 40);
        $this->expectException(RuntimeException::class);
        InertiaServerRunner::measured($report, $entry);
    }

    public function test_a_different_version_is_not_credit(): void
    {
        [$entry, $report] = $this->candidate();
        $entry['version'] = '9.9.9';
        $this->expectException(RuntimeException::class);
        InertiaServerRunner::measured($report, $entry);
    }

    public function test_a_bad_loaded_report_makes_the_runner_fail_instead_of_reporting_success(): void
    {
        $capture = json_decode(File::get(base_path('tests/Fixtures/inertia-server/run-good.json')), true);
        self::assertSame([], InertiaServerChecks::evaluate($capture)['failures'], 'The provenance canary needs an otherwise passing capture.');
        [$entry, $python] = $this->candidate();
        File::put($this->root.'/registry.json', json_encode(['fancy-inertia-server' => $entry]));
        [$id, $test] = $this->lane();
        $runner = new class($python) extends InertiaServerRunner
        {
            public function __construct(private array $python) {}

            public function capture(string $python, string $runDir): array
            {
                $bad = $this->python;
                $bad['environment'] = $runDir.'/not-the-selected-environment';
                File::ensureDirectoryExists($runDir);
                File::put($runDir.'/inertia-server-loaded.json', json_encode($bad));

                return json_decode(File::get(base_path('tests/Fixtures/inertia-server/run-good.json')), true);
            }
        };
        $result = $runner->run($id, $test);
        self::assertSame('fail', $result->structural->outcome->value);
        self::assertContains('provenance', array_column($result->detail['failures'], 'check'));
        self::assertSame([], $result->detail['used_packages']);
        self::assertNull($result->detail['loaded_python']);
    }

    public function test_changed_source_bytes_are_not_credit(): void
    {
        [$entry, $report] = $this->candidate();
        File::put($report['behaviour']['distributions'][0]['files'][0], 'changed');
        $this->expectException(RuntimeException::class);
        InertiaServerRunner::measured($report, $entry);
    }

    public function test_a_different_environment_is_not_credit(): void
    {
        [$entry, $report] = $this->candidate();
        $entry['path'] = $this->root.'/different';
        File::ensureDirectoryExists($entry['path'].'/venv');
        $this->expectException(RuntimeException::class);
        InertiaServerRunner::measured($report, $entry);
    }

    public function test_model_review_and_model_build_refuse_before_capture(): void
    {
        [$entry, $python] = $this->candidate();
        File::put($this->root.'/registry.json', json_encode(['fancy-inertia-server' => $entry]));
        $runner = new class($python) extends InertiaServerRunner
        {
            public int $captures = 0;

            public function __construct(private readonly array $python) {}

            public function capture(string $python, string $runDir): array
            {
                $this->captures++;
                File::ensureDirectoryExists($runDir);
                File::put($runDir.'/inertia-server-loaded.json', json_encode($this->python));

                return json_decode(File::get(base_path('tests/Fixtures/inertia-server/run-good.json')), true);
            }
        };
        [$positiveId, $positiveTest] = $this->lane();
        self::assertSame('pass', $runner->run($positiveId, $positiveTest)->structural->outcome->value);
        self::assertSame(1, $runner->captures);
        foreach ([['model', false], ['model', true], ['checks', true]] as [$policy, $model]) {
            [$id, $test] = $this->lane();
            // Admission creates only a zero-paid reference. These private test
            // rows simulate invalid runner state without queuing a paid lane.
            $runId = DB::table('lab_lanes')->where('id', $id)->value('run_id');
            DB::table('lab_runs')->where('id', $runId)->update(['review_policy' => $policy]);
            if ($model) {
                DB::table('lab_lanes')->where('id', $id)->update(['builder' => 'model', 'reference' => null]);
            }
            self::assertSame('unknown', $runner->run($id, $test)->structural->outcome->value);
            self::assertSame(1, $runner->captures);
        }
    }

    public function test_missing_candidate_refuses_before_capture(): void
    {
        [$id, $test] = $this->lane();
        $report = $this->neverCapture()->run($id, $test);
        self::assertSame('unknown', $report->structural->outcome->value);
        self::assertStringContainsString('lab:install-candidate fancy-inertia-server', $report->structural->reasoning);
    }

    public function test_it_does_not_claim_the_lab_browser_package(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'inertia-server']);
        self::assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_report_explains_the_zero_paid_protocol_instrument(): void
    {
        [$id, $test] = $this->lane();
        $report = new KitSiteReport($test, Verdict::pass('Synthetic report-shape unit fixture.'), [], [], InertiaServerRunner::KIND);
        $reason = $report->toArray()['semantic']['reasoning'];
        self::assertStringContainsString('Inertia', $reason);
        self::assertStringContainsString('no model', $reason);
    }

    public function test_restoring_returns_the_exact_predecessor_entry_and_bytes(): void
    {
        [$a] = $this->candidate('a');
        [$b] = $this->candidate('b');
        $history = new FixtureCandidateHistory($this->root.'/candidates');
        $b['restore'] = $history->remember($a);
        File::put($this->root.'/registry.json', json_encode(['fancy-inertia-server' => $b]));
        $before = $history->snapshot($a);
        try {
            $result = (new CandidateInstaller)->restore('fancy-inertia-server');
        } catch (Throwable $error) {
            self::fail('The retained candidate must restore: '.$error->getMessage());
        }
        self::assertSame(str_repeat('a', 40), $result['restored']);
        self::assertSame($a, (new CandidateInstaller)->state()['fancy-inertia-server']);
        self::assertSame($before, $history->snapshot($a));
        self::assertDirectoryExists($b['path']);
    }

    public function test_invalid_limits_refuse_before_any_directory_or_process_is_created(): void
    {
        config(['lab.inertia_server.request_timeout' => 0]);
        try {
            (new InertiaServerRunner)->capture('must-never-execute', $this->root.'/never-created');
            self::fail('A zero timeout was accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('request_timeout', $error->getMessage());
            self::assertDirectoryDoesNotExist($this->root.'/never-created');
        }
    }

    public function test_a_nonempty_capture_directory_refuses_without_overwriting_any_evidence(): void
    {
        foreach (['retained.json', '.retained.json'] as $index => $name) {
            $dir = $this->root.'/retained-'.$index;
            File::ensureDirectoryExists($dir);
            File::put($dir.'/'.$name, '{"preserve":true}');
            try {
                (new InertiaServerRunner)->capture('must-never-execute', $dir);
                self::fail('A prior capture must not be overwritten.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('fresh private run directory', $error->getMessage());
                self::assertSame('{"preserve":true}', File::get($dir.'/'.$name));
                self::assertSame([$name], array_values(array_diff(scandir($dir), ['.', '..'])));
            }
        }
    }

    public function test_the_job_dispatches_the_reference_and_persists_its_measured_commit(): void
    {
        [$entry, $python] = $this->candidate();
        [$id, $test] = $this->lane();
        $report = new KitSiteReport($test, Verdict::pass('Unit dispatch control'), ['loaded_python' => $python],
            ['instrument' => InertiaServerRunner::KIND], InertiaServerRunner::KIND);
        $this->app->instance(InertiaServerRunner::class, new class($report) extends InertiaServerRunner
        {
            public function __construct(private readonly KitSiteReport $report) {}

            public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
            {
                return $this->report;
            }
        });
        // Even the red proof cannot start a model: resolving the fallback is
        // blocked before its constructor or run method can execute.
        $this->app->bind(SiteLabRunner::class, static fn () => throw new RuntimeException('Model fallback is forbidden in this test.'));
        try {
            (new RunLaneJob($id))->handle();
        } catch (Throwable $error) {
            self::fail('The job must dispatch the scripted runner: '.$error->getMessage());
        }
        $lane = DB::table('lab_lanes')->find($id);
        self::assertSame('clean', $lane->status);
        $used = json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $used);
        self::assertSame('fancy-inertia-server', $used[0]['repo']);
        self::assertSame($entry['commit'], $used[0]['reference']);
    }

    public function test_the_run_page_exposes_the_steps_and_every_written_artifact(): void
    {
        [$id, $test] = $this->lane();
        $capture = json_decode(File::get(base_path('tests/Fixtures/inertia-server/run-good.json')), true);
        $steps = InertiaServerChecks::evaluate($capture)['steps'];
        $report = new KitSiteReport($test, Verdict::pass('Unit artifact control'), ['steps' => $steps], [], InertiaServerRunner::KIND);
        DB::table('lab_lanes')->where('id', $id)->update(['report' => json_encode($report->toArray())]);
        $dir = $this->root.'/kit/runs/lane-'.$id;
        foreach ([...InertiaServerRunner::FILES, 'client/app.js'] as $file) {
            File::ensureDirectoryExists(dirname($dir.'/'.$file));
            File::put($dir.'/'.$file, '{}');
        }
        $data = KitRunArtifacts::forLane($id);
        self::assertNotNull($data);
        self::assertSame('inertia-server', $data['kind']);
        self::assertSame('first-load', $data['steps'][0]['call']);
        self::assertSame([], $data['unclassified']);
        self::assertCount(count(InertiaServerRunner::FILES) + 1, $data['files']);
        self::assertContains('app/Lab/InertiaServer', CliSurfaces::WRITERS);
        self::assertContains('lanes/inertia-server', CliSurfaces::WRITERS);
    }
}
