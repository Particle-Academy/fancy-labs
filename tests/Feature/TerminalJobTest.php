<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\RunLog;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Terminal\TerminalRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\TerminalFixtureInstaller;
use Tests\Support\TerminalTestProject;
use Tests\TestCase;

final class TerminalJobTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->root = storage_path('framework/testing/terminal-job-'.bin2hex(random_bytes(6)));
        TerminalTestProject::make($this->root);
        $this->app->bind(SiteLabRunner::class, static fn () => throw new \RuntimeException('Terminal controls must never reach the generic model/page runner.'));
    }

    protected function tearDown(): void
    {
        $this->assertTrue(str_starts_with(realpath($this->root), realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR));
        $this->assertFalse(is_link($this->root));
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_job_persists_only_the_bound_selected_root_and_exposes_its_result(): void
    {
        $id = $this->lane();
        $runner = $this->runner();
        $this->app->instance(TerminalRunner::class, $runner);
        (new RunLaneJob($id))->handle();
        $lane = DB::table('lab_lanes')->find($id);
        $this->assertSame(1, $runner->calls);
        $this->assertSame('clean', $lane->status, (string) $lane->error);
        $used = json_decode($lane->used, true);
        $this->assertSame(['fancy-pty'], array_column($used, 'repo'));
        $this->assertSame(str_repeat('b', 40), $used[0]['reference']);
        $this->assertSame('terminal-pty', KitRunArtifacts::forLane($id)['kind']);
        $this->assertContains('terminal-result.json', array_column(KitRunArtifacts::dir($id)->listing()['files'], 'path'));
    }

    public function test_nonzero_native_exit_cannot_settle_clean_or_credit_the_candidate(): void
    {
        $id = $this->lane();
        $this->app->instance(TerminalRunner::class, $this->runner(9));
        (new RunLaneJob($id))->handle();
        $lane = DB::table('lab_lanes')->find($id);
        $this->assertSame('failed', $lane->status);
        $this->assertSame([], json_decode($lane->used, true));
        $this->assertFalse(json_decode($lane->report, true)['clean']);
    }

    public function test_bytes_changed_after_the_verdict_fail_settlement_instead_of_reporting_clean(): void
    {
        $id = $this->lane();
        $this->app->instance(TerminalRunner::class, $this->runner(0, true));
        (new RunLaneJob($id))->handle();
        $lane = DB::table('lab_lanes')->find($id);
        $this->assertSame('failed', $lane->status);
        $this->assertArrayHasKey('error', json_decode($lane->used, true));
        $this->assertFalse(json_decode($lane->report, true)['clean']);
        $this->assertSame('fail', json_decode($lane->report, true)['structural']['outcome']);
    }

    private function lane(): int
    {
        $tests = new LabTests;
        $row = $tests->findBySlug('terminal-pty-v1');
        $tests->approveAsAgent($row['id'], 'unit-test', 'Only the isolated test database.');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null,
            'reference' => 'terminal-pty-v1']], reviewPolicy: 'checks');

        return $run['lanes'][0]['id'];
    }

    private function runner(int $exit = 0, bool $tamper = false): TerminalRunner
    {
        return new class($exit, $tamper) extends TerminalRunner
        {
            public int $calls = 0;

            public function __construct(private readonly int $exit, private readonly bool $tamper)
            {
                parent::__construct(new TerminalFixtureInstaller);
            }

            public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
            {
                $this->calls++;
                $report = parent::run($laneId, $test, $log);
                if ($this->tamper && isset($report->detail['project_dir'])) {
                    File::append($report->detail['project_dir'].'/node_modules/@particle-academy/fancy-pty/dist/index.cjs', '// changed after verdict');
                }

                return $report;
            }

            public function capture(array $fixture, string $runDir): array
            {
                [$report] = TerminalChecksTest::good();
                $selected = $fixture['selected']['pty'];
                $report['packages']['pty'] = array_intersect_key($selected, array_flip(['name', 'commit', 'integrity']));
                $report['functions']['pty'][0]['sha256'] = $selected['files']['dist/index.cjs'];
                File::ensureDirectoryExists($runDir);
                File::put($runDir.'/terminal-result.json', json_encode($report));

                return ['report' => $report, 'exit' => $this->exit];
            }
        };
    }
}
