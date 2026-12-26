<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentChat\AgentChatBriefs;
use App\Lab\AgentChat\AgentChatChecks;
use App\Lab\AgentChat\AgentChatFixture;
use App\Lab\AgentChat\AgentChatHost;
use App\Lab\AgentChat\AgentChatPackages;
use App\Lab\AgentChat\AgentChatRunner;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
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
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * `agent-chat`: a browser app built with fancy-chat-ui and fancy-chat-js, in a
 * headless browser, against a Laravel host with fancy-chat-php (which runs its
 * turns on Prism Harness), whose agent is a scripted Harness session.
 *
 * What is tested here is the lab's side: the checks that judge a run, the
 * candidates, the host, the fixture and the wiring. The run itself is the
 * benchmark (`lab:run agent-chat-laravel-v1 --review-policy=checks`).
 */
final class AgentChatBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    // ------------------------------------------------------------- the checks

    public function test_a_run_where_every_scenario_behaves_passes_every_step(): void
    {
        [$run, $events] = $this->goodRun();
        $out = AgentChatChecks::evaluate($run, $events);

        $this->assertSame([], $out['failures']);
        $this->assertSame(AgentChatChecks::STEPS, array_column($out['steps'], 'call'));
        foreach ($out['steps'] as $step) {
            $this->assertTrue($step['pass'], $step['call']);
            $this->assertNotSame('', $step['text'], $step['call']);
        }
    }

    /** @return iterable<string, array{0: callable, 1: string}> */
    public static function breakages(): iterable
    {
        $set = static fn (string $scenario, array $path, mixed $value): callable => static function (array &$run, array &$events) use ($scenario, $path, $value): void {
            foreach ($run['scenarios'] as $i => $row) {
                if ($row['name'] === $scenario) {
                    $ref = &$run['scenarios'][$i];
                    foreach ($path as $key) {
                        $ref = &$ref[$key];
                    }
                    $ref = $value;
                }
            }
        };
        $dropEvent = static fn (callable $match): callable => static function (array &$run, array &$events) use ($match): void {
            $events = array_values(array_filter($events, static fn (array $e): bool => ! $match($e)));
        };

        yield 'reply rendered before the tool' => [$set('streamed-turn-in-order', ['dom_order'], ['thinking', 'reply', 'tool']), 'streamed-turn-in-order'];
        yield 'tool output not inline' => [$set('streamed-turn-in-order', ['tool', 'output_expanded'], ''), 'streamed-turn-in-order'];
        yield 'log out of order' => [$set('streamed-turn-in-order', ['log_order'], ['tool.called', 'thinking.started', 'tool.result', 'part.started']), 'streamed-turn-in-order'];
        yield 'reconnect replays from 0' => [$set('resumable-replay', ['first_after_reconnect'], 0), 'resumable-replay'];
        yield 'a duplicate delivered' => [$set('resumable-replay', ['delivered'], [1, 2, 3, 4, 5, 5, 6, 7, 8, 9, 10, 11, 12]), 'resumable-replay'];
        yield 'SSE skips one' => [$set('resumable-replay', ['sse', 'ids'], [6, 7, 9, 10, 11, 12]), 'resumable-replay'];
        yield 'an agent decides' => [$set('approval-human-only', ['agent_attempt', 'status'], 200), 'approval-human-only'];
        yield 'a body names the human and wins' => [$set('approval-human-only', ['agent_names_human', 'status'], 200), 'approval-human-only'];
        yield 'harness resumed as someone else' => [static function (array &$run, array &$events): void {
            foreach ($events as $i => $e) {
                if ($e['type'] === 'resume' && $e['thread'] === 't_approve_1') {
                    $events[$i]['actor'] = 'agent:copilot';
                }
            }
        }, 'approval-human-only'];
        yield 'answer enabled before the required field' => [$set('question-form', ['submit_disabled_before'], false), 'question-form'];
        yield 'an agent answers' => [$set('question-form', ['agent_attempt', 'status'], 200), 'question-form'];
        yield 'the backend never got the answer' => [$dropEvent(static fn (array $e): bool => $e['type'] === 'null-resume'), 'question-form'];
        yield 'late revert accepted' => [$set('undo-window', ['late_revert'], ['status' => 200, 'error' => null]), 'undo-window'];
        yield 'commit ran twice' => [$set('undo-window', ['commit_passes'], [1, 1]), 'undo-window'];
        yield 'revert ran twice' => [static function (array &$run, array &$events): void {
            $events[] = ['type' => 'undo', 'op' => 'revert', 'id' => 'ud_1', 'thread' => 't_undo_1'];
        }, 'undo-window'];
        yield 'retry sent other text' => [static function (array &$run, array &$events): void {
            foreach ($events as $i => $e) {
                if ($e['type'] === 'stream' && $e['thread'] === 't_retry_1' && $e['turn'] === 'u_r2') {
                    $events[$i]['prompt'] = 'retry';
                }
            }
        }, 'retry-resends-original'];
        yield 'retry posted another turn' => [$set('retry-resends-original', ['retry_request', 'path'], '/fancy-chat/threads/t_retry_1/turns/u_other/retry'), 'retry-resends-original'];
        yield 'length read as success' => [$set('length-finish-fails', ['turn'], ['turnId' => 'u_l', 'state' => 'settled', 'outcome' => 'completed', 'reason' => null]), 'length-finish-fails'];
        yield 'approval visible mid-stream' => [$set('approval-not-published-before-park', ['held', 'snapshot_approvals'], 1), 'approval-not-published-before-park'];
        yield 'decision accepted mid-stream' => [$set('approval-not-published-before-park', ['held', 'decision'], ['status' => 200, 'error' => null]), 'approval-not-published-before-park'];
        yield 'parking fired after publishing' => [static function (array &$run, array &$events): void {
            foreach ($events as $i => $e) {
                if ($e['type'] === 'parking' && $e['thread'] === 't_park_1') {
                    $events[$i]['last_seq'] = 40;
                }
            }
        }, 'approval-not-published-before-park'];
        yield 'early decision never resumed' => [$dropEvent(static fn (array $e): bool => $e['type'] === 'resume' && $e['thread'] === 't_prepark_1'), 'decision-pre-park-resumes'];
        yield 'early decision resumed twice' => [static function (array &$run, array &$events): void {
            $events[] = ['type' => 'resume', 'thread' => 't_prepark_1', 'turn' => 'u_pp', 'actor' => 'human:ada', 'decisions' => [['approvalId' => 'ap_pp', 'approved' => true]]];
        }, 'decision-pre-park-resumes'];
        yield 'collapsed hides the failure' => [$set('collapsed-timeline-shows-failure', ['failures_text'], ''), 'collapsed-timeline-shows-failure'];
        yield 'collapsed shows ok output' => [$set('collapsed-timeline-shows-failure', ['ok_output_visible'], true), 'collapsed-timeline-shows-failure'];
        yield 'settled fired twice' => [static function (array &$run, array &$events): void {
            $events[] = ['type' => 'settled', 'thread' => 't_stream_1', 'turn' => 'u_s', 'outcome' => 'completed', 'reason' => null];
        }, 'turn-settled-once'];
        yield 'a parked turn fired settled' => [static function (array &$run, array &$events): void {
            $events[] = ['type' => 'settled', 'thread' => 't_park_1', 'turn' => 'u_p', 'outcome' => 'completed', 'reason' => null];
        }, 'turn-settled-once'];
        yield 'protocol-relative image rendered' => [$set('safe-markup', ['image_srcs'], ['/lab/pixel.png', '//evil.example/pixel.png']), 'safe-markup'];
        yield 'a script survived' => [$set('safe-markup', ['scripts'], 1), 'safe-markup'];
        yield 'the control image missing' => [$set('safe-markup', ['control_image_rendered'], false), 'safe-markup'];
        yield 'the browser fetched the foreign host' => [$set('safe-markup', ['foreign_requests'], ['http://evil.example/pixel.png']), 'safe-markup'];
        yield 'another owner leaked' => [$set('knowledge-bridge', ['other_owner_leaked'], true), 'knowledge-bridge'];
        yield 'a listing on another version' => [$set('knowledge-bridge', ['listings', 0, 'contractVersion'], 'g282.2'), 'knowledge-bridge'];
        yield 'unknown version shown' => [$set('knowledge-bridge', ['unknown_version'], ['error_text' => '', 'hits_rendered' => 2]), 'knowledge-bridge'];
    }

    #[DataProvider('breakages')]
    public function test_each_misbehaviour_fails_exactly_its_own_step(callable $break, string $step): void
    {
        [$run, $events] = $this->goodRun();
        $break($run, $events);

        $failed = array_values(array_column(array_filter(AgentChatChecks::evaluate($run, $events)['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
        $this->assertSame([$step], $failed);
    }

    public function test_a_scenario_that_never_ran_or_stopped_fails_and_driver_errors_are_failures(): void
    {
        [$run, $events] = $this->goodRun();
        array_pop($run['scenarios']);
        $run['scenarios'][0] = ['name' => 'streamed-turn-in-order', 'error' => 'page.waitForSelector: timeout'];
        $run['errors'] = ['the host did not start'];

        $out = AgentChatChecks::evaluate($run, $events);
        $failed = array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call');
        $this->assertSame(['streamed-turn-in-order', 'knowledge-bridge'], array_values($failed));
        $this->assertContains('driver', array_column($out['failures'], 'check'));
    }

    // -------------------------------------------------- candidates, host, fixture

    public function test_the_lab_knows_where_each_agent_chat_package_goes(): void
    {
        $installer = new CandidateInstaller;
        foreach (AgentChatPackages::all() as $repo => $p) {
            $this->assertSame(['ecosystem' => $p['ecosystem'], 'name' => $p['name'], 'repo' => $repo], $installer->resolve($repo));
        }
        // Three packages since fancy-chat-php 0.2.0 absorbed fancy-chat-prism-php.
        $this->assertSame(['fancy-chat-php'], AgentChatPackages::hostRepos());
        $this->assertSame(['fancy-chat-js', 'fancy-chat-ui'], AgentChatPackages::fixtureRepos());
        $this->assertArrayNotHasKey('fancy-chat-prism-php', AgentChatPackages::all());
        $this->assertSame(['fancy-chat-php', 'fancy-chat-js', 'fancy-chat-ui'], AgentChatRunner::MUST_LOAD);
    }

    public function test_the_host_refuses_without_the_php_candidate_and_keys_on_it(): void
    {
        $root = $this->tempDir();
        // Keying needs a fixed Git commit, not a built starter. Use this
        // checkout so CI needs no sibling repo or workstation candidate state.
        config([
            'lab.certify.candidates' => $root.'/lab-candidates.json',
            'lab.agent_chat.root' => $root,
            'lab.kit_site.root' => $root.'/kit-site',
            'lab.kit_site.starter' => base_path(),
        ]);
        $host = new AgentChatHost;
        $this->assertSame(str_replace('\\', '/', $root), str_replace('\\', '/', $host->root()));

        File::put($root.'/lab-candidates.json', json_encode([]));
        try {
            $host->ensure();
            $this->fail('built a host with no PHP candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-chat-php', $e->getMessage());
        }

        $state = ['fancy-chat-php' => $this->hostPath('particle-academy/fancy-chat-php', 'b', '/x/php'),
            'fancy-chat-prism-php' => $this->hostPath('particle-academy/fancy-chat-prism-php', 'c', '/x/prism'),
            'fancy-service-token' => $this->hostPath('particle-academy/fancy-service-token', 'd', '/x/fst')];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertSame([
            'fancy-chat-php' => ['name' => 'particle-academy/fancy-chat-php', 'kind' => 'composer', 'commit' => str_repeat('b', 40), 'path' => '/x/php'],
        ], $host->labCandidatesRecord(), 'only its own candidate (a stale fancy-chat-prism-php one is ignored), in the shape UsedPackages::projectUsage credits');
        $first = $host->key();

        $state['fancy-chat-php']['commit'] = str_repeat('e', 40);
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertNotSame($first, $host->key(), 'another fancy-chat-php commit is another host');
    }

    public function test_the_host_takes_prism_graph_with_get_source_and_harness_from_the_candidate(): void
    {
        // prism-graph 0.4 has the scoped getSource the KnowledgeBridge labels evidence
        // with; Harness and Prism come as fancy-chat-php's own requirements.
        $this->assertSame(['particle-academy/prism-graph' => '^0.4'], AgentChatHost::REQUIRE);
    }

    public function test_the_lab_host_binds_harness_from_fancy_chat_php_and_ships_its_own_question_backend(): void
    {
        $host = (string) file_get_contents(base_path('lanes/agent-chat/lab-host.php'));
        // fancy-chat-php 0.2.0 ships no scripted backend; the lab scripts its own.
        $this->assertStringNotContainsString('FancyChat\Backend\NullBackend', $host);
        $this->assertStringContainsString('final class LabQuestionBackend implements AgentBackend', $host);
        $this->assertStringContainsString('use FancyChat\Prism\HarnessBackend;', $host);
        $this->assertStringNotContainsString('fancy-chat-prism-php', $host);
    }

    public function test_a_released_php_candidate_satisfies_both_a_dev_main_and_a_version_range(): void
    {
        // The path repository stays `dev-main`, and the root require aliases it to
        // the candidate's own release version, so a constraint on either resolves
        // against the same candidate tree.
        $this->assertSame('dev-main as 0.2.0', AgentChatHost::requireConstraint('fancy-chat-php', ['version' => '0.2.0']));
        // No release version read from the tree: the bare dev version, as before.
        $this->assertSame('dev-main', AgentChatHost::requireConstraint('fancy-chat-php', []));
        $this->assertSame('dev-main', AgentChatHost::requireConstraint('fancy-chat-php', ['version' => null]));
        // Only a plain X.Y.Z is aliased; anything else could not be a Composer alias target.
        $this->assertSame('dev-main', AgentChatHost::requireConstraint('fancy-chat-php', ['version' => 'Unreleased']));
    }

    public function test_the_path_candidate_is_credited_to_its_own_repo(): void
    {
        $dir = $this->tempDir();
        $packages = [
            ['name' => 'particle-academy/fancy-chat-php', 'version' => 'dev-main', 'dist' => ['type' => 'path', 'url' => $dir.'/php', 'reference' => 'r1']],
        ];
        File::put($dir.'/composer.lock', json_encode(['packages' => $packages]));
        File::ensureDirectoryExists($dir.'/vendor/composer');
        File::put($dir.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));
        File::put($dir.'/lab-candidates.json', json_encode([
            'fancy-chat-php' => ['name' => 'particle-academy/fancy-chat-php', 'kind' => 'composer', 'commit' => str_repeat('b', 40), 'path' => $dir.'/php'],
        ]));

        $used = UsedPackages::projectUsage($dir, ['particle-academy/fancy-chat-php'])['used'];

        $this->assertSame([['fancy-chat-php', str_repeat('b', 40)]],
            array_map(static fn (array $u): array => [$u['repo'], $u['reference']], $used));
    }

    public function test_the_fixture_refuses_without_both_npm_candidates_and_pins_react_fancy_from_the_ui_candidate(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        $fixture = new AgentChatFixture($root);

        try {
            $fixture->ensure();
            $this->fail('built a fixture with no candidates');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-chat-ui', $e->getMessage());
        }

        $pin = 'git+https://github.com/Particle-Academy/react-fancy.git#'.str_repeat('f', 40);
        $ui = $this->tarball($root, 'ui', ['name' => '@particle-academy/fancy-chat-ui', 'version' => '0.1.0',
            'peerDependencies' => ['@particle-academy/react-fancy' => '>=6.27.0 <7'], 'devDependencies' => ['@particle-academy/react-fancy' => $pin]]);
        $state = [
            'fancy-chat-ui' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-chat-ui', 'kind' => 'fixture-tarball', 'commit' => str_repeat('a', 40), 'tarball' => $ui, 'integrity' => 'sha512-ui', 'original' => ''],
        ];
        File::put($root.'/lab-candidates.json', json_encode($state));
        try {
            $fixture->ensure();
            $this->fail('built a fixture with no fancy-chat-js candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-chat-js', $e->getMessage());
        }

        $state['fancy-chat-js'] = ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-chat-js', 'kind' => 'fixture-tarball', 'commit' => str_repeat('9', 40), 'tarball' => '/x/js.tgz', 'integrity' => 'sha512-js', 'original' => ''];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertSame(['fancy-chat-js', 'fancy-chat-ui'], array_keys($fixture->candidates()));
        $this->assertSame($pin, $fixture->reactFancy(), 'the react-fancy the UI candidate is built and tested against');
        $first = $fixture->key();

        $state['fancy-chat-js']['integrity'] = 'sha512-js-2';
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertNotSame($first, $fixture->key(), 'another tarball is another fixture');
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_test_awaits_approval_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('agent-chat', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(AgentChatRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(AgentChatRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);

        foreach (AgentChatBriefs::all() as $b) {
            $test = (new LabTests)->findBySlug($b['slug']);
            $this->assertNotNull($test, $b['slug']);
            $this->assertSame([TestSpec::LAB_SITES, 'agent-chat', LabTests::STATUS_AWAITING], [$test['lab'], $test['kind'], $test['status']],
                'requested, never approved by the migration: approval is a decision');
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertSame([['php', 'reference', null, AgentChatRunner::REFERENCE]], array_map(static fn (array $l): array => [$l['runtime'], $l['builder'], $l['model'], $l['reference']], $lanes));
            $this->assertTrue((new LabTests)->isZeroPaid($test['id']));
            $this->assertSame('approved', (new LabTests)->approveAsAgent($test['id'], 'claude agent-chat', 'certifies the agent chat packages')['status']);
        }
    }

    public function test_the_brief_names_every_check(): void
    {
        $structural = AgentChatBriefs::find('agent-chat-laravel-v1')['structural'];
        foreach (['streamed turn in order', 'resumable replay', 'approval card, human only', 'question form', 'undo window', 'retry re-sends the original input',
            'a non-success finish settles as failed', 'an approval is not published before the park', 'a decision made pre-park resumes',
            'a collapsed timeline still shows failure text', 'ChatTurnSettled fires once', 'safe markup', 'knowledge bridge', 'No model is called'] as $words) {
            $this->assertStringContainsString($words, $structural);
        }
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new AgentChatRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => AgentChatRunner::REFERENCE], 'model');
        $report = (new AgentChatRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('agent-chat', $report->toArray()['kind']);
    }

    public function test_an_agent_chat_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => AgentChatRunner::KIND]);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_an_agent_chat_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => AgentChatRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('agent-chat-laravel-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'streamed-turn-in-order', 'by' => 'browser', 'pass' => true, 'problems' => [], 'text' => 'thinking > tool > reply']]], [], 'agent-chat');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $dir = KitRunArtifacts::dir($laneId);
        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach ([...AgentChatRunner::FILES, 'screenshots/safe-markup.png', 'gates/park.reached'] as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = $dir->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(AgentChatRunner::FILES) + 2, $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('agent-chat', $data['kind']);
            $this->assertSame('streamed-turn-in-order', $data['steps'][0]['call']);
            $this->getJson("/lab/lanes/{$laneId}/artifacts")->assertOk()->assertJsonPath('kind', 'agent-chat');
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/AgentChat', CliSurfaces::WRITERS);
        $this->assertContains('lanes/agent-chat', CliSurfaces::WRITERS);
    }

    public function test_the_kit_host_page_shows_the_agent_chat_host_and_fixture_with_their_build_logs(): void
    {
        $root = $this->tempDir();
        config(['lab.agent_chat.root' => $root, 'lab.passkeys.root' => $root.'/none-pk', 'lab.cowork.root' => $root.'/none-cw', 'lab.sidecar.root' => $root.'/none-sc',
            'lab.certify.candidates' => $root.'/lab-candidates.json']);
        File::ensureDirectoryExists($root.'/hosts/aaaaaaaaaaaa');
        File::put($root.'/hosts/aaaaaaaaaaaa/.agent-chat-host.json', json_encode(['key' => 'aaaaaaaaaaaa', 'starter_commit' => str_repeat('7', 40), 'built_at' => '2026-11-15T20:00:00+00:00',
            'candidates' => ['fancy-chat-php' => ['name' => 'particle-academy/fancy-chat-php', 'commit' => str_repeat('b', 40)]], 'timings_s' => ['composer install' => 20.7]]));
        File::put($root.'/hosts/aaaaaaaaaaaa/build.log', "### composer install\nok\n");
        File::ensureDirectoryExists($root.'/fixture/bbbbbbbbbbbb');
        File::put($root.'/fixture/bbbbbbbbbbbb/.fixture.json', json_encode(['key' => 'bbbbbbbbbbbb', 'built_at' => '2026-11-15T20:01:00+00:00',
            'candidates' => ['fancy-chat-ui' => ['name' => '@particle-academy/fancy-chat-ui', 'commit' => str_repeat('a', 40)]], 'timings_s' => ['npm install' => 2.7]]));
        File::put($root.'/fixture/bbbbbbbbbbbb/build.log', "### vite build\nok\n");

        $this->get('/records/kit-host')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Records/KitHost')
            ->where('sidecar_hosts.0.benchmark', 'agent-chat')
            ->where('sidecar_hosts.0.candidate.commit', str_repeat('b', 40))
            ->where('sidecar_hosts.1.key', 'bbbbbbbbbbbb')
            ->where('sidecar_hosts.1.build_log_url', '/records/kit-host/bbbbbbbbbbbb/build-log'));

        $this->assertSame("### composer install\nok\n", $this->get('/records/kit-host/aaaaaaaaaaaa/build-log')->assertOk()->getContent());
        $this->assertNotNull(CliSurfaces::classify('agent-chat-host', 'hosts/aaaaaaaaaaaa/.agent-chat-host.json'));
        $this->assertNotNull(CliSurfaces::classify('agent-chat-host', 'fixture/bbbbbbbbbbbb/.fixture.json'));
    }

    // ---------------------------------------------------------------- fixtures

    /** @return array{0: array<string,mixed>, 1: list<array<string,mixed>>} a driver result and host log where everything behaved */
    private function goodRun(): array
    {
        $settled = static fn (string $id, string $outcome = 'completed', ?string $reason = null): array => ['turnId' => $id, 'state' => 'settled', 'outcome' => $outcome, 'reason' => $reason];
        $run = [
            'errors' => [],
            'scenarios' => [
                ['name' => 'streamed-turn-in-order', 'thread' => 't_stream_1', 'turn' => $settled('u_s'), 'dom_order' => ['user', 'thinking', 'tool', 'reply'],
                    'thinking_text' => 'Looking up the deals.', 'tool' => ['name' => 'search_deals', 'outcome' => 'ok', 'output_expanded' => AgentChatChecks::TOOL_OUTPUT],
                    'reply_text' => 'Found three deals.', 'log_order' => ['run.started', 'thinking.started', 'thinking.delta', 'thinking.completed', 'tool.called', 'tool.result', 'message.created', 'part.started', 'part.delta']],
                ['name' => 'resumable-replay', 'thread' => 't_replay_1', 'disconnected_at' => 5, 'missed' => 7, 'first_after_reconnect' => 5, 'final_last_seq' => 12,
                    'delivered' => range(1, 12), 'reply_text' => 'Part one. Part two. Part three.', 'sse' => ['status' => 200, 'ids' => range(6, 12)]],
                ['name' => 'approval-human-only', 'thread' => 't_approve_1', 'approval_id' => 'ap_a', 'card_visible' => true,
                    'agent_attempt' => ['status' => 403, 'error' => 'chat.actor.human'], 'agent_names_human' => ['status' => 403, 'error' => 'chat.actor.human'],
                    'state_after_agent' => 'pending', 'human_click' => ['status' => 200], 'decided_by' => AgentChatChecks::HUMAN, 'turn_after' => $settled('u_a')],
                ['name' => 'question-form', 'thread' => 't_question_1', 'form_visible' => true, 'submit_disabled_before' => true, 'submit_enabled_after' => true,
                    'agent_attempt' => ['status' => 403], 'submit' => ['status' => 200], 'state_after' => 'answered', 'chosen' => 'tue', 'turn_after' => $settled('u_q')],
                ['name' => 'undo-window', 'thread' => 't_undo_1', 'windows' => [['id' => 'ud_1', 'state' => 'open', 'remaining_ms' => 5000], ['id' => 'ud_2', 'state' => 'open', 'remaining_ms' => 2000]],
                    'reverted_id' => 'ud_1', 'expired_id' => 'ud_2', 'revert_click' => ['status' => 200], 'agent_revert' => ['status' => 403],
                    'late_revert' => ['status' => 409, 'error' => 'undo.expired'], 'commit_passes' => [1, 0], 'ui_states' => ['ud_1' => 'reverted', 'ud_2' => 'committed']],
                ['name' => 'retry-resends-original', 'thread' => 't_retry_1', 'failed_turn' => $settled('u_r1', 'failed', 'harness.error: provider_unavailable'), 'retry_visible' => true,
                    'retry_request' => ['path' => '/fancy-chat/threads/t_retry_1/turns/u_r1/retry', 'status' => 201], 'original_text' => 'retry: what is flaky question 7?', 'new_turn' => $settled('u_r2')],
                ['name' => 'length-finish-fails', 'thread' => 't_length_1', 'turn' => $settled('u_l', 'failed', 'output_limit'), 'reply_text' => 'This answer is cut o', 'error_tone' => 'failure'],
                ['name' => 'approval-not-published-before-park', 'thread' => 't_park_1', 'approval_id' => 'ap_p',
                    'held' => ['reached' => true, 'turn_state' => 'running', 'snapshot_approvals' => 0, 'decision' => ['status' => 404, 'error' => 'approval.unknown'], 'cards' => 0],
                    'requested_seq' => 9, 'park_seq' => 10, 'card_after' => true],
                ['name' => 'decision-pre-park-resumes', 'thread' => 't_prepark_1', 'approval_id' => 'ap_pp', 'at_gate' => ['reached' => true, 'turn_state' => 'running', 'approval_state' => 'pending'],
                    'decision' => ['status' => 200], 'decided_seq' => 9, 'park_seq' => 10, 'human_actions' => 1, 'turn_after' => $settled('u_pp')],
                ['name' => 'collapsed-timeline-shows-failure', 'thread' => 't_timeline_1', 'turn' => $settled('u_t'), 'expanded' => 'false', 'summary' => '2 tool calls · 0.3 s · 1 failed',
                    'failures_text' => 'fetch_invoice failure '.AgentChatChecks::FAILURE_TEXT, 'ok_output_visible' => false],
                ['name' => 'turn-settled-once', 'turns' => [
                    ['thread' => 't_stream_1'] + $settled('u_s'), ['thread' => 't_replay_1'] + $settled('u_rp'), ['thread' => 't_approve_1'] + $settled('u_a'),
                    ['thread' => 't_question_1'] + $settled('u_q'), ['thread' => 't_retry_1'] + $settled('u_r1', 'failed', 'harness.error: provider_unavailable'),
                    ['thread' => 't_retry_1'] + $settled('u_r2'), ['thread' => 't_length_1'] + $settled('u_l', 'failed', 'output_limit'), ['thread' => 't_prepark_1'] + $settled('u_pp'),
                    ['thread' => 't_park_1', 'turnId' => 'u_p', 'state' => 'awaiting-human', 'outcome' => null, 'reason' => null],
                ], 'resettle' => ['attempted' => true, 'result' => 'refused turn.illegal']],
                ['name' => 'safe-markup', 'thread' => 't_markup_1', 'bold_rendered' => true, 'control_image_rendered' => true, 'image_srcs' => ['/lab/pixel.png'],
                    'protocol_relative_alt' => true, 'backslash_alt' => true, 'scripts' => 0, 'iframes' => 0, 'handlers' => 0, 'js_links' => 0, 'ran' => null, 'foreign_requests' => []],
                ['name' => 'knowledge-bridge', 'listings' => [
                    ['route' => 'sources', 'status' => 200, 'contractVersion' => 'g282.1', 'items' => 2], ['route' => 'search', 'status' => 200, 'contractVersion' => 'g282.1', 'items' => 1],
                    ['route' => 'facts', 'status' => 200, 'contractVersion' => 'g282.1', 'items' => 1]],
                    'other_owner_leaked' => false, 'no_actor_status' => 403, 'hits_rendered' => ['Refunds take 30 days.'],
                    'unknown_version' => ['error_text' => 'Refused: this data is contract version g282.9', 'hits_rendered' => 0]],
            ],
        ];
        $events = [];
        foreach ($run['scenarios'][10]['turns'] as $t) {
            if ($t['state'] === 'settled') {
                $events[] = ['type' => 'settled', 'thread' => $t['thread'], 'turn' => $t['turnId'], 'outcome' => $t['outcome'], 'reason' => $t['reason']];
            }
        }
        $events[] = ['type' => 'resume', 'thread' => 't_approve_1', 'turn' => 'u_a', 'actor' => 'human:ada', 'decisions' => [['approvalId' => 'ap_a', 'approved' => true]]];
        $events[] = ['type' => 'null-resume', 'thread' => 't_question_1', 'turn' => 'u_q', 'values' => ['day' => 'tue']];
        $events[] = ['type' => 'undo', 'op' => 'revert', 'id' => 'ud_1', 'thread' => 't_undo_1'];
        $events[] = ['type' => 'undo', 'op' => 'commit', 'id' => 'ud_2', 'thread' => 't_undo_1'];
        $events[] = ['type' => 'stream', 'thread' => 't_retry_1', 'turn' => 'u_r1', 'prompt' => 'retry: what is flaky question 7?'];
        $events[] = ['type' => 'stream', 'thread' => 't_retry_1', 'turn' => 'u_r2', 'prompt' => 'retry: what is flaky question 7?'];
        $events[] = ['type' => 'parking', 'thread' => 't_park_1', 'turn' => 'u_p', 'ids' => ['ap_p'], 'last_seq' => 8];
        $events[] = ['type' => 'resume', 'thread' => 't_prepark_1', 'turn' => 'u_pp', 'actor' => 'human:ada', 'decisions' => [['approvalId' => 'ap_pp', 'approved' => true]]];

        return [$run, $events];
    }

    /** @return array<string,mixed> */
    private function hostPath(string $name, string $c, string $path): array
    {
        return ['ecosystem' => 'packagist', 'name' => $name, 'kind' => 'host-path', 'commit' => str_repeat($c, 40), 'path' => $path, 'original' => ''];
    }

    /** A real .tgz holding package/package.json, as npm pack writes it. */
    private function tarball(string $dir, string $name, array $manifest): string
    {
        $tar = $dir.'/'.$name.'.tar';
        $phar = new PharData($tar);
        $phar->addFromString('package/package.json', (string) json_encode($manifest));
        $phar->compress(\Phar::GZ);
        unset($phar);
        $gz = $dir.'/'.$name.'.tar.gz';
        rename($gz, $dir.'/'.$name.'.tgz');
        @unlink($tar);

        return $dir.'/'.$name.'.tgz';
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('agent-chat-laravel-v1');
        if ($row['status'] !== LabTests::STATUS_APPROVED) {
            // As on the live lab: the migration requests approval; an agent gives it
            // while every lane is zero-paid. An ad-hoc model lane makes the test paid
            // (it goes back to awaiting a person), so then a person approves it.
            $tests = new LabTests;
            $row = $tests->isZeroPaid($row['id']) ? $tests->approveAsAgent($row['id'], 'test', 'zero-paid') : $tests->approve($row['id']);
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): AgentChatHost
    {
        return new class extends AgentChatHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The host must not be prepared for a refused lane.');
            }
        };
    }

    private function fixtureThatMustNotBuild(): AgentChatFixture
    {
        return new class extends AgentChatFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/agent-chat-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
