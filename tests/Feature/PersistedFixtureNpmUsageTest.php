<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\UsedPackages;
use App\Lab\FunLab\FunLabRunner;
use App\Lab\Gc\SafePaths;
use App\Lab\HttpGuard\HttpGuardRunner;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Sidecar\SidecarRunner;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

/** The actual job must persist the runner's measured commit, not a second lookup in another environment. */
final class PersistedFixtureNpmUsageTest extends TestCase
{
    use RefreshDatabase;

    private const MEASURED = 'cccccccccccccccccccccccccccccccccccccccc';

    private const OTHER = 'dddddddddddddddddddddddddddddddddddddddd';

    private string $root;

    private string $originalBase;

    private string $originalStorage;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        $this->originalBase = base_path();
        $this->originalStorage = storage_path();
        $this->root = storage_path('framework/testing/persisted-fixture-npm-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root.'/shared');
        File::ensureDirectoryExists($this->root.'/storage');
        // A real, owned shared base with no ambient node_modules. Never write
        // through the worktree's node_modules junction or depend on its contents.
        $this->app->setBasePath($this->root.'/shared');
        $this->app->useStoragePath($this->root.'/storage');
        config(['lab.certify.candidates' => $this->root.'/state.json', 'cache.default' => 'array', 'flabs.report_lab_errors' => false]);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        $this->app->useStoragePath($this->originalStorage);
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public static function isolatedFixtures(): array
    {
        return [
            'Node sidecar' => [[
                'slug' => 'sidecar-auth-node-v1', 'runner' => SidecarRunner::class, 'kind' => SidecarRunner::KIND, 'reference' => SidecarRunner::REFERENCE,
                'repo' => 'fancy-service-token-js', 'name' => '@particle-academy/fancy-service-token',
            ]],
            'HTTP normaliser' => [[
                'slug' => 'http-guard-envelope-v1', 'runner' => HttpGuardRunner::class, 'kind' => HttpGuardRunner::KIND, 'reference' => HttpGuardRunner::REFERENCE,
                'repo' => 'fancy-http-errors', 'name' => '@particle-academy/fancy-http-errors',
            ]],
        ];
    }

    #[DataProvider('isolatedFixtures')]
    public function test_the_job_persists_measured_npm_commits_when_shared_modules_are_absent(array $spec): void
    {
        [$entry, $measured] = $this->measurement($spec);
        $this->assertDirectoryDoesNotExist(base_path('node_modules'));

        $used = $this->runJob($spec, ['loaded_npm' => [$spec['name']], 'used_packages' => $measured]);

        $this->assertSame($measured, $used);
        $this->assertSame(self::MEASURED, $used[0]['reference']);
    }

    #[DataProvider('isolatedFixtures')]
    public function test_shared_packages_at_the_same_version_cannot_replace_the_measured_commit(array $spec): void
    {
        [$entry, $measured] = $this->measurement($spec);
        $this->npmFiles(base_path(), $spec, 'different-shared-integrity', self::OTHER);

        $used = $this->runJob($spec, ['loaded_npm' => [$spec['name']], 'used_packages' => $measured]);

        $this->assertSame($measured, $used);
        $this->assertNotContains(self::OTHER, array_column($used, 'reference'));
    }

    #[DataProvider('isolatedFixtures')]
    public function test_persisted_provenance_stays_what_was_measured_when_current_state_changes(array $spec): void
    {
        [$entry, $measured] = $this->measurement($spec);
        $changed = array_replace($entry, ['commit' => self::OTHER, 'integrity' => 'different-current-integrity']);
        $this->npmFiles(base_path(), $spec, $changed['integrity'], self::OTHER);

        $used = $this->runJob($spec, ['loaded_npm' => [$spec['name']], 'used_packages' => $measured], function () use ($spec, $changed): void {
            File::put(config('lab.certify.candidates'), json_encode([$spec['repo'] => $changed]));
        });

        $this->assertSame($measured, $used, 'Record the run, not the environment installed after measurement.');
    }

    #[DataProvider('isolatedFixtures')]
    public function test_missing_measurement_refuses_instead_of_falling_back_to_shared_modules(array $spec): void
    {
        [$entry] = $this->measurement($spec);
        $this->npmFiles(base_path(), $spec, $entry['integrity'], self::MEASURED);

        $used = $this->runJob($spec, ['loaded_npm' => [$spec['name']]]);

        $this->assertArrayHasKey('error', $used);
        $this->assertStringContainsString('measured npm provenance', $used['error']);
    }

    public function test_fun_lab_keeps_its_existing_fixture_measured_npm_provenance(): void
    {
        $spec = ['slug' => 'fun-lab-quest-v1', 'runner' => FunLabRunner::class, 'kind' => FunLabRunner::KIND, 'reference' => FunLabRunner::REFERENCE,
            'repo' => 'fancy-fun-lab-js', 'name' => '@particle-academy/fancy-fun-lab'];
        [, $measured] = $this->measurement($spec);

        // The fun-lab Node twin already has a dedicated fixture and measured
        // used_packages; it does not report shared loaded_npm names.
        $this->assertSame($measured, $this->runJob($spec, ['used_packages' => $measured]));
    }

    #[DataProvider('isolatedFixtures')]
    public function test_the_persisted_fixture_record_is_usable_by_certification(array $spec): void
    {
        [, $measured] = $this->measurement($spec);
        $this->runJob($spec, ['loaded_npm' => [$spec['name']], 'used_packages' => $measured]);
        $testId = DB::table('lab_tests')->where('slug', $spec['slug'])->value('id');
        // Isolate this unit's suite, without any signing or publishing step.
        DB::table('lab_benchmark_tests')->delete();
        DB::table('lab_benchmarks')->delete();
        DB::table('lab_tests')->where('id', '!=', $testId)->update(['status' => LabTests::STATUS_SUPERSEDED]);

        // Job lookup isolation is complete. The certifier also reads the real
        // first-party brief definitions, while consuming the persisted DB row.
        $this->app->setBasePath($this->originalBase);
        $result = (new LabCertification)->evaluate($spec['repo'], '0.2.0', self::MEASURED);

        $this->assertSame([], $result['refusals']);
        $this->assertSame(self::MEASURED, $result['certificate']['commit']);
        $this->assertCount(1, $result['certificate']['tests']);
    }

    public function test_python_only_sidecar_does_not_rederive_unused_npm_candidates(): void
    {
        $spec = self::isolatedFixtures()['Node sidecar'][0];
        $spec['slug'] = 'sidecar-auth-python-v1';
        File::put(config('lab.certify.candidates'), '{unreadable npm state');
        $python = PythonBehaviourFixture::report($this->root.'/python-measured', 'fancy-service-token', self::MEASURED, 'fancy-service-token-py');

        $used = $this->runJob($spec, ['loaded_npm' => [], 'loaded_python' => $python, 'used_packages' => []]);

        $this->assertArrayNotHasKey('error', $used);
        $this->assertSame(['fancy-service-token-py'], array_column($used, 'repo'));
    }

    private function measurement(array $spec): array
    {
        $base = $this->root.'/measured-'.$spec['repo'];
        $integrity = 'sha512-'.base64_encode(hash('sha512', 'packed fixture bytes', true));
        $this->npmFiles($base, $spec, $integrity, self::MEASURED);
        $entry = ['ecosystem' => 'npm', 'name' => $spec['name'], 'kind' => 'isolated-npm', 'path' => $base,
            'commit' => self::MEASURED, 'version' => '0.2.0', 'integrity' => $integrity];
        $state = [$spec['repo'] => $entry];
        File::put(config('lab.certify.candidates'), json_encode($state));

        // This is the same real lockfile/integrity derivation the runner uses,
        // against its private fixture. The job is not told a typed-in commit.
        return [$entry, UsedPackages::fromLabNpm($base, [$spec['name']], $state)];
    }

    private function npmFiles(string $base, array $spec, string $integrity, string $commit): void
    {
        File::ensureDirectoryExists($base.'/node_modules/'.$spec['name']);
        File::put($base.'/node_modules/'.$spec['name'].'/package.json', json_encode(['name' => $spec['name'], 'version' => '0.2.0', 'gitHead' => $commit,
            'repository' => ['url' => 'https://github.com/Particle-Academy/'.$spec['repo'].'.git']]));
        File::put($base.'/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.$spec['name'] => ['version' => '0.2.0', 'integrity' => $integrity]]]));
    }

    private function runJob(array $spec, array $detail, ?\Closure $afterMeasurement = null): array
    {
        $store = new LabTests;
        $row = $store->findBySlug($spec['slug']);
        $this->assertNotNull($row, $spec['slug']);
        if ($row['status'] !== 'approved') {
            $row = $store->approveAsAgent($row['id'], 'fancy-slave', 'persisted fixture provenance regression');
        }
        $configured = (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => $spec['reference']]]);
        $run = (new LabRuns)->runLane($configured[0]['id'], reviewPolicy: 'checks');
        $laneId = $run['lanes'][0]['id'];
        $report = new KitSiteReport(LabTest::fromRow($row), Verdict::pass('fixture checks passed'), $detail, ['instrument' => $spec['kind']], $spec['kind']);
        $this->mock($spec['runner'], static function ($mock) use ($report, $afterMeasurement): void {
            $mock->shouldReceive('run')->once()->andReturnUsing(static function () use ($report, $afterMeasurement): KitSiteReport {
                $afterMeasurement?->__invoke();

                return $report;
            });
        });

        (new RunLaneJob($laneId))->handle();

        $lane = DB::table('lab_lanes')->find($laneId);
        $this->assertSame('clean', $lane->status, (string) $lane->error);

        return json_decode((string) $lane->used, true, 512, JSON_THROW_ON_ERROR);
    }
}
