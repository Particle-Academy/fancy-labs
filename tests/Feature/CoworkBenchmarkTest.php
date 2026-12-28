<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\Cowork\CoworkBriefs;
use App\Lab\Cowork\CoworkChecks;
use App\Lab\Cowork\CoworkFixture;
use App\Lab\Cowork\CoworkPackages;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\Cowork\SocketServer;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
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
 * `cowork`: two headless browser peers share one live UI through
 * agent-integrations' co-work client and fancy-query's socket, over the
 * starter kit with fancy-cowork-php, over Genie's WebSockets service.
 *
 * What is tested here is the lab's side: the checks that judge a run, where
 * the candidates come from, the fixture, the host and the wiring. The run
 * itself is the benchmark (`lab:run cowork-laravel-v1 --review-policy=checks`).
 */
final class CoworkBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_a_run_where_every_scenario_behaves_passes_every_step(): void
    {
        $out = CoworkChecks::evaluate($this->goodRun());

        $this->assertSame([], $out['failures']);
        $this->assertSame(CoworkChecks::STEPS, array_column($out['steps'], 'call'));
    }

    /** @return iterable<string, array{0: callable(array): array, 1: string}> */
    public static function breakages(): iterable
    {
        yield 'a fresh install allowed a start' => [fn (array $r) => self::set($r, 'nothing-until-configured', 'start', ['status' => 201, 'reason' => null]), 'nothing-until-configured'];
        yield 'doctor exited 0 with nothing bound' => [fn (array $r) => self::set($r, 'nothing-until-configured', 'doctor', ['exit' => 0, 'output' => 'identify members authorize config']), 'nothing-until-configured'];
        yield 'doctor did not name config' => [fn (array $r) => self::set($r, 'nothing-until-configured', 'doctor', ['exit' => 1, 'output' => 'identify members authorize']), 'nothing-until-configured'];
        yield 'none showed the indicator' => [fn (array $r) => self::set($r, 'consent-none', 'indicator', ['subject' => true, 'peer' => false]), 'consent-none'];
        yield 'notify hid the indicator' => [fn (array $r) => self::set($r, 'consent-notify', 'indicator', ['subject' => true, 'peer' => false]), 'consent-notify'];
        yield 'accept admitted before consent' => [fn (array $r) => self::set($r, 'consent-accept', 'join_before', ['status' => 200, 'reason' => null]), 'consent-accept'];
        yield 'the subject never saw the peer' => [fn (array $r) => self::set($r, 'consent-notify', 'peers_seen', 1), 'consent-notify'];
        yield 'keystrokes reached the page while blocked' => [fn (array $r) => self::deep($r, 'ranked-precedence', ['while_blocked', 'typed_landed'], true), 'ranked-precedence'];
        yield 'a click reached the page while blocked' => [fn (array $r) => self::deep($r, 'ranked-precedence', ['while_blocked', 'click_landed'], true), 'ranked-precedence'];
        yield 'pointer movement was blocked' => [fn (array $r) => self::deep($r, 'ranked-precedence', ['while_blocked', 'moved'], false), 'ranked-precedence'];
        yield 'the blocked user sent an intent' => [fn (array $r) => self::deep($r, 'ranked-precedence', ['while_blocked', 'user_intents_sent'], 1), 'ranked-precedence'];
        yield 'handed back early' => [fn (array $r) => self::deep($r, 'ranked-precedence', ['just_before', 'typed_landed'], true), 'ranked-precedence'];
        yield 'never handed back' => [fn (array $r) => self::deep($r, 'ranked-precedence', ['just_after', 'typed_landed'], false), 'ranked-precedence'];
        yield 'the block was the wrong length' => [fn (array $r) => self::set($r, 'ranked-precedence', 'blocked_until', 1_000 + 3_000 + 900), 'ranked-precedence'];
        yield 'no re-block' => [fn (array $r) => self::deep($r, 'ranked-precedence', ['reblock', 'typed_landed'], true), 'ranked-precedence'];
        yield 'the admin write did not land' => [fn (array $r) => self::set($r, 'ranked-precedence', 'landed', false), 'ranked-precedence'];
        yield 'the follower stayed put' => [fn (array $r) => self::set($r, 'follow-leader', 'follower_route', '/'), 'follow-leader'];
        yield 'the follower kept following' => [fn (array $r) => self::set($r, 'follow-leader', 'unfollowed_route', '/elsewhere'), 'follow-leader'];
        yield 'driving landed with no grant' => [fn (array $r) => self::set($r, 'drive-needs-control', 'landed_before_grant', true), 'drive-needs-control'];
        yield 'no drive ability was allowed' => [fn (array $r) => self::set($r, 'drive-needs-control', 'without_drive', ['status' => 202, 'reason' => null]), 'drive-needs-control'];
        yield 'a cursor crossed routes' => [fn (array $r) => self::set($r, 'independent-views', 'cursor_seen_apart', true), 'independent-views'];
        yield 'mirrored 1: shared field accepted but never applied' => [fn (array $r) => self::deep($r, 'mirrored-textarea', ['shared', 'admin_to_bob'], ['typed_final' => 'alpha from admin', 'final_accepted' => true, 'applied' => false, 'receiver_value' => '']), 'shared-field-textarea'];
        yield 'mirrored 1: final typed value never posted' => [fn (array $r) => self::deep($r, 'mirrored-contenteditable', ['shared', 'bob_to_admin'], ['typed_final' => 'x', 'final_accepted' => false, 'applied' => true, 'receiver_value' => 'x']), 'shared-field-contenteditable'];
        yield 'mirrored 2: bob not blocked' => [fn (array $r) => self::deep($r, 'mirrored-textarea', ['ranking', 'typed_landed'], true), 'session-scope-ranking'];
        yield 'mirrored 2: no data-cowork-blocked' => [fn (array $r) => self::deep($r, 'mirrored-textarea', ['ranking', 'blocked_attr'], null), 'session-scope-ranking'];
        yield 'mirrored 2: server accepted the blocked intent' => [fn (array $r) => self::deep($r, 'mirrored-textarea', ['ranking', 'bob_zz_accepted'], 2), 'session-scope-ranking'];
        yield 'mirrored 3: late join unseen' => [fn (array $r) => self::deep($r, 'mirrored-textarea', ['late', 'seen_ms'], null), 'late-join-seen'];
        yield 'early channel lost the first peer' => [fn (array $r) => self::deep($r, 'mirrored-textarea', ['early', 'later_peer_lists_first'], false), 'early-joined-channel'];
        yield 'mirrored 4: abandoned session stays live' => [fn (array $r) => self::set($r, 'mirrored-expiry', 'ended_after_ms', null), 'starter-leaves-session-expires'];
        yield 'session restarts on a re-render' => [fn (array $r) => self::deep($r, 'mirrored-textarea', ['inline', 'starts'], ['admin' => 3, 'bob' => 1]), 'inline-objects-stable'];
        yield 'mutual follow refused' => [fn (array $r) => self::deep($r, 'mirrored-textarea', ['mutual', 'follow'], ['admin' => ['status' => 200], 'bob' => ['status' => 403, 'reason' => 'cowork.denied.membership']]), 'mutual-follow-same-route'];
        yield 'cursors never showed at all' => [fn (array $r) => self::set($r, 'independent-views', 'cursor_seen_together', false), 'independent-views'];
        yield 'a cursor sample never arrived' => [fn (array $r) => self::set($r, 'independent-views', 'latency', ['samples' => 20, 'arrived' => 19, 'p50_ms' => 1751, 'p95_ms' => 1846]), 'independent-views'];
        yield 'too few cursor samples' => [fn (array $r) => self::set($r, 'independent-views', 'latency', ['samples' => 5, 'arrived' => 5, 'p50_ms' => 1751, 'p95_ms' => 1846]), 'independent-views'];
        yield 'cursor p95 over budget' => [fn (array $r) => self::set($r, 'independent-views', 'latency', ['samples' => 20, 'arrived' => 20, 'p50_ms' => 1751, 'p95_ms' => CoworkChecks::CURSOR_P95_MS + 1]), 'independent-views'];
        yield 'a masked value on the wire' => [fn (array $r) => self::set($r, 'masked-fields', 'secrets_on_wire', ['pin in mia websocket sent']), 'masked-fields'];
        yield 'a masked value in the peer page' => [fn (array $r) => self::set($r, 'masked-fields', 'secret_in_peer_dom', true), 'masked-fields'];
        yield 'the capture saw nothing either' => [fn (array $r) => self::set($r, 'masked-fields', 'control_on_wire', false), 'masked-fields'];
        yield 'an off-origin visit was allowed' => [fn (array $r) => self::set($r, 'middleware-denials', 'off_origin', ['status' => 202, 'reason' => null]), 'middleware-denials'];
        yield 'no rate limit' => [fn (array $r) => self::set($r, 'middleware-denials', 'rate', null), 'middleware-denials'];
        yield 'the host middleware never ran' => [fn (array $r) => self::set($r, 'middleware-denials', 'host', ['status' => 202, 'reason' => null]), 'middleware-denials'];
        yield 'a plain intent was refused too' => [fn (array $r) => self::set($r, 'middleware-denials', 'allowed', ['status' => 403, 'reason' => 'cowork.denied.authorize']), 'middleware-denials'];
    }

    #[DataProvider('breakages')]
    public function test_each_misbehaviour_fails_exactly_its_own_step(callable $break, string $step): void
    {
        $this->assertSame([$step], $this->failedSteps($break($this->goodRun())));
    }

    public function test_a_scenario_that_never_ran_or_stopped_fails_and_driver_errors_are_failures(): void
    {
        $run = $this->goodRun();
        $run['scenarios'] = array_values(array_filter($run['scenarios'], static fn (array $s): bool => $s['name'] !== 'masked-fields'));
        $run['scenarios'][0]['error'] = 'boom';
        $run['errors'] = ['the driver exited 1'];
        $out = CoworkChecks::evaluate($run);

        $this->assertSame(['nothing-until-configured', 'masked-fields'], $this->failedSteps($run));
        $this->assertContains('driver', array_column($out['failures'], 'check'));
    }

    // --------------------------------------------------------- the candidates

    public function test_backend_and_socket_packages_are_routed_and_the_client_comes_from_the_kit_site_project(): void
    {
        // fancy-cowork-js: the Node leg (cowork-node-v1, CoworkNodeLaneTest), packed only.
        // fancy-cowork-py: the Python leg (cowork-python-v1, PythonHostLanesTest).
        $this->assertSame(['fancy-cowork-php', 'fancy-cowork-js', 'fancy-cowork-py', 'fancy-sockets', 'fancy-ws'], array_keys(CoworkPackages::all()));
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-cowork', 'repo' => 'fancy-cowork-php'], (new CandidateInstaller)->resolve('fancy-cowork-php'));
        foreach (['fancy-sockets', 'fancy-ws'] as $repo) {
            $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/'.$repo, 'target' => 'fixture'], CoworkPackages::find($repo));
        }
        // agent-integrations is also certified by human-plus-copilot from the kit
        // site host, so both benchmarks must read ONE candidate record: it is never
        // re-routed away from the site project.
        $this->assertNull(CoworkPackages::find('agent-integrations'));
        $this->assertNull(CoworkPackages::find('fancy-query'));
        $this->assertSame(['agent-integrations', 'fancy-query'], array_keys(CoworkPackages::SITE_PROJECT));
    }

    public function test_the_fixture_refuses_without_the_site_project_candidates_and_keys_on_them(): void
    {
        $root = $this->tempDir();
        $site = $this->site($root.'/site');
        $fixture = new CoworkFixture($root, $site);

        try {
            $fixture->ensure();
            $this->fail('built a fixture with no client candidates');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate agent-integrations <sha> --into=site-project', $e->getMessage());
        }

        $state = [
            'agent-integrations' => ['name' => '@particle-academy/agent-integrations', 'commit' => str_repeat('a', 40), 'tarball' => '/x/ai.tgz', 'integrity' => 'sha512-one'],
            'fancy-query' => ['name' => '@particle-academy/fancy-query', 'commit' => str_repeat('b', 40), 'tarball' => '/x/fq.tgz', 'integrity' => 'sha512-fq'],
            // Another site-project candidate is not the fixture's business.
            'react-fancy' => ['name' => '@particle-academy/react-fancy', 'commit' => str_repeat('c', 40), 'tarball' => '/x/rf.tgz', 'integrity' => 'sha512-rf'],
        ];
        $site->saveCandidates($state);
        $this->assertSame([], $fixture->missing());
        $this->assertSame(['agent-integrations', 'fancy-query'], array_keys($fixture->candidates()));
        $first = $fixture->key();

        $state['agent-integrations']['integrity'] = 'sha512-two';
        $site->saveCandidates($state);
        $this->assertNotSame($first, $fixture->key(), 'another tarball is another fixture');

        $state['react-fancy']['integrity'] = 'sha512-other';
        $site->saveCandidates($state);
        $again = $fixture->key();
        $state['react-fancy']['integrity'] = 'sha512-another';
        $site->saveCandidates($state);
        $this->assertSame($again, $fixture->key(), 'a candidate the fixture does not load does not rebuild it');
    }

    public function test_the_host_is_the_sidecar_host_shape_with_only_the_cowork_candidate(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.cowork.root' => $root]);
        $host = SidecarHost::forCowork();

        $this->assertSame('fancy-cowork-php', $host->repo());
        $this->assertSame(str_replace('\\', '/', $root), str_replace('\\', '/', $host->root()));
        $this->assertNull($host->candidate());
        File::put($root.'/lab-candidates.json', json_encode(['fancy-cowork-php' => [
            'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-cowork', 'kind' => 'host-path', 'commit' => str_repeat('d', 40), 'path' => '/x/cw', 'original' => '',
        ]]));
        $this->assertSame(['fancy-cowork-php' => ['name' => 'particle-academy/fancy-cowork', 'kind' => 'composer', 'commit' => str_repeat('d', 40), 'path' => '/x/cw']], $host->labCandidatesRecord());
    }

    public function test_no_socket_server_or_pusher_sdk_is_installed_or_started(): void
    {
        // Owner refused laravel/reverb and pusher/pusher-php-server (q_63a8ab0c):
        // the sessions run over Genie's WebSockets service instead.
        foreach (['app/Lab/Cowork', 'app/Lab/Sidecar', 'lanes/cowork'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                $text = (string) file_get_contents($file->getPathname());
                foreach (['laravel/reverb', 'pusher/pusher-php-server', 'reverb:start', 'Laravel\\Reverb', 'Pusher\\Pusher'] as $refused) {
                    $this->assertStringNotContainsString($refused, $text, "{$file->getRelativePathname()} in {$dir} names {$refused}");
                }
            }
        }
    }

    public function test_a_lane_without_genies_websockets_connection_is_refused_and_no_secret_is_written(): void
    {
        config(['lab.cowork.sockets.server' => SocketServer::GENIE]);
        $saved = [];
        foreach (CoworkRunner::SOCKET_ENV as $name) {
            $saved[$name] = getenv($name);
            putenv($name);
        }
        try {
            [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => CoworkRunner::REFERENCE], 'checks');
            $report = (new CoworkRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild()))->run($laneId, $test);
            $this->assertSame('unknown', $report->structural->outcome->value);
            $this->assertStringContainsString('Genie WebSockets', $report->structural->reasoning);
            $this->assertStringContainsString('REVERB_APP_SECRET', $report->structural->reasoning, 'the refusal names what is missing');
        } finally {
            foreach ($saved as $name => $value) {
                $value === false ? putenv($name) : putenv($name.'='.$value);
            }
        }

        // The runner hands the secret on by NAME only: its source never builds a value into the job.
        $source = (string) file_get_contents(base_path('app/Lab/Cowork/CoworkRunner.php'));
        $this->assertStringContainsString("'pass_env' => self::SOCKET_ENV", $source);
        $this->assertStringNotContainsString("getenv('REVERB_APP_SECRET')", $source);
    }

    public function test_a_fixture_tarball_candidate_is_credited_at_its_commit_only_when_its_integrity_matches(): void
    {
        $dir = $this->tempDir();
        $name = '@particle-academy/agent-integrations';
        File::ensureDirectoryExists($dir.'/node_modules/'.$name);
        File::put($dir.'/node_modules/'.$name.'/package.json', json_encode(['name' => $name, 'version' => '0.60.0', 'repository' => 'git+https://github.com/Particle-Academy/agent-integrations.git']));
        File::put($dir.'/package-lock.json', json_encode(['packages' => ['node_modules/'.$name => ['version' => '0.60.0', 'resolved' => 'file:/x/ai.tgz', 'integrity' => 'sha512-good']]]));
        File::put($dir.'/lab-candidates.json', json_encode(['agent-integrations' => ['name' => $name, 'commit' => str_repeat('e', 40), 'tarball' => '/x/ai.tgz', 'integrity' => 'sha512-good']]));

        $used = UsedPackages::projectUsage($dir, [$name])['used'];
        $this->assertSame([['agent-integrations', str_repeat('e', 40)]], array_map(static fn (array $u): array => [$u['repo'], $u['reference']], $used));

        File::put($dir.'/lab-candidates.json', json_encode(['agent-integrations' => ['name' => $name, 'commit' => str_repeat('e', 40), 'tarball' => '/x/ai.tgz', 'integrity' => 'sha512-other']]));
        $this->expectException(RuntimeException::class);
        UsedPackages::projectUsage($dir, [$name]);
    }

    // ------------------------------------------------------------------ wiring

    public function test_mirrored_amendment_is_an_audited_draft_awaiting_a_persons_approval(): void
    {
        $migration = require database_path('migrations/2026_11_15_000100_amend_cowork_v2_mirrored.php');
        $approved = (new LabTests)->findBySlug('cowork-laravel-v2');
        // A fresh database never ran v2: the migration left it alone, and does so again.
        $this->assertSame('approved', $approved['status']);
        $migration->up();
        $this->assertSame('approved', (new LabTests)->findBySlug('cowork-laravel-v2')['status']);
        $this->assertSame(0, DB::table('lab_test_amendments')->where('from_test_id', $approved['id'])->count());

        // Once it has been run, as on the live lab, it is amended into a draft.
        Queue::fake();
        (new LabRuns)->adhoc($approved['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => CoworkRunner::REFERENCE]], reviewPolicy: 'checks');
        $migration->up();
        $draft = (new LabTests)->findBySlug('cowork-laravel-v2');
        $this->assertSame(['awaiting_approval', 2], [$draft['status'], (int) $draft['revision']], 'the migration requests approval and never gives it');
        $previous = DB::table('lab_tests')->find($draft['supersedes_id']);
        $this->assertSame('superseded', $previous->status);
        $this->assertSame(CoworkBriefs::find('cowork-laravel-v2')['structural'], $previous->structural, 'the approved revision keeps its words');
        $this->assertSame(CoworkBriefs::find('cowork-laravel-v2')['amendment']['structural'], $draft['structural']);
        $audit = DB::table('lab_test_amendments')->where('to_test_id', $draft['id'])->first();
        $this->assertNotNull($audit);
        $this->assertSame([(int) $previous->id, 'cowork-laravel-v2'], [(int) $audit->from_test_id, $audit->slug]);
        $this->assertStringContainsString('mirrored', $audit->reason);
        foreach (['mutual follow on the same route', 'shared field, textarea and contenteditable', 'session-scope ranking', 'inline objects rebuilt every render', 'an early-joined channel', 'late join seen without a reload', 'starter leaves, then the session expires'] as $named) {
            $this->assertStringContainsString($named, $draft['structural']);
        }
        // The `cowork` benchmark itself is defined with lab:benchmark, not by a migration, so a
        // fresh database has none; LabTests::amend carries its membership (Benchmarks::carryTo).

        // And again is a no-op: the slug already holds the amended words.
        $migration->up();
        $this->assertSame(1, DB::table('lab_test_amendments')->where('slug', 'cowork-laravel-v2')->count());
    }

    public function test_the_brief_is_an_approved_cowork_test_with_only_the_zero_paid_lane(): void
    {
        $this->assertSame(['cowork-laravel-v1', 'cowork-laravel-v2'], array_column(CoworkBriefs::all(), 'slug'));
        $this->assertSame(['laravel', 'laravel'], array_column(CoworkBriefs::all(), 'backend'));
        $this->assertContains('cowork', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(CoworkRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);

        foreach (CoworkBriefs::all() as $b) {
            $test = (new LabTests)->findBySlug($b['slug']);
            $this->assertNotNull($test, $b['slug']);
            // On a fresh database neither has been run, so the mirrored amendment drafted nothing.
            $this->assertSame([TestSpec::LAB_SITES, 'cowork', 'approved'], [$test['lab'], $test['kind'], $test['status']]);
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertCount(1, $lanes);
            $this->assertSame(['php', 'reference', null, CoworkRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        }
    }

    public function test_v1_keeps_its_approved_words_and_v2_names_genies_service(): void
    {
        // v1 is approved (frozen) and certificate evidence: its words are the ones it ran under.
        $v1 = (new LabTests)->findBySlug('cowork-laravel-v1');
        $this->assertSame(CoworkBriefs::find('cowork-laravel-v1')['structural'], $v1['structural']);
        $v2 = CoworkBriefs::find('cowork-laravel-v2');
        $this->assertStringContainsString('Genie', $v2['structural']);
        $this->assertStringNotContainsString('Reverb', $v2['title'].$v2['brief'].$v2['structural']);
    }

    public function test_the_brief_never_uses_the_word_and_names_every_check(): void
    {
        foreach (CoworkBriefs::all() as $b) {
            $words = strtolower($b['title'].' '.$b['brief'].' '.$b['structural']);
            $this->assertStringNotContainsString('impersonat', $words);
            $this->assertStringNotContainsString('chat', $words);
            foreach (['cowork.unconfigured.identity', 'cowork:doctor', 'cowork.consent.pending', 'data-cowork-blocked', 'idlems', 'cowork.denied.control', 'cowork.denied.authorize',
                'cowork.denied.origin', 'cowork.denied.size', 'cowork.denied.rate', 'lab.host-refused'] as $named) {
                $this->assertStringContainsString($named, $words, "the structural words do not name {$named}");
            }
        }
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new CoworkRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => CoworkRunner::REFERENCE], 'model');
        $report = (new CoworkRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('cowork', $report->toArray()['kind']);
    }

    public function test_a_lane_without_the_client_candidates_is_refused_by_name(): void
    {
        $root = $this->tempDir();
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => CoworkRunner::REFERENCE], 'checks');
        // A placeholder Genie connection, so the lane gets past the socket
        // check to the candidate check whatever env this process has. Nothing
        // connects: the fixture refuses before any socket is opened.
        $report = $this->withSocketEnv([], fn () => (new CoworkRunner($this->hostThatMustNotBuild(), new CoworkFixture($root, $this->site($root.'/site'))))->run($laneId, $test));

        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringNotContainsString('Genie WebSockets', $report->structural->reasoning);
        $this->assertStringContainsString('--into=site-project', $report->structural->reasoning);
    }

    public function test_the_run_page_shows_a_cowork_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => CoworkRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow($this->approvedV2()), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'nothing-until-configured', 'by' => 'browser', 'pass' => true, 'problems' => [], 'text' => '403 x4']]], [], 'cowork');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach ([...CoworkRunner::FILES, 'scenario.json', 'screenshots/ranked-precedence-0.png'] as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(CoworkRunner::FILES) + 2, $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('cowork', $data['kind']);
            $this->getJson("/lab/lanes/{$laneId}/artifacts")->assertOk()->assertJsonPath('kind', 'cowork');
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/Cowork', CliSurfaces::WRITERS);
        $this->assertContains('lanes/cowork', CliSurfaces::WRITERS);
        foreach (['hosts/aaaaaaaaaaaa/.sidecar-host.json', 'hosts/aaaaaaaaaaaa/build.log', 'fixture/bbbbbbbbbbbb/.fixture.json', 'fixture/bbbbbbbbbbbb/lab-candidates.json', 'fixture/bbbbbbbbbbbb/dist/index.html'] as $file) {
            $this->assertNotNull(CliSurfaces::classify('cowork-host', $file), "the lab does not show {$file}");
        }
    }

    // ---------------------------------------------------------------- helpers

    /** A run in which every scenario behaved. @return array<string,mixed> */
    private function goodRun(): array
    {
        $ok = ['status' => 200, 'reason' => null];

        return ['errors' => [], 'scenarios' => [
            ['name' => 'nothing-until-configured', 'session_created' => false,
                'start' => ['status' => 403, 'reason' => 'cowork.unconfigured.identity'], 'join' => ['status' => 403, 'reason' => 'cowork.unconfigured.identity'],
                'intent' => ['status' => 403, 'reason' => 'cowork.unconfigured.identity'], 'channel' => ['status' => 403, 'reason' => 'cowork.unconfigured.identity'],
                'doctor' => ['exit' => 1, 'output' => "identify  unbound\nmembers  unbound\nauthorize  unbound\nconfig  unbound"]],
            ['name' => 'consent-none', 'start' => ['status' => 201], 'join' => $ok, 'peers_seen' => 2, 'indicator' => ['subject' => false, 'peer' => false]],
            ['name' => 'consent-notify', 'start' => ['status' => 201], 'join' => $ok, 'peers_seen' => 2, 'indicator' => ['subject' => true, 'peer' => true]],
            ['name' => 'consent-accept', 'start' => ['status' => 201], 'join_before' => ['status' => 403, 'reason' => 'cowork.consent.pending'], 'consent' => $ok, 'join' => $ok,
                'peers_seen' => 2, 'indicator' => ['subject' => true, 'peer' => true]],
            ['name' => 'ranked-precedence', 'landed' => true, 'attribute' => 'ranked', 'idle_ms' => 3000, 'admin_acted_at' => 900, 'landed_at' => 1_000, 'blocked_until' => 4_020,
                'while_blocked' => ['typed_landed' => false, 'click_landed' => false, 'moved' => true, 'user_intents_sent' => 0],
                'just_before' => ['typed_landed' => false], 'just_after' => ['typed_landed' => true, 'attribute' => null], 'reblock' => ['typed_landed' => false]],
            ['name' => 'follow-leader', 'follow' => $ok, 'visited' => '/orders', 'leader_route' => '/orders', 'follower_route' => '/orders', 'visited_after_unfollow' => '/elsewhere', 'unfollowed_route' => '/orders'],
            ['name' => 'drive-needs-control', 'before_grant' => ['status' => 409, 'reason' => 'cowork.denied.control'], 'landed_before_grant' => false,
                'without_drive' => ['status' => 403, 'reason' => 'cowork.denied.authorize'], 'grant' => $ok, 'after_grant' => $ok, 'landed_after_grant' => true],
            ['name' => 'independent-views', 'routes' => ['/a', '/b'], 'cursor_seen_apart' => false, 'cursor_seen_together' => true,
                'latency' => ['samples' => 20, 'arrived' => 20, 'p50_ms' => 1751, 'p95_ms' => 1846]],
            ['name' => 'masked-fields', 'secrets_on_wire' => [], 'secret_in_peer_dom' => false, 'active_indicator' => true, 'control_on_wire' => true, 'frames_captured' => 40],
            ['name' => 'mirrored-textarea',
                'late' => ['join' => $ok, 'seen_ms' => 2500, 'admin_indicator' => 'Co-working session: 2 people', 'bob_indicator' => 'Co-working session: 2 people'],
                'early' => ['channel_early_ms' => 1003, 'later_peer_lists_first' => true],
                'mutual' => ['follow' => ['admin' => $ok, 'bob' => $ok], 'admin_sees' => ['ref' => 'bob', 'route' => '/'], 'bob_sees' => ['ref' => 'admin', 'route' => '/'],
                    'admin_self' => ['ref' => 'admin', 'route' => '/', 'follows' => 'bob'], 'bob_self' => ['ref' => 'bob', 'route' => '/', 'follows' => 'admin']],
                'shared' => self::sharedOk(),
                'ranking' => ['typed_within_ms' => 700, 'blocked_attr' => 'ranked', 'typed_landed' => false, 'bob_zz_accepted' => 0],
                'inline' => ['starts' => ['admin' => 1, 'bob' => 1], 'renders' => ['admin' => 300, 'bob' => 280], 'unsubscribes' => 0, 'member_removed' => 0]],
            ['name' => 'mirrored-contenteditable', 'shared' => self::sharedOk()],
            ['name' => 'mirrored-expiry', 'presence_idle_ms' => 6000, 'ended_after_ms' => 9000, 'last_sync' => ['status' => 200, 'state' => 'ended', 'reason' => 'starter-left'], 'bob_still_lists_admin' => false],
            ['name' => 'middleware-denials', 'allowed' => ['status' => 202, 'reason' => null], 'off_origin' => ['status' => 422, 'reason' => 'cowork.denied.origin'],
                'oversize' => ['status' => 413, 'reason' => 'cowork.denied.size'], 'host' => ['status' => 403, 'reason' => 'lab.host-refused'],
                'rate' => ['status' => 429, 'reason' => 'cowork.denied.rate', 'nth' => 4], 'rate_limit' => 3],
        ]];
    }

    /** @return array<string,mixed> both directions applied, final values accepted */
    private static function sharedOk(): array
    {
        return [
            'admin_to_bob' => ['typed_final' => 'alpha from admin', 'final_accepted' => true, 'applied' => true, 'receiver_value' => 'alpha from admin', 'receiver_focused' => false],
            'bob_to_admin' => ['typed_final' => 'alpha from admin and beta from bob', 'final_accepted' => true, 'applied' => true, 'receiver_value' => 'alpha from admin and beta from bob', 'receiver_focused' => false],
        ];
    }

    /** @param array<string,mixed> $run */
    private static function set(array $run, string $scenario, string $key, mixed $value): array
    {
        foreach ($run['scenarios'] as $i => $row) {
            if ($row['name'] === $scenario) {
                $run['scenarios'][$i][$key] = $value;
            }
        }

        return $run;
    }

    /** @param array<string,mixed> $run
     * @param  list<string>  $path */
    private static function deep(array $run, string $scenario, array $path, mixed $value): array
    {
        foreach ($run['scenarios'] as $i => $row) {
            if ($row['name'] === $scenario) {
                $run['scenarios'][$i][$path[0]][$path[1]] = $value;
            }
        }

        return $run;
    }

    /** @return list<string> */
    private function failedSteps(array $run): array
    {
        return array_values(array_column(array_filter(CoworkChecks::evaluate($run)['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /**
     * cowork-laravel-v2 as a lane can run it. After the mirrored amendment the slug names
     * a DRAFT awaiting a person's approval; here, in the test database only, that
     * approval is given to exercise the runner. The migration never approves.
     *
     * @return array<string,mixed>
     */
    private function approvedV2(): array
    {
        $tests = new LabTests;
        $row = $tests->findBySlug('cowork-laravel-v2');
        if ($row['status'] === 'awaiting_approval') {
            $tests->approve((int) $row['id']);
            $row = $tests->findBySlug('cowork-laravel-v2');
        }

        return $row;
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = $this->approvedV2();
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function site(string $root): KitSiteHost
    {
        return new KitSiteHost($root);
    }

    private function hostThatMustNotBuild(): SidecarHost
    {
        return new class extends SidecarHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function fixtureThatMustNotBuild(): CoworkFixture
    {
        return new class extends CoworkFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be prepared for a refused lane.');
            }
        };
    }

    /**
     * Run $fn with the Genie WebSockets connection set to $values (null unsets
     * every name), then restore whatever the process had. A test that reaches
     * past the socket check must not depend on the runner having Genie's
     * REVERB_* env: CI has none, the owner's machine has it from .env.
     *
     * @param  array<string, string>|null  $values
     */
    private function withSocketEnv(?array $values, callable $fn): mixed
    {
        $saved = [];
        foreach (CoworkRunner::SOCKET_ENV as $name) {
            $saved[$name] = getenv($name);
            $values === null ? putenv($name) : putenv($name.'='.($values[$name] ?? 'placeholder'));
        }
        try {
            return $fn();
        } finally {
            foreach ($saved as $name => $value) {
                $value === false ? putenv($name) : putenv($name.'='.$value);
            }
        }
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/cowork-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
