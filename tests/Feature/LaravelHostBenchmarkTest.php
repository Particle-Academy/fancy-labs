<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\LaravelHost\LaravelHostRunner;
use App\Lab\LaravelHost\LaravelHostScenarios;
use App\Lab\LaravelHost\PackageChecks;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The `laravel-host` kind (App\Lab\LaravelHost): fancy-seo, laravel-courses,
 * fancy-mlm-php and fancy-live, each in a REAL Laravel host as its own test,
 * so one package's defect never blocks another's release (owner, 2026-11-19,
 * q_cd142dc2). What is shared lives here: candidates, hosts, the runner's
 * refusals and the lab's wiring. Each package's checks are pinned by its own
 * test (LaravelHost<Package>Test) against real captures.
 */
final class LaravelHostBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    private const REPOS = ['fancy-seo', 'laravel-courses', 'fancy-mlm-php', 'fancy-live', 'fancy-x-files'];

    /** @return array<string, array{0:string}> */
    public static function repos(): array
    {
        return array_combine(self::REPOS, array_map(static fn (string $r): array => [$r], self::REPOS));
    }

    // -------------------------------------------------- candidates and hosts

    #[DataProvider('repos')]
    public function test_the_lab_knows_where_each_package_goes(string $repo): void
    {
        $spec = LaravelHostPackages::spec($repo);
        $this->assertSame(['ecosystem' => 'packagist', 'name' => $spec['name'], 'repo' => $repo], (new CandidateInstaller)->resolve($repo));
        $this->assertSame(rtrim((string) config('lab.laravel_host.root'), '/\\').'/candidates', (new SidecarCandidates)->root($repo));
        $this->assertSame($repo, LaravelHostPackages::forReference($spec['reference']));
        $this->assertSame($repo, LaravelHostPackages::forSlug($spec['slug']));
        $this->assertTrue(is_subclass_of($spec['checks'], PackageChecks::class));
        $this->assertSame(['host-boots', 'versions'], array_slice($spec['checks']::steps(), -2));
    }

    public function test_each_package_builds_under_its_own_root(): void
    {
        $roots = array_map(static fn (string $r): string => SidecarHost::forLaravelHost($r)->root(), self::REPOS);
        $this->assertSame($roots, array_values(array_unique($roots)));
        foreach (self::REPOS as $repo) {
            $this->assertStringStartsWith(rtrim((string) config('lab.laravel_host.root'), '/\\').'/', SidecarHost::forLaravelHost($repo)->root());
        }
    }

    #[DataProvider('repos')]
    public function test_the_host_refuses_without_the_candidate_and_keys_on_its_commit_and_its_overlay(string $repo): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.kit_site.starter' => base_path()]);
        $host = SidecarHost::forLaravelHost($repo, $root);
        $this->assertSame($repo, $host->repo());

        try {
            $host->ensure();
            $this->fail('built a host with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString("lab:install-candidate {$repo}", $e->getMessage());
        }

        $state = static fn (string $commit): string => (string) json_encode([$repo => ['ecosystem' => 'packagist', 'name' => LaravelHostPackages::spec($repo)['name'], 'kind' => 'host-path',
            'path' => $root.'/tree', 'commit' => $commit, 'version' => '0.1.0']]);
        File::put($root.'/lab-candidates.json', $state(str_repeat('a', 40)));
        $a = SidecarHost::forLaravelHost($repo, $root)->key();
        File::put($root.'/lab-candidates.json', $state(str_repeat('b', 40)));
        $this->assertNotSame($a, SidecarHost::forLaravelHost($repo, $root)->key());

        // The overlay is the host's half a consumer writes: its provider and its
        // live seeder are there, and its bytes are part of the key.
        $files = array_keys(SidecarHost::forLaravelHost($repo, $root)->overlayFiles());
        $provider = 'app/Providers/'.class_basename(LaravelHostPackages::spec($repo)['provider']).'.php';
        $this->assertContains($provider, $files);
        $this->assertContains('database/seeders/LiveServeSeeder.php', $files);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) SidecarHost::forLaravelHost($repo, $root)->overlayHash());
    }

    #[DataProvider('repos')]
    public function test_each_lane_has_its_script_and_both_drivers(string $repo): void
    {
        $dir = LaravelHostPackages::laneDir($repo);
        foreach (['scenarios.json', 'drive.php', 'live.php'] as $file) {
            $this->assertFileExists($dir.'/'.$file);
        }
        $doc = LaravelHostScenarios::load($repo);
        $this->assertStringStartsWith('/', $doc['visible']['path']);
        $this->assertNotSame('', (string) $doc['visible']['contains']);
        $this->assertSame(array_values(array_diff(LaravelHostPackages::spec($repo)['checks']::steps(), ['host-boots', 'versions'])), array_keys($doc['steps']));
    }

    public function test_the_environment_fills_in_the_run_values(): void
    {
        $doc = ['env' => ['A' => '{aux}', 'B' => '{storage}/x', 'C' => 'plain'], 'inproc_env' => ['APP_ENV' => 'testing']];
        $this->assertSame(['A' => 'http://127.0.0.1:1', 'B' => '/s/x', 'C' => 'plain'], LaravelHostRunner::env($doc, ['aux' => 'http://127.0.0.1:1', 'storage' => '/s', 'base' => 'b']));
        $this->assertSame(['APP_ENV' => 'testing'], LaravelHostRunner::env($doc, [], 'inproc_env'));
        $this->assertSame([], LaravelHostRunner::env([], []));
    }

    // ------------------------------------------------------------ the runner

    public function test_the_runner_refuses_without_the_candidate(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        [$laneId, $test] = $this->lane('fancy-live', ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'fancy-live-v1'], 'checks');

        $report = (new LaravelHostRunner(SidecarHost::forLaravelHost('fancy-live', $root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-live', $report->structural->reasoning);
    }

    public function test_a_model_lane_and_the_model_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane('fancy-live', ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'fancy-live-v1'], 'model');
        $report = (new LaravelHostRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('laravel-host', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane('fancy-live', ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new LaravelHostRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_another_package_s_reference_is_refused_before_anything_starts(): void
    {
        // fancy-seo's reference on fancy-live's test would certify the wrong package.
        [$laneId, $test] = $this->lane('fancy-live', ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'fancy-seo-v1'], 'checks');
        $report = (new LaravelHostRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('not what test fancy-live-host-v1 certifies', $report->structural->reasoning);
    }

    // ------------------------------------------------------------------ wiring

    #[DataProvider('repos')]
    public function test_each_package_is_its_own_laravel_host_test_with_only_its_zero_paid_lane_and_an_agent_may_approve_it(string $repo): void
    {
        $spec = LaravelHostPackages::spec($repo);
        $this->assertContains('laravel-host', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey($spec['reference'], LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains($spec['reference'], LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertNotContains(LaravelHostRunner::KIND, RunLaneJob::SELF_CREDITING_NPM, 'these lanes load no npm');

        $test = (new LabTests)->findBySlug($spec['slug']);
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'laravel-host', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, $spec['reference']], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertSame($repo, LaravelHostBriefs::find($spec['slug'])['repo']);

        $this->assertSame('approved', (new LabTests)->approveAsAgent($test['id'], 'claude fancy', "releases {$repo}")['status']);
    }

    public function test_the_briefs_are_the_registered_packages(): void
    {
        $this->assertSame(['fancy-audit-log', 'fancy-live', 'fancy-mlm-php', 'fancy-seo', 'fancy-x-files', 'laravel-courses', 'teachers-aid'], collect(LaravelHostBriefs::all())->pluck('repo')->sort()->values()->all());
    }

    public function test_a_laravel_host_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'laravel-host']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_laravel_host_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane('fancy-live', ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'fancy-live-v1'], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('fancy-live-host-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'auth-private', 'by' => 'lab', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'laravel-host');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (LaravelHostRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(LaravelHostRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('laravel-host', $data['kind']);
            $this->assertSame('auth-private', $data['steps'][0]['call']);
            $this->assertStringStartsWith('A scripted host and a scripted client', $report->toArray()['semantic']['reasoning']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/LaravelHost', CliSurfaces::WRITERS);
        $this->assertContains('lanes/laravel-host', CliSurfaces::WRITERS);
        $this->assertArrayHasKey('laravel-host-host', CliSurfaces::ARTIFACTS);
    }

    public function test_garbage_collection_counts_the_hosts_as_build_caches(): void
    {
        $this->assertContains('app/laravel-host', LabGc::USAGE['Build caches']);
    }

    // ----------------------------------------------------------------- helpers

    /** @return array{0:int, 1:LabTest} */
    private function lane(string $repo, array $config, string $policy): array
    {
        Queue::fake();
        $slug = LaravelHostPackages::spec($repo)['slug'];
        $row = (new LabTests)->findBySlug($slug);
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug($slug);
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): SidecarHost
    {
        return new class(null, 'fancy-live', 'lab.laravel_host.root') extends SidecarHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/laravel-host-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
