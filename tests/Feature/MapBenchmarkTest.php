<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Map\MapBriefs;
use App\Lab\Map\MapCandidate;
use App\Lab\Map\MapChecks;
use App\Lab\Map\MapFixture;
use App\Lab\Map\MapPackages;
use App\Lab\Map\MapRunner;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\Verdict;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Phar;
use PharData;
use RuntimeException;
use Tests\TestCase;

/**
 * `map`: how the lab selects, refuses and credits fancy-map. What a run must
 * have shown is tests/Unit/MapChecksTest.php.
 */
class MapBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/map-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/map/candidates');
        config(['lab.map.root' => $this->root.'/map', 'lab.certify.candidates' => $this->root.'/candidates.json']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_test_is_drafted_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $test = (new LabTests)->findBySlug(MapBriefs::SLUG);
        $this->assertSame([TestSpec::LAB_SITES, 'map', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $this->assertStringContainsString('Not covered: the Google Maps provider', $test['brief']);

        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, MapRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains(MapRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertSame('approved', (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases fancy-map 0.3.0')['status']);
    }

    public function test_the_package_is_packed_for_its_own_fixture_and_the_benchmark_requires_it(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-map', 'repo' => 'fancy-map'],
            (new CandidateInstaller($this->root))->resolve('fancy-map'));
        $this->assertSame('fixture', MapPackages::find('fancy-map')['target']);

        $subject = ['id' => 999, 'lab' => 'sites', 'kind' => 'map', 'slug' => MapBriefs::SLUG];
        $this->select(null);
        $this->assertSame(['fancy-map'], (new BenchmarkCandidates)->assess($subject, [])['missing']);
        $this->select($this->entry());
        $assessment = (new BenchmarkCandidates)->assess($subject, []);
        $this->assertTrue($assessment['determined']);
        $this->assertSame([['fancy-map'], []], [array_column($assessment['required'], 'repo'), $assessment['missing']]);
    }

    /** Owner, 2026-12-23: Leaflet is for lab tests only, never for the lab itself or the sites it generates. */
    public function test_leaflet_stays_inside_this_benchmarks_fixture(): void
    {
        $this->assertSame(['leaflet' => '^1.9.4'], MapPackages::ENGINE);
        $lab = json_decode(File::get(base_path('package.json')), true);
        $this->assertArrayNotHasKey('leaflet', ($lab['dependencies'] ?? []) + ($lab['devDependencies'] ?? []));
        $this->assertStringNotContainsString('node_modules/leaflet"', File::get(base_path('package-lock.json')));
    }

    // ---------------------------------------------------------------- refusals

    public function test_no_candidate_a_damaged_one_and_a_wrong_commit_are_refused_without_credit(): void
    {
        [$laneId, $test] = $this->lane();
        $this->select(null);
        $this->assertRefused((new MapRunner)->run($laneId, $test), 'lab:install-candidate fancy-map');

        $entry = $this->entry();
        $this->select(['commit' => 'main'] + $entry);
        $this->assertRefused((new MapRunner)->run($laneId, $test), 'published fallback refused');
        $this->select(['artifact' => ['sha256' => str_repeat('0', 64)] + $entry['artifact']] + $entry);
        $this->assertRefused((new MapRunner)->run($laneId, $test), 'no verified retained artifact');

        $this->select($entry);
        File::append($entry['tarball'], 'changed');
        $this->assertRefused((new MapRunner)->run($laneId, $test), 'packed integrity');
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        $fixture = new class extends MapFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be prepared for a refused lane.');
            }
        };
        [$laneId, $test] = $this->lane(policy: 'model');
        $this->assertRefused((new MapRunner($fixture))->run($laneId, $test), '--review-policy=checks');

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $this->assertRefused((new MapRunner($fixture))->run($laneId, $test), 'zero-paid');
    }

    // ------------------------------------------------------------------ credit

    public function test_a_run_credits_the_candidates_commit_only_when_its_own_bytes_ran(): void
    {
        $entry = $this->entry();
        $fixture = $this->built($entry);
        $ran = ['version' => '0.3.0', 'coverage' => ['packages' => [MapPackages::NAME], 'unmapped' => []]];
        $used = (new MapRunner)->judge($ran, $fixture)['used'];
        $this->assertSame([['fancy-map', $entry['commit']]], array_map(static fn (array $u): array => [$u['repo'], $u['reference']], $used));

        foreach ([[], ['coverage' => ['packages' => [], 'unmapped' => []]], ['coverage' => ['packages' => ['@particle-academy/fancy-query']]]] as $driver) {
            $this->assertNothingCredited((new MapRunner)->judge($driver, $fixture), 'no fancy-map code was seen to run');
        }
        $this->assertNothingCredited((new MapRunner)->judge($ran, ['candidate' => ['integrity' => 'sha512-other'] + $entry] + $fixture), 'packed integrity');
        $this->assertNothingCredited((new MapRunner)->judge($ran, []), 'no recorded candidate');
    }

    public function test_the_lane_records_only_the_credit_its_run_measured(): void
    {
        $entry = $this->entry();
        $measured = (new MapRunner)->judge(['version' => '0.3.0', 'coverage' => ['packages' => [MapPackages::NAME], 'unmapped' => []]], $this->built($entry))['used'];
        [$laneId] = $this->lane();
        $stack = ['instrument' => MapRunner::KIND, 'builder' => 'reference', 'reference' => MapRunner::REFERENCE, 'runtime' => 'php'];
        $record = fn (array $used): array => (fn (): array => $this->used($stack, ['used_packages' => $used]))->call(new RunLaneJob($laneId));

        $used = UsedPackages::ofLane($record($measured), $stack, 'reference');
        $this->assertSame([['fancy-map', $entry['commit']]], array_map(static fn (array $u): array => [$u['repo'], $u['reference']], $used));
        $this->assertSame([], $record([]));
        $this->assertSame([], UsedPackages::ofLane(null, $stack, 'reference'));

        $lane = ['runtime' => 'php', 'builder' => 'reference', 'reference' => MapRunner::REFERENCE];
        $this->assertTrue((new CoverageApplicability)->assess('fancy-map', (new LabTests)->findBySlug(MapBriefs::SLUG), [$lane])['can_load']);
    }

    public function test_a_fixture_changed_after_it_was_built_is_refused_and_credits_nothing(): void
    {
        $fixture = $this->built($this->entry());
        $ran = ['version' => '0.3.0', 'coverage' => ['packages' => [MapPackages::NAME], 'unmapped' => []]];
        foreach (['node_modules/@particle-academy/fancy-map/dist/index.js' => 'differs from its packed bytes', 'node_modules/leaflet/index.js' => 'changed after it was built',
            'dist/index.html' => 'changed after it was built', 'ssr.mjs' => 'changed after it was built'] as $file => $why) {
            $path = $fixture['dir'].'/'.$file;
            $before = File::get($path);
            File::append($path, '/* changed */');
            $this->assertNothingCredited((new MapRunner)->judge($ran, $fixture), $why);
            File::put($path, $before);
        }
        $this->assertCount(1, (new MapRunner)->judge($ran, $fixture)['used']);
    }

    public function test_another_commit_or_tarball_is_another_fixture(): void
    {
        $entry = $this->entry();
        $key = (new MapFixture)->key($entry);
        $this->assertSame($key, (new MapFixture)->key($entry));
        $this->assertNotSame($key, (new MapFixture)->key(['commit' => str_repeat('b', 40)] + $entry));
        $this->assertNotSame($key, (new MapFixture)->key(['integrity' => 'sha512-other'] + $entry));

        // One commit's build standing where another commit's belongs is refused, not reused.
        $other = ['commit' => str_repeat('b', 40)] + $entry;
        $built = $this->built($entry, (new MapFixture)->key(MapCandidate::verify($other)));
        File::put($built['dir'].'/.fixture.json', json_encode($built));
        $this->select($other);
        [$laneId, $test] = $this->lane();
        $this->assertRefused((new MapRunner)->run($laneId, $test), 'holds another candidate');
    }

    public function test_a_map_lane_is_not_credited_with_the_prism_browser(): void
    {
        $this->assertNotContains('prism-browser', array_column(UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'map']), 'repo'));
    }

    public function test_a_driver_that_fails_or_writes_nothing_is_an_error(): void
    {
        config(['lab.lanes.node' => PHP_BINARY]); // cannot run the driver, so no result is written
        $driver = (new MapRunner)->drive($this->root.'/run', $this->root.'/no-fixture');
        $this->assertStringContainsString('wrote no result', $driver['errors'][0]);
        $this->assertCount(count(MapChecks::names()), (new MapRunner)->judge($driver, [])['steps']);
        $this->assertSame([], array_filter(array_column((new MapRunner)->judge($driver, [])['steps'], 'pass')));
    }

    public function test_the_run_page_shows_a_map_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId, $test] = $this->lane();
        config(['lab.kit_site.root' => $this->root.'/kit-site']);
        $report = new KitSiteReport($test, Verdict::pass('ok'), ['steps' => [['index' => 0, 'call' => 'tiles', 'by' => 'browser', 'pass' => true, 'problems' => []]]], [], 'map');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);
        $files = [...MapRunner::FILES, 'screenshots/map.png', 'screenshots/theme-own_dark.png', 'screenshots/hostile.png'];
        foreach ($files as $file) {
            $path = $this->root.'/kit-site/runs/lane-'.$laneId.'/'.$file;
            File::ensureDirectoryExists(dirname($path));
            File::put($path, '{}');
        }

        $listing = KitRunArtifacts::dir($laneId)->listing();
        $this->assertSame([], $listing['unclassified']);
        $this->assertCount(count($files), $listing['files']);
        $data = KitRunArtifacts::forLane($laneId);
        $this->assertSame(['map', 'tiles'], [$data['kind'], $data['steps'][0]['call']]);
        $this->assertContains('app/Lab/Map', CliSurfaces::WRITERS);
        $this->assertContains('lanes/map', CliSurfaces::WRITERS);
    }

    // ----------------------------------------------------------------- helpers

    private function assertRefused(KitSiteReport $report, string $why): void
    {
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString($why, $report->structural->reasoning);
        $this->assertSame([], $report->toArray()['detail']['used_packages'] ?? []);
    }

    private function assertNothingCredited(array $judged, string $why): void
    {
        $this->assertSame([], $judged['used']);
        $this->assertStringContainsString($why, array_column($judged['failures'], 'detail', 'check')['provenance']);
    }

    private function select(?array $entry): void
    {
        File::put($this->root.'/candidates.json', json_encode($entry === null ? (object) [] : ['fancy-map' => $entry]));
    }

    /** @return array<string,mixed> a packed candidate, small but real enough for every byte check */
    private function entry(): array
    {
        $tar = $this->root.'/map/candidates/map.tar';
        $archive = new PharData($tar);
        $archive->addFromString('package/package.json', json_encode(['name' => MapPackages::NAME, 'version' => '0.3.0', 'type' => 'module']));
        $archive->addFromString('package/dist/index.js', 'export const map = true;');
        $archive->compress(Phar::GZ);
        unset($archive);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => MapPackages::NAME, 'commit' => str_repeat('a', 40),
            'tarball' => $tar.'.gz', 'version' => '0.3.0', 'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $tar.'.gz', true))];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/map/candidates'))->snapshot($entry);

        return $entry;
    }

    /** @return array<string,mixed> what MapFixture::ensure answers for a fixture holding this candidate */
    private function built(array $entry, string $key = 'unit'): array
    {
        $dir = $this->root.'/map/fixture/'.$key;
        $files = ['node_modules/leaflet/index.js' => 'export {};', 'dist/index.html' => '<title>map</title>', 'ssr.mjs' => 'export {};', 'app/scene.mjs' => 'export {};'];
        foreach (MapCandidate::files($entry) as $path => $bytes) {
            $files['node_modules/'.MapPackages::NAME.'/'.$path] = $bytes;
        }
        $files['package-lock.json'] = $files['node_modules/.package-lock.json'] = json_encode(['packages' => ['node_modules/'.MapPackages::NAME => ['version' => '0.3.0', 'integrity' => $entry['integrity']]]]);
        foreach ($files as $path => $bytes) {
            File::ensureDirectoryExists(dirname($dir.'/'.$path));
            File::put($dir.'/'.$path, $bytes);
        }
        $hashes = Closure::bind(static fn (): array => MapFixture::hashes($dir, $entry), null, MapFixture::class)();

        return ['dir' => $dir, 'candidate' => $entry, 'hashes' => $hashes];
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config = ['runtime' => 'php', 'builder' => 'reference', 'reference' => MapRunner::REFERENCE], string $policy = 'checks'): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug(MapBriefs::SLUG);
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug(MapBriefs::SLUG);
        }

        return [(new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy)['lanes'][0]['id'], LabTest::fromRow($row)];
    }
}
