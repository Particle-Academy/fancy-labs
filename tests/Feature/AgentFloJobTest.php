<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\AgentFlo\AgentFloRunner;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Records\ArtifactDirectory;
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
use Tests\TestCase;

final class AgentFloJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_job_dispatches_the_zero_paid_consumer_and_exposes_its_artifacts(): void
    {
        Queue::fake();
        $tests = new LabTests;
        $row = $tests->findBySlug('agent-flo-host-v1');
        $tests->approveAsAgent($row['id'], 'test', 'Private test database only');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'agent-flo-v1']], reviewPolicy: 'checks');
        $laneId = $run['lanes'][0]['id'];
        $runner = new class extends AgentFloRunner
        {
            public int $calls = 0;

            public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
            {
                $this->calls++;

                return new KitSiteReport($test, Verdict::pass('Controlled consumer report.'),
                    ['loaded' => [], 'used_packages' => [], 'cost_usd' => 0], ['instrument' => 'agent-flo'], 'agent-flo');
            }
        };
        $this->app->instance(AgentFloRunner::class, $runner);
        $this->app->bind(SiteLabRunner::class, static fn () => throw new \RuntimeException('The generic page runner must never be used for agent-flo.'));
        $root = storage_path('framework/testing/agent-flo-job-'.bin2hex(random_bytes(6)));
        config(['lab.kit_site.root' => $root]);
        File::ensureDirectoryExists($root.'/runs/lane-'.$laneId);
        File::put($root.'/runs/lane-'.$laneId.'/agent-flo-driver.log', 'controlled log');
        try {
            $dispatchError = null;
            try {
                (new RunLaneJob($laneId))->handle();
            } catch (\RuntimeException $error) {
                $dispatchError = $error->getMessage();
            }
            $this->assertNull($dispatchError, 'An agent-flo job reached the generic page runner.');
            $this->assertSame(1, $runner->calls);
            $lane = DB::table('lab_lanes')->find($laneId);
            $this->assertSame('clean', $lane->status);
            $this->assertSame('[]', $lane->used);
            $this->assertSame('agent-flo', json_decode($lane->report, true, flags: JSON_THROW_ON_ERROR)['kind']);
            $record = KitRunArtifacts::forLane($laneId);
            $this->assertNotNull($record);
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertContains('agent-flo-driver.log', array_column($listing['files'], 'path'));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_settlement_cannot_print_clean_after_candidate_usage_verification_fails(): void
    {
        Queue::fake();
        $tests = new LabTests;
        $row = $tests->findBySlug('agent-flo-host-v1');
        $tests->approveAsAgent($row['id'], 'test', 'Private test database only');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'agent-flo-v1']], reviewPolicy: 'checks');
        $id = $run['lanes'][0]['id'];
        $root = storage_path('framework/testing/agent-flo-settlement-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root.'/vendor/composer');
        File::put($root.'/composer.lock', json_encode(['packages' => [['name' => 'particle-academy/agent-flo', 'version' => '0.2.0',
            'source' => ['url' => 'https://github.com/Particle-Academy/agent-flo.git', 'reference' => str_repeat('a', 40)]]]], JSON_THROW_ON_ERROR));
        File::put($root.'/vendor/composer/installed.json', '{"packages":[]}');
        $runner = new class($root) extends AgentFloRunner
        {
            public function __construct(private readonly string $project)
            {
                parent::__construct();
            }

            public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
            {
                return new KitSiteReport($test, Verdict::pass('A prior capture passed.'),
                    ['project_dir' => $this->project, 'loaded' => ['particle-academy/agent-flo']],
                    ['instrument' => 'agent-flo'], 'agent-flo');
            }
        };
        $this->app->instance(AgentFloRunner::class, $runner);
        try {
            (new RunLaneJob($id))->handle();
            $lane = DB::table('lab_lanes')->find($id);
            $this->assertSame('failed', $lane->status, 'A candidate usage refusal must not settle clean.');
            $report = json_decode($lane->report, true, flags: JSON_THROW_ON_ERROR);
            $this->assertFalse($report['clean']);
            $this->assertSame('fail', $report['structural']['outcome']);
            $this->assertStringContainsString('vendor', json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR)['error']);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_the_host_record_surface_lists_provenance_but_not_the_private_runtime_database(): void
    {
        $this->assertArrayHasKey('agent-flo-host', CliSurfaces::ARTIFACTS);
        $root = storage_path('framework/testing/agent-flo-records-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root.'/hosts/key');
        File::put($root.'/hosts/key/.agent-flo-host.json', '{}');
        File::put($root.'/hosts/key/lab-candidates.json', '{}');
        File::put($root.'/hosts/key/consumer.sqlite', 'private fixture database');
        try {
            $listing = (new ArtifactDirectory($root, 'agent-flo-host'))->listing();
            $paths = array_column($listing['files'], 'path');
            $this->assertContains('hosts/key/.agent-flo-host.json', $paths);
            $this->assertContains('hosts/key/lab-candidates.json', $paths);
            $this->assertNotContains('hosts/key/consumer.sqlite', $paths);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
