<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\FunLab\FunLabBriefs;
use App\Lab\FunLab\FunLabChecks;
use App\Lab\FunLab\FunLabFixture;
use App\Lab\FunLab\FunLabHost;
use App\Lab\FunLab\FunLabPackages;
use App\Lab\FunLab\FunLabRunner;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

/**
 * `fun-lab`: a gamification quest played through the candidate
 * laravel-fun-lab, installed into the starter kit as a consumer installs it.
 * One season of three players: a catalog of metrics, levels, a weighted group,
 * level achievements and a one-off prize; a veteran with months-old XP; a week
 * of play; the boards, the progress bars and the analytics a host would show.
 *
 * The two driver results under tests/Fixtures/fun-lab are REAL runs of
 * lanes/fun-lab/quest.php: the 0.8.0 candidate (the release this benchmark was
 * built for) and the published 0.7.0, whose weekly board ranked the veteran
 * first on lifetime XP, whose progress bar went negative, whose per-player
 * analytics counted every player, and which served a period board with the
 * event log off. The second is the proof the checks can tell the difference;
 * a check that passes both proves nothing.
 *
 * The run itself is the benchmark (`lab:run fun-lab-quest-v1 --review-policy=checks`).
 */
final class FunLabBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_the_real_0_8_0_run_passes_every_step(): void
    {
        $out = FunLabChecks::evaluate($this->real('0.8.0'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(FunLabChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(FunLabChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_real_0_7_0_run_fails_on_exactly_the_defects_0_8_0_fixes(): void
    {
        $out = FunLabChecks::evaluate($this->real('0.7.0'));

        $failed = array_values(array_map(static fn (array $s): string => $s['call'], array_filter($out['steps'], static fn (array $s): bool => ! $s['pass'])));
        $this->assertSame([
            'weekly-board-on-earned-xp',
            'weekly-metric-board-on-earned-xp',
            'progress-never-negative',
            'period-board-refused-without-the-log',
            'analytics-for-one-player',
        ], $failed);
    }

    public function test_a_step_the_driver_never_observed_fails_and_a_driver_error_fails(): void
    {
        $run = $this->real('0.8.0');
        unset($run['observations']['prize-inventory']);
        $out = FunLabChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'prize-inventory')['pass']);
        $this->assertStringContainsString('never observed', implode(' ', $this->step($out, 'prize-inventory')['problems']));

        $run = $this->real('0.8.0');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertNotSame([], FunLabChecks::evaluate($run)['failures']);
    }

    public function test_a_wrong_value_fails_only_its_own_step(): void
    {
        $run = $this->real('0.8.0');
        $run['observations']['progress-from-the-level-floor']['progress_percentage'] = 75.5;

        $out = FunLabChecks::evaluate($run);
        $failed = array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call');
        $this->assertSame(['progress-from-the-level-floor'], array_values($failed));
    }

    public function test_the_run_must_name_the_version_it_installed(): void
    {
        $run = $this->real('0.8.0');
        $run['version'] = '';

        $this->assertFalse($this->step(FunLabChecks::evaluate($run), 'candidate-loaded')['pass']);
    }

    // ------------------------------------------------------ the twins' seasons

    public function test_the_real_node_and_python_seasons_pass_every_step_by_their_runtime(): void
    {
        foreach (['node', 'python'] as $runtime) {
            $out = FunLabChecks::evaluate($this->real("{$runtime}-0.1.0"), $runtime, 14);

            $this->assertSame([], $out['failures'], $runtime);
            $this->assertSame(array_fill(0, count(FunLabChecks::STEPS), $runtime), array_column($out['steps'], 'by'));
            $this->assertSame(range(14, 14 + count(FunLabChecks::STEPS) - 1), array_column($out['steps'], 'index'));
        }
    }

    public function test_a_twin_must_name_the_commit_it_ran_not_a_hash_of_something_else(): void
    {
        $run = $this->real('node-0.1.0');
        $run['reference'] = 'dev-main';

        $out = FunLabChecks::evaluate($run, 'node');
        $this->assertFalse($this->step($out, 'candidate-loaded')['pass']);
        $this->assertSame('node:candidate-loaded', $out['failures'][0]['check']);
    }

    public function test_the_node_twin_is_credited_at_the_packed_commit_only_when_the_installed_tarball_is_the_packed_one(): void
    {
        $dir = $this->tempDir();
        $candidate = ['name' => '@particle-academy/fancy-fun-lab', 'commit' => str_repeat('c', 40), 'integrity' => 'sha512-packed', 'version' => '0.1.0'];
        File::put($dir.'/package-lock.json', json_encode(['packages' => ['node_modules/@particle-academy/fancy-fun-lab' => ['version' => '0.1.0', 'integrity' => 'sha512-packed']]]));
        File::ensureDirectoryExists($dir.'/node_modules/@particle-academy/fancy-fun-lab');
        File::put($dir.'/node_modules/@particle-academy/fancy-fun-lab/package.json', json_encode(['name' => '@particle-academy/fancy-fun-lab', 'version' => '0.1.0']));

        $used = FunLabFixture::credit($dir, $candidate, '0.1.0');
        $this->assertSame([['fancy-fun-lab-js', 'npm', '0.1.0', str_repeat('c', 40)]],
            array_map(static fn (array $u): array => [$u['repo'], $u['ecosystem'], $u['version'], $u['reference']], $used));

        try {
            FunLabFixture::credit($dir, $candidate, '0.0.9');
            $this->fail('credited a twin that ran another version than the one installed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('0.0.9', $e->getMessage());
        }

        File::put($dir.'/package-lock.json', json_encode(['packages' => ['node_modules/@particle-academy/fancy-fun-lab' => ['version' => '0.1.0', 'integrity' => 'sha512-other']]]));
        $this->expectException(RuntimeException::class);
        FunLabFixture::credit($dir, $candidate, '0.1.0');
    }

    public function test_the_python_twin_is_credited_only_at_the_candidate_commit_it_reported(): void
    {
        $commit = (string) $this->real('python-0.1.0')['distributions'][0]['commit'];
        $report = PythonBehaviourFixture::report($this->tempDir(), 'fancy-fun-lab', $commit, 'fancy-fun-lab-py');
        $report['measurement']['scope'] = 'judged-steps';

        $used = FunLabRunner::creditPython($report, ['name' => 'fancy-fun-lab', 'commit' => $commit, 'version' => '1.2.3']);
        $this->assertSame([['fancy-fun-lab-py', 'pypi', $commit]], array_map(static fn (array $u): array => [$u['repo'], $u['ecosystem'], $u['reference']], $used));

        $this->assertSame([], FunLabRunner::creditPython($report, ['name' => 'fancy-fun-lab', 'commit' => str_repeat('d', 40), 'version' => '0.1.0']),
            'a season that ran another commit than the candidate must not be credited to the candidate');
        $this->assertSame([], FunLabRunner::creditPython($report, ['name' => 'fancy-fun-lab', 'commit' => $commit, 'version' => '0.1.0']), 'A version mismatch also refuses.');
    }

    public function test_the_runner_refuses_without_the_python_candidate_or_the_node_fixture(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => FunLabRunner::REFERENCE], 'checks');

        $report = (new FunLabRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-fun-lab-py', $report->structural->reasoning);

        try {
            (new FunLabFixture($root))->ensure();
            $this->fail('built a Node fixture with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-fun-lab-js', $e->getMessage());
        }
    }

    // -------------------------------------------------- candidates and host

    public function test_the_lab_knows_laravel_fun_lab_goes_only_into_the_host(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-fun-lab', 'repo' => 'laravel-fun-lab'],
            (new CandidateInstaller)->resolve('laravel-fun-lab'));
        $this->assertSame(['laravel-fun-lab'], FunLabPackages::hostRepos());
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-fun-lab', 'repo' => 'fancy-fun-lab-js'],
            (new CandidateInstaller)->resolve('fancy-fun-lab-js'));
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-fun-lab', 'repo' => 'fancy-fun-lab-py'],
            (new CandidateInstaller)->resolve('fancy-fun-lab-py'));
        $this->assertSame(['fancy-fun-lab-js'], FunLabPackages::fixtureRepos());
        $this->assertSame(['fancy-fun-lab-py'], FunLabPackages::venvRepos());
        $this->assertSame(['laravel-fun-lab', 'fancy-fun-lab-js', 'fancy-fun-lab-py'], FunLabRunner::MUST_LOAD);
    }

    public function test_the_host_refuses_without_the_candidate_and_keys_on_what_it_installs(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        $host = new FunLabHost($root);

        try {
            $host->ensure();
            $this->fail('built a host with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate laravel-fun-lab', $e->getMessage());
        }

        $state = ['laravel-fun-lab' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-fun-lab', 'kind' => 'host-path',
            'path' => $root.'/tree-a', 'commit' => str_repeat('a', 40), 'version' => '0.8.0']];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertSame(['laravel-fun-lab'], array_keys($host->candidates()));

        $state['laravel-fun-lab']['commit'] = str_repeat('b', 40);
        File::put($root.'/lab-candidates.json', json_encode($state));
        $first = (new FunLabHost($root))->labCandidatesRecord();
        $this->assertSame(str_repeat('b', 40), $first['laravel-fun-lab']['commit']);
    }

    public function test_the_candidate_is_required_at_its_release_version(): void
    {
        $this->assertSame('dev-main as 0.8.0', FunLabHost::requireConstraint('laravel-fun-lab', ['version' => '0.8.0']));
        $this->assertSame('dev-main', FunLabHost::requireConstraint('laravel-fun-lab', ['version' => null]));
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_brief_is_a_fun_lab_test_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('fun-lab', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(FunLabRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(FunLabRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);

        $brief = FunLabBriefs::find('fun-lab-quest-v1');
        $test = (new LabTests)->findBySlug($brief['slug']);
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'fun-lab', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, FunLabRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        $approved = (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases laravel-fun-lab 0.8.0');
        $this->assertSame('approved', $approved['status']);
    }

    public function test_the_twins_amendment_drafts_a_revision_only_once_the_test_has_run_and_an_agent_may_approve_it(): void
    {
        $migration = require database_path('migrations/2026_11_17_000200_amend_fun_lab_twins.php');

        // Never run: the words stay as they are (a fresh install, this suite).
        $migration->up();
        $this->assertStringNotContainsString('Node', (string) (new LabTests)->findBySlug('fun-lab-quest-v1')['brief']);

        $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => FunLabRunner::REFERENCE], 'checks');
        $migration->up();
        $amended = (new LabTests)->findBySlug('fun-lab-quest-v1');
        $this->assertSame('awaiting_approval', $amended['status']);
        $this->assertStringContainsString('fancy-fun-lab (Python)', (string) $amended['brief']);
        $this->assertStringContainsString('Each twin\'s run records its version and the commit it loaded.', (string) $amended['structural']);
        $this->assertSame(1, DB::table('lab_test_amendments')->where('slug', 'fun-lab-quest-v1')->count());

        $migration->up();
        $this->assertSame(1, DB::table('lab_test_amendments')->where('slug', 'fun-lab-quest-v1')->count(), 'the amendment runs once');

        $this->assertSame('approved', (new LabTests)->approveAsAgent((int) $amended['id'], 'claude fancy', 'fun-lab twins lanes')['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => FunLabRunner::REFERENCE], 'model');
        $report = (new FunLabRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('fun-lab', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new FunLabRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_a_fun_lab_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'fun-lab']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_fun_lab_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => FunLabRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('fun-lab-quest-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'catalog-setup', 'by' => 'php', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'fun-lab');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (FunLabRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(FunLabRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('fun-lab', $data['kind']);
            $this->assertSame('catalog-setup', $data['steps'][0]['call']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/FunLab', CliSurfaces::WRITERS);
        $this->assertContains('lanes/fun-lab', CliSurfaces::WRITERS);
    }

    // ----------------------------------------------------------------- helpers

    /** @return array<string,mixed> */
    private function real(string $version): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/fun-lab/quest-result-{$version}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array{steps: list<array<string,mixed>>} $out
     * @return array<string,mixed> */
    private function step(array $out, string $call): array
    {
        foreach ($out['steps'] as $step) {
            if ($step['call'] === $call) {
                return $step;
            }
        }
        $this->fail("no step {$call}");
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('fun-lab-quest-v1');
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug('fun-lab-quest-v1');
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): FunLabHost
    {
        return new class extends FunLabHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/fun-lab-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
