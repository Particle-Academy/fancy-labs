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
use App\Lab\LaravelJobs\LaravelJobsBriefs;
use App\Lab\LaravelJobs\LaravelJobsChecks;
use App\Lab\LaravelJobs\LaravelJobsPackages;
use App\Lab\LaravelJobs\LaravelJobsRunner;
use App\Lab\LaravelJobs\LaravelJobsScenarios;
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
 * `laravel-jobs`: particle-academy/laravel-jobs in a REAL Laravel host (the
 * starter kit, the candidate, and the host half a consumer writes, the overlay
 * lanes/laravel-jobs/host), with @particle-academy/job-board's JobsClient
 * driven at it over HTTP. Moved from laravel-jobs-reference (owner,
 * 2026-11-19: "it should be a lab, not a separate app").
 *
 * The runs under tests/Fixtures/laravel-jobs are REAL captures
 * (LaravelJobsRunner::capture): `good` at the released candidates, and one per
 * deliberately broken host, each built on a copy of a candidate with ONE patch
 * (named in the fixture's `sabotage`). Three are the package's historical
 * defects as they shipped (pre-0.3.0 gate, pre-0.4.0 identity, pre-0.5.0
 * dispatch) and one is a wrong client URL. Each fails exactly its step, the
 * good one none: a check that passes every host proves nothing. Every step also
 * has a mutant that fails exactly it.
 *
 * The run itself is the benchmark (`lab:run laravel-jobs-host-v1 --review-policy=checks`).
 */
final class LaravelJobsBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_the_real_good_run_passes_every_step(): void
    {
        $out = LaravelJobsChecks::evaluate($this->real('good'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(LaravelJobsChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(LaravelJobsChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_good_run_is_a_real_capture_of_every_scenario_and_the_client(): void
    {
        $run = $this->real('good');
        $this->assertSame('none', $run['sabotage']);
        $this->assertTrue($run['fixture_visible']);
        $this->assertSame(LaravelJobsScenarios::inProcess(), array_keys($run['inproc']['scenarios']));
        $this->assertSame(LaravelJobsScenarios::load()['live']['client_methods'], array_keys($run['http']['routes']));
        $this->assertSame('0.5.0', $run['inproc']['versions']['laravel-jobs']['changelog']);
        $this->assertSame('0.5.0', $run['http']['version']);
        $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+$#', $run['base']);
        // The uncaught listener really ran: its throw reached the caller, and the row survived it.
        $this->assertSame('RuntimeException: '.LaravelJobsScenarios::load()['uncaught_listener_message'], $run['inproc']['scenarios']['isolation-uncaught']['threw']);
    }

    /** @return array<string, array{0:string, 1:list<string>}> */
    public static function brokenHosts(): array
    {
        return [
            // Defect 1, laravel-jobs < 0.3.0: EmployerGate as v0.2.0 shipped it.
            'the gate fails open on a narrowed select' => ['gate-fails-open', ['publish-gate']],
            // Defect 2, laravel-jobs < 0.4.0: CandidateResolver and the published config as v0.3.0 shipped them.
            'a caller-supplied user_id is an identity' => ['input-user-id', ['candidate-identity']],
            // Defect 3, laravel-jobs < 0.5.0: ApplicationSubmitted without ShouldDispatchAfterCommit.
            'the event fires inside the transaction' => ['dispatch-in-transaction', ['listener-isolation']],
            // job-board with one JobsClient path changed (withdraw).
            'the client builds a URL the package does not serve' => ['client-url-drift', ['route-agreement']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('brokenHosts')]
    public function test_a_deliberately_broken_host_fails_exactly_its_step(string $fixture, array $expected): void
    {
        $run = $this->real($fixture);
        $this->assertNotSame('none', $run['sabotage'], 'a broken-host fixture names its patch');

        $this->assertSame($expected, $this->failed(LaravelJobsChecks::evaluate($run)));
    }

    /**
     * Each mutant breaks one fact the run recorded, and must fail exactly the
     * steps named. They pin the checks themselves, not the host.
     *
     * @return array<string, array{0:list<string>, 1:callable}>
     */
    public static function mutants(): array
    {
        return [
            'the spoofed query answered 200' => [['candidate-identity'], static function (array &$r): void {
                $r['http']['spoofing']['query']['status'] = 200;
            }],
            'resume_path in a 401 body' => [['candidate-identity'], static function (array &$r): void {
                $r['http']['spoofing']['query']['body'] = '{"message":"no","resume_path":"x"}';
            }],
            'a secret in an unauthenticated body' => [['candidate-identity'], static function (array &$r): void {
                $r['inproc']['scenarios']['identity-secrets']['body'] = '{"data":[{"contact_phone":"555-0100"}]}';
            }],
            'the 401 says how to spoof' => [['candidate-identity'], static function (array &$r): void {
                $r['http']['spoofing']['anonymous']['body'] = '{"message":"Authenticate the request or supply user_id."}';
            }],
            'an anonymous withdraw that withdrew' => [['candidate-identity'], static function (array &$r): void {
                $r['inproc']['scenarios']['identity-withdraw']['row_status'] = 'withdrawn';
            }],
            'a 403 where a 404 is required' => [['resume-access'], static function (array &$r): void {
                $r['inproc']['scenarios']['resume-stranger']['status'] = 403;
            }],
            'the storage route served the resume' => [['resume-access'], static function (array &$r): void {
                $r['inproc']['scenarios']['resume-not-public']['storage_route_status'] = 200;
            }],
            'a route-agreement 404' => [['route-agreement'], static function (array &$r): void {
                $r['http']['routes']['closePosting']['status'] = 404;
            }],
            'a route that errored' => [['route-agreement'], static function (array &$r): void {
                $r['http']['routes']['apply']['status'] = 500;
            }],
            'the canary answered 200' => [['route-agreement'], static function (array &$r): void {
                $r['http']['canary']['status'] = 200;
            }],
            'a narrowed pending employer allowed' => [['publish-gate'], static function (array &$r): void {
                $r['inproc']['scenarios']['gate-narrowed-pending']['allows'] = true;
            }],
            'a narrowed approved employer locked out' => [['publish-gate'], static function (array &$r): void {
                $r['inproc']['scenarios']['gate-narrowed-approved']['allows'] = false;
            }],
            'the narrowed employer still has the column' => [['publish-gate'], static function (array &$r): void {
                $r['inproc']['scenarios']['gate-narrowed-pending']['narrowed_has_column'] = true;
            }],
            'the candidate was notified too' => [['events-wire'], static function (array &$r): void {
                $r['inproc']['scenarios']['events-notify']['sent'][] = 'App\Models\User#1 => App\Notifications\ApplicationReceived';
            }],
            'the mail carries the cover letter' => [['events-wire'], static function (array &$r): void {
                $r['inproc']['scenarios']['events-notify']['mail'] .= ' Please hire me.';
            }],
            'the listener is not registered' => [['events-wire'], static function (array &$r): void {
                $r['inproc']['scenarios']['events-registered']['listeners'] = [];
            }],
            'a throwing listener destroyed the row' => [['listener-isolation'], static function (array &$r): void {
                $r['inproc']['scenarios']['isolation-uncaught']['row_exists'] = false;
            }],
            'the uncaught listener never ran' => [['listener-isolation'], static function (array &$r): void {
                $r['inproc']['scenarios']['isolation-uncaught']['threw'] = null;
            }],
            'a dead mail server reached the candidate' => [['listener-isolation'], static function (array &$r): void {
                $r['inproc']['scenarios']['isolation-dead-mail']['threw'] = 'RuntimeException: smtp is down';
            }],
            'the board lists the draft' => [['public-board'], static function (array &$r): void {
                $r['http']['board']['list']['slugs'][] = LaravelJobsScenarios::load()['live']['draft_slug'];
            }],
            'an unknown slug is a 500' => [['public-board'], static function (array &$r): void {
                $r['http']['board']['unknown']['status'] = 500;
            }],
            '/up is a 500' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['status'] = 500;
            }],
            // Measured while building the lane: PHP's server answered 200 with a
            // fatal error's text when server.php ran from the wrong directory.
            '/up is a 200 that is not the health answer' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['health_page'] = false;
            }],
            'no job-board version recorded' => [['versions'], static function (array &$r): void {
                $r['http']['version'] = null;
            }],
            'a scenario never observed' => [['resume-access'], static function (array &$r): void {
                unset($r['inproc']['scenarios']['resume-guest']);
            }],
        ];
    }

    /** @param list<string> $steps */
    #[DataProvider('mutants')]
    public function test_each_mutant_fails_exactly_its_step(array $steps, callable $mutate): void
    {
        $run = $this->real('good');
        $mutate($run);

        $this->assertSame($steps, $this->failed(LaravelJobsChecks::evaluate($run)));
    }

    public function test_every_step_is_failed_alone_by_some_mutant(): void
    {
        $alone = [];
        foreach (self::mutants() as [$steps]) {
            if (count($steps) === 1) {
                $alone[] = $steps[0];
            }
        }

        $this->assertSame(LaravelJobsChecks::STEPS, array_values(array_intersect(LaravelJobsChecks::STEPS, $alone)));
    }

    public function test_unknown_is_never_a_pass_and_never_a_fail(): void
    {
        // The canary cannot see a 404: route-agreement is unknown, not failed.
        $run = $this->real('good');
        $run['http']['canary']['status'] = 200;
        $out = LaravelJobsChecks::evaluate($run);
        $step = $this->step($out, 'route-agreement');
        $this->assertFalse($step['pass']);
        $this->assertTrue($step['unknown']);
        $this->assertTrue(LaravelJobsChecks::onlyUnknown($out['failures']));

        // The server is not reading the seeded database: every live step is unknown.
        $run = $this->real('good');
        $run['fixture_visible'] = false;
        $out = LaravelJobsChecks::evaluate($run);
        $this->assertSame(['candidate-identity', 'public-board', 'route-agreement'], $this->failed($out));
        $this->assertTrue(LaravelJobsChecks::onlyUnknown($out['failures']));

        // ...but a real in-process failure in a live step is still a failure.
        $run['inproc']['scenarios']['identity-query']['status'] = 200;
        $out = LaravelJobsChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'candidate-identity')['unknown']);
        $this->assertFalse(LaravelJobsChecks::onlyUnknown($out['failures']));
    }

    public function test_a_capture_error_fails_and_an_empty_run_passes_nothing(): void
    {
        $run = $this->real('good');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertNotSame([], LaravelJobsChecks::evaluate($run)['failures']);

        $out = LaravelJobsChecks::evaluate([]);
        $this->assertSame(LaravelJobsChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    // --------------------------------------------------- the script and brief

    public function test_the_script_names_every_step_and_the_brief_names_every_check_in_order(): void
    {
        $doc = LaravelJobsScenarios::load();
        $this->assertSame('laravel-jobs-reference', $doc['source']['repo']);
        $this->assertSame(['publish-gate', 'candidate-identity', 'events-wire', 'listener-isolation', 'resume-access'], array_keys($doc['steps']));
        $ids = LaravelJobsScenarios::inProcess();
        $this->assertSame(array_values(array_unique($ids)), $ids);
        $this->assertCount(12, $doc['live']['client_methods']);
        $this->assertSame(['resume_path', 'contact_email', 'contact_phone', 'cover_letter'], array_keys($doc['secrets']));

        $brief = LaravelJobsBriefs::find('laravel-jobs-host-v1');
        preg_match_all('/^- ([a-z-]+):/m', $brief['structural'], $named);
        $this->assertSame(LaravelJobsChecks::STEPS, $named[1]);
    }

    // -------------------------------------------------- candidates and host

    public function test_the_lab_knows_where_each_package_goes(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-jobs', 'repo' => 'laravel-jobs'],
            (new CandidateInstaller)->resolve('laravel-jobs'));
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/job-board', 'repo' => 'job-board'],
            (new CandidateInstaller)->resolve('job-board'));
        $this->assertSame(['laravel-jobs', 'job-board'], array_keys(LaravelJobsPackages::all()));
        $this->assertSame(['laravel-jobs', 'job-board'], LaravelJobsRunner::MUST_LOAD);
        $this->assertSame(rtrim((string) config('lab.laravel_jobs.root'), '/\\').'/candidates', (new SidecarCandidates)->root('job-board'));
    }

    public function test_the_host_refuses_without_the_candidate_and_keys_on_its_commit_and_its_overlay(): void
    {
        $root = $this->tempDir();
        // Only keying is exercised here: this checkout supplies a fixed Git
        // HEAD without requiring a sibling starter checkout in a worktree/CI.
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.kit_site.starter' => base_path()]);
        $host = SidecarHost::forLaravelJobs($root);
        $this->assertSame('laravel-jobs', $host->repo());

        try {
            $host->ensure();
            $this->fail('built a host with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate laravel-jobs', $e->getMessage());
        }

        $state = static fn (string $commit): string => (string) json_encode(['laravel-jobs' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-jobs', 'kind' => 'host-path',
            'path' => $root.'/tree', 'commit' => $commit, 'version' => '0.5.0']]);
        File::put($root.'/lab-candidates.json', $state(str_repeat('a', 40)));
        $a = SidecarHost::forLaravelJobs($root)->key();
        File::put($root.'/lab-candidates.json', $state(str_repeat('b', 40)));
        $this->assertNotSame($a, SidecarHost::forLaravelJobs($root)->key());

        // The overlay is the host's half a consumer writes; it is part of the key.
        $files = array_keys(SidecarHost::forLaravelJobs($root)->overlayFiles());
        foreach (['app/Providers/JobsBindingsProvider.php', 'app/Listeners/NotifyEmployerOfApplication.php', 'app/Models/Employer.php',
            'app/Http/Controllers/ResumeDownloadController.php', 'config/laravel-jobs.php', 'database/seeders/LiveServeSeeder.php'] as $file) {
            $this->assertContains($file, $files);
        }
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) SidecarHost::forLaravelJobs($root)->overlayHash());
        // A host with no overlay keys exactly as it always did.
        $this->assertNull(SidecarHost::forHttpGuard($root)->overlayHash());
        $this->assertSame([], SidecarHost::forHttpGuard($root)->overlayFiles());
    }

    public function test_the_host_overlay_keeps_gating_off_and_leaves_the_input_user_id_option_to_the_package(): void
    {
        $config = require base_path('lanes/laravel-jobs/host/config/laravel-jobs.php');
        $this->assertNull($config['employer_gate']['column']);
        // As laravel-jobs-reference published it: the option is absent, so the
        // host gets the PACKAGE's default. That is what made defect 2 a default.
        $this->assertArrayNotHasKey('allow_input_user_id', $config);
    }

    public function test_the_runner_refuses_without_the_candidates(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.laravel_jobs.root' => $root]);
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => LaravelJobsRunner::REFERENCE], 'checks');

        $report = (new LaravelJobsRunner(SidecarHost::forLaravelJobs($root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate laravel-jobs', $report->structural->reasoning);
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_brief_is_a_laravel_jobs_test_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('laravel-jobs', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(LaravelJobsRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(LaravelJobsRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertContains(LaravelJobsRunner::KIND, RunLaneJob::SELF_CREDITING_NPM);

        $test = (new LabTests)->findBySlug('laravel-jobs-host-v1');
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'laravel-jobs', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, LaravelJobsRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        $this->assertSame('approved', (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases laravel-jobs and job-board')['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => LaravelJobsRunner::REFERENCE], 'model');
        $report = (new LaravelJobsRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('laravel-jobs', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new LaravelJobsRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_a_laravel_jobs_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'laravel-jobs']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_laravel_jobs_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => LaravelJobsRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('laravel-jobs-host-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'publish-gate', 'by' => 'lab', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'laravel-jobs');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (LaravelJobsRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(LaravelJobsRunner::FILES), $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('laravel-jobs', $data['kind']);
            $this->assertSame('publish-gate', $data['steps'][0]['call']);
            $this->assertStringStartsWith('A scripted host and a scripted client', $report->toArray()['semantic']['reasoning']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/LaravelJobs', CliSurfaces::WRITERS);
        $this->assertContains('lanes/laravel-jobs', CliSurfaces::WRITERS);
        $this->assertArrayHasKey('laravel-jobs-host', CliSurfaces::ARTIFACTS);
    }

    public function test_garbage_collection_counts_the_lane_as_a_build_cache(): void
    {
        $this->assertContains('app/laravel-jobs', LabGc::USAGE['Build caches']);
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array<string,mixed> */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/laravel-jobs/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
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
        $row = (new LabTests)->findBySlug('laravel-jobs-host-v1');
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug('laravel-jobs-host-v1');
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): SidecarHost
    {
        return new class(null, 'laravel-jobs', 'lab.laravel_jobs.root') extends SidecarHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/laravel-jobs-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
