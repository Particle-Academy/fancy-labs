<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Sidecar\LeakScan;
use App\Lab\Sidecar\SidecarBriefs;
use App\Lab\Sidecar\SidecarChecks;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Sidecar\SidecarPackages;
use App\Lab\Sidecar\SidecarRunner;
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
 * `sidecar-auth`: a Laravel host signs its calls to a real Python (FastAPI) and
 * a real Node (node:http) sidecar with fancy-service-token, and each sidecar
 * verifies them with its own leg of the package before reading the body.
 *
 * What is tested here is the lab's side: the checks that judge a run, the leak
 * scan, the coverage derivation, the candidates and the wiring. The run itself
 * is the benchmark (`lab:run sidecar-auth-python-v1 --review-policy=checks`).
 */
final class SidecarAuthTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = 'lab-1-sidecar';

    private const UNTIL = 1_800_000_100;

    // ------------------------------------------------------------- the checks

    public function test_a_run_where_every_scenario_behaves_passes_every_step(): void
    {
        foreach (['python', 'node'] as $sidecar) {
            [$driver, $events, $log] = $this->goodRun($sidecar);
            $out = SidecarChecks::evaluate($driver, $events, $log, $this->context($sidecar));

            $this->assertSame([], $out['failures'], $sidecar);
            $this->assertCount(count(SidecarChecks::SCENARIOS), $out['steps']);
            $this->assertSame(array_keys(SidecarChecks::SCENARIOS), array_column($out['steps'], 'call'));
            foreach ($out['steps'] as $step) {
                $this->assertTrue($step['pass'], $step['call']);
            }
        }
    }

    public function test_a_refusal_after_the_body_was_read_fails(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $events = $this->mutate($events, 'expired', fn (array $e): array => ['at_response_start' => ['receive_calls' => 1, 'body_bytes_to_app' => 4096]] + $e);

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('python')), 'expired', 'body');

        [$driver, $events, $log] = $this->goodRun('node');
        $events = $this->mutate($events, 'replayed', fn (array $e): array => ['at_response_start' => ['did_read' => true, 'body_listeners' => 0, 'body_bytes_to_app' => 0]] + $e);
        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('node')), 'replayed', 'body');
    }

    public function test_a_refusal_that_carried_no_body_proves_nothing_and_fails(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $events = $this->mutate($events, 'missing', fn (array $e): array => ['content_length' => 0] + $e);

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('python')), 'missing', 'no body');
    }

    public function test_the_wrong_reason_fails(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $driver = $this->mutateDriver($driver, 'tampered', fn (array $r): array => array_replace_recursive($r, ['response' => ['www_authenticate' => 'FancyServiceToken error="malformed"']]));

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('python')), 'tampered', 'bad_signature');
    }

    public function test_the_0_1_0_refusal_body_fails(): void
    {
        // fancy-service-token 0.1.0 put the reason in the body; 0.2.0 sends the
        // Fancy error envelope {error, message, requestId} and nothing else.
        [$driver, $events, $log] = $this->goodRun('node');
        $driver = $this->mutateDriver($driver, 'expired', fn (array $r): array => array_replace($r, ['response' => array_replace($r['response'], ['json' => ['error' => 'service_token_refused', 'reason' => 'expired']])]));

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('node')), 'expired', 'error envelope');
    }

    public function test_a_refusal_request_id_cannot_end_with_a_newline(): void
    {
        [$driver, $events, $log] = $this->goodRun('node');
        $driver = $this->mutateDriver($driver, 'expired', fn (array $r): array => array_replace_recursive($r, ['response' => ['json' => ['requestId' => "safe-id\n"]]]));

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('node')), 'expired', 'unsafe');
    }

    public function test_a_refusal_must_use_the_service_token_authentication_scheme(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $driver = $this->mutateDriver($driver, 'tampered', fn (array $r): array => array_replace_recursive($r, ['response' => ['www_authenticate' => 'Bearer error="bad_signature"']]));

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('python')), 'tampered', 'WWW-Authenticate');
    }

    public function test_a_refused_call_whose_handler_ran_fails(): void
    {
        [$driver, $events, $log] = $this->goodRun('node');
        $events = $this->mutate($events, 'wrong-audience', fn (array $e): array => ['handler_entered' => true] + $e);

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('node')), 'wrong-audience', 'handler');
    }

    public function test_the_previous_key_accepted_after_its_window_fails(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $driver = $this->mutateDriver($driver, 'rotation-previous-held-after-window', fn (array $r): array => array_replace($r, ['response' => ['status' => 200, 'json' => ['ok' => true], 'www_authenticate' => null, 'cache_control' => null]]));

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('python')), 'rotation-previous-held-after-window', '401');
    }

    public function test_an_after_window_call_sent_inside_the_window_proves_nothing_and_fails(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $driver = $this->mutateDriver($driver, 'rotation-previous-fresh-after-window', fn (array $r): array => ['sent_at' => self::UNTIL] + $r);

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('python')), 'rotation-previous-fresh-after-window', 'window');
    }

    public function test_the_request_id_must_reach_the_handler_and_the_log(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $this->assertFailed(SidecarChecks::evaluate($driver, $events, str_replace('rid='.self::PREFIX.'-valid', 'rid=-', $log), $this->context('python')), 'valid', 'log');

        $driver = $this->mutateDriver($driver, 'valid', fn (array $r): array => array_replace_recursive($r, ['response' => ['json' => ['request_id' => 'something-else']]]));
        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('python')), 'valid', 'request id');
    }

    public function test_an_unsafe_incoming_request_id_must_be_replaced(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $driver = $this->mutateDriver($driver, 'unsafe-request-id', fn (array $r): array => array_replace_recursive($r, ['response' => ['json' => ['request_id' => 'not-a-uuid']]]));

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('python')), 'unsafe-request-id', 'UUID');
    }

    public function test_a_missing_or_duplicated_event_fails_and_a_driver_error_fails(): void
    {
        [$driver, $events, $log] = $this->goodRun('python');
        $without = array_values(array_filter($events, static fn (array $e): bool => $e['scenario'] !== 'replayed'));
        $this->assertFailed(SidecarChecks::evaluate($driver, $without, $log, $this->context('python')), 'replayed', 'event');

        $twice = [...$events, ...array_values(array_filter($events, static fn (array $e): bool => $e['scenario'] === 'missing'))];
        $this->assertFailed(SidecarChecks::evaluate($driver, $twice, $log, $this->context('python')), 'missing', 'event');

        $driver['errors'] = ['RuntimeException: boom'];
        $out = SidecarChecks::evaluate($driver, $events, $log, $this->context('python'));
        $this->assertContains('driver', array_column($out['failures'], 'check'));
    }

    public function test_a_scenario_the_driver_never_sent_fails(): void
    {
        [$driver, $events, $log] = $this->goodRun('node');
        $driver['scenarios'] = array_values(array_filter($driver['scenarios'], static fn (array $s): bool => $s['name'] !== 'expired'));

        $this->assertFailed(SidecarChecks::evaluate($driver, $events, $log, $this->context('node')), 'expired', 'never sent');
    }

    // --------------------------------------------------------------- the leak scan

    public function test_the_leak_scan_finds_a_token_a_token_part_and_a_secret_in_any_encoding(): void
    {
        $dir = $this->tempDir();
        $secret = random_bytes(32);
        $token = 'fst1.'.rtrim(strtr(base64_encode(str_repeat('p', 60)), '+/', '-_'), '=').'.'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $needles = LeakScan::needles([$token], [$secret]);
        File::put($dir.'/clean.log', "INFO rid=lab-1 service token refused: expired\n");

        $scan = LeakScan::scan($dir, $needles);
        $this->assertSame([], $scan['hits']);
        $this->assertSame(1, $scan['files']);
        $this->assertGreaterThan(6, $scan['needles']);

        foreach ([$token, explode('.', $token)[2], bin2hex($secret), base64_encode($secret), rtrim(strtr(base64_encode($secret), '+/', '-_'), '='), $secret] as $i => $leak) {
            File::put($dir."/leak-{$i}.log", "x {$leak} y");
        }
        $hits = LeakScan::scan($dir, $needles)['hits'];
        $this->assertCount(6, array_unique(array_column($hits, 'file')));
        foreach ($hits as $hit) {
            $this->assertStringNotContainsString(bin2hex($secret), json_encode($hit), 'a hit names the needle by label, never by value');
        }
    }

    public function test_a_leak_scan_with_nothing_to_search_for_refuses_rather_than_passing(): void
    {
        $this->expectException(RuntimeException::class);
        LeakScan::scan($this->tempDir(), []);
    }

    // ------------------------------------------------------------- what the run used

    public function test_a_python_sidecar_credits_only_measured_first_party_execution_at_its_commit(): void
    {
        $sha = str_repeat('a', 40);
        $report = PythonBehaviourFixture::report($this->tempDir(), 'fancy-service-token', $sha, 'fancy-service-token-py');
        $report['distributions'][] = ['name' => 'fancy-holy-sheet', 'version' => '0.9.1', 'url' => null, 'commit' => null];
        $used = UsedPackages::fromPythonReport($report);

        $this->assertSame([
            ['repo' => 'fancy-service-token-py', 'name' => 'fancy-service-token', 'ecosystem' => 'pypi', 'version' => '1.2.3', 'reference' => $sha],
        ], $used, 'Setup-only imports are diagnostic, never executed-package credit.');
        $this->assertSame([], UsedPackages::fromPythonReport(null));
    }

    public function test_a_node_sidecar_credits_a_candidate_tarball_only_while_its_integrity_matches(): void
    {
        $base = $this->tempDir();
        $sha = str_repeat('b', 40);
        File::ensureDirectoryExists($base.'/node_modules/@particle-academy/fancy-service-token');
        File::put($base.'/node_modules/@particle-academy/fancy-service-token/package.json', json_encode(['name' => '@particle-academy/fancy-service-token', 'version' => '0.1.0',
            'repository' => ['url' => 'git+https://github.com/Particle-Academy/fancy-service-token-js.git']]));
        File::put($base.'/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/@particle-academy/fancy-service-token' => [
            'version' => '0.1.0', 'resolved' => 'file:x.tgz', 'integrity' => 'sha512-good']]]));
        $candidates = ['fancy-service-token-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-service-token', 'commit' => $sha, 'integrity' => 'sha512-good']];

        $this->assertSame([['repo' => 'fancy-service-token-js', 'name' => '@particle-academy/fancy-service-token', 'ecosystem' => 'npm', 'version' => '0.1.0', 'reference' => $sha]],
            UsedPackages::fromLabNpm($base, ['@particle-academy/fancy-service-token', 'left-pad'], $candidates));

        $candidates['fancy-service-token-js']['integrity'] = 'sha512-other';
        $this->expectException(RuntimeException::class);
        UsedPackages::fromLabNpm($base, ['@particle-academy/fancy-service-token'], $candidates);
    }

    public function test_a_sidecar_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'sidecar-auth']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    // -------------------------------------------------------------- candidates

    public function test_the_lab_knows_where_each_leg_comes_from(): void
    {
        $installer = new CandidateInstaller;

        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-service-token', 'repo' => 'fancy-service-token'], $installer->resolve('fancy-service-token'));
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-service-token', 'repo' => 'fancy-service-token-py'], $installer->resolve('fancy-service-token-py'));
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-service-token', 'repo' => 'fancy-service-token-js'], $installer->resolve('fancy-service-token-js'));
        $this->assertSame(['fancy-service-token', 'fancy-service-token-js', 'fancy-service-token-py'], array_keys(SidecarPackages::all()));
    }

    public function test_the_host_installs_only_a_recorded_php_candidate_and_names_it_in_its_key(): void
    {
        config(['lab.certify.candidates' => $this->tempDir().'/lab-candidates.json']);
        $host = new SidecarHost($this->tempDir());

        $this->assertNull($host->candidate(), 'nothing installed: the lane refuses rather than running without the signer');

        File::put((string) config('lab.certify.candidates'), json_encode(['fancy-service-token' => [
            'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-service-token', 'kind' => 'host-path', 'commit' => str_repeat('c', 40), 'path' => '/x/fst-cccc', 'original' => '',
        ]]));
        $this->assertSame(str_repeat('c', 40), $host->candidate()['commit']);
        $this->assertSame(['name' => 'particle-academy/fancy-service-token', 'kind' => 'composer', 'commit' => str_repeat('c', 40), 'path' => '/x/fst-cccc'],
            $host->labCandidatesRecord()['fancy-service-token'], 'recorded in the shape UsedPackages::projectUsage credits');
    }

    // ------------------------------------------------------------------ wiring

    public function test_each_brief_is_an_approved_sidecar_test_with_only_the_zero_paid_sidecar_lane(): void
    {
        $this->assertSame(['python', 'node'], array_column(SidecarBriefs::all(), 'sidecar'));
        $this->assertContains('sidecar', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(SidecarRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);

        foreach (SidecarBriefs::all() as $b) {
            $test = (new LabTests)->findBySlug($b['slug']);
            $this->assertNotNull($test, $b['slug']);
            $this->assertSame([TestSpec::LAB_SITES, 'sidecar', 'approved'], [$test['lab'], $test['kind'], $test['status']]);
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertCount(1, $lanes);
            $this->assertSame(['php', 'reference', null, SidecarRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        }
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new SidecarRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => SidecarRunner::REFERENCE], 'model');
        $report = (new SidecarRunner($this->hostThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('sidecar-auth', $report->toArray()['kind']);
    }

    public function test_the_run_page_shows_a_sidecar_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => SidecarRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('sidecar-auth-python-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'valid', 'by' => 'laravel', 'pass' => true, 'problems' => [], 'text' => '200']]], [], 'sidecar-auth');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $dir = KitRunArtifacts::dir($laneId);
        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach (SidecarRunner::FILES as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }
        File::ensureDirectoryExists($root.'/node-coverage');
        File::put($root.'/node-coverage/coverage-1-2-0.json', '{}');

        try {
            $listing = $dir->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(SidecarRunner::FILES) + 1, $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('sidecar-auth', $data['kind']);
            $this->assertSame('valid', $data['steps'][0]['call']);
            $this->getJson("/lab/lanes/{$laneId}/artifacts")->assertOk()->assertJsonPath('kind', 'sidecar-auth');
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/Sidecar', CliSurfaces::WRITERS);
        $this->assertContains('lanes/sidecar', CliSurfaces::WRITERS);
    }

    public function test_the_kit_host_page_shows_the_sidecar_host_its_build_log_and_the_fixture_candidates(): void
    {
        $root = $this->tempDir();
        config(['lab.sidecar.root' => $root, 'lab.certify.candidates' => $root.'/lab-candidates.json']);
        File::ensureDirectoryExists($root.'/hosts/abcdef012345');
        File::put($root.'/hosts/abcdef012345/.sidecar-host.json', json_encode(['key' => 'abcdef012345', 'starter_commit' => str_repeat('7', 40), 'built_at' => '2026-11-12T20:00:00+00:00',
            'candidate' => ['name' => 'particle-academy/fancy-service-token', 'commit' => str_repeat('c', 40)], 'timings_s' => ['composer install' => 30.1]]));
        File::put($root.'/hosts/abcdef012345/build.log', "### composer install\nok\n");
        File::put($root.'/lab-candidates.json', json_encode(['fancy-service-token-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-service-token', 'kind' => 'tarball',
            'commit' => str_repeat('d', 40), 'integrity' => 'sha512-x', 'original' => '']]));

        $this->get('/records/kit-host')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Records/KitHost')
            ->where('sidecar_hosts.0.key', 'abcdef012345')
            ->where('sidecar_hosts.0.candidate.commit', str_repeat('c', 40))
            ->where('sidecar_hosts.0.build_log_url', '/records/kit-host/abcdef012345/build-log')
            ->where('lane_candidates.0.package', 'fancy-service-token-js')
            ->where('lane_candidates.0.restores_to', '(unknown; restore refused)')
            ->where('lane_candidates.0.integrity', 'sha512-x'));

        $this->assertSame("### composer install\nok\n", $this->get('/records/kit-host/abcdef012345/build-log')->assertOk()->getContent());
        $this->assertNotNull(CliSurfaces::classify('sidecar-host', 'hosts/abcdef012345/.sidecar-host.json'));
        $this->assertNotNull(CliSurfaces::classify('sidecar-host', 'hosts/abcdef012345/build.log'));
    }

    // ------------------------------------------------------------------ fixtures

    /** @return array{0: array<string,mixed>, 1: list<array<string,mixed>>, 2: string} */
    private function goodRun(string $sidecar): array
    {
        $scenarios = [];
        $events = [];
        $log = '';
        $kids = ['previous' => 'k-prev', 'current' => 'k-cur'];
        $uuid = '0b6c1a7e-3f4d-4e2a-9c1b-2d3e4f5a6b7c';

        foreach (SidecarChecks::SCENARIOS as $name => $want) {
            $after = $want['after_window'] ?? false;
            $sentAt = $after ? self::UNTIL + 1 : self::UNTIL - 50;
            $rid = match ($name) {
                'valid' => self::PREFIX.'-valid',
                'unsafe-request-id' => $uuid,
                default => self::PREFIX.'-'.$name,
            };
            $kid = $kids[$want['kid'] ?? 'current'];
            $ok = $want['status'] === 200;
            $scenarios[] = [
                'name' => $name, 'sent_at' => $sentAt, 'request_bytes' => 61234,
                'token' => $name === 'missing' ? null : ['kid' => $kid, 'iat' => $sentAt, 'exp' => $sentAt + 60, 'rid' => $rid],
                'response' => $ok
                    ? ['status' => 200, 'json' => ['ok' => true, 'request_id' => $rid, 'pages' => 200, 'kid' => $kid], 'www_authenticate' => null, 'cache_control' => null]
                    : ['status' => 401, 'json' => ['error' => 'service_token_refused', 'message' => 'The service token was refused.', 'requestId' => self::PREFIX.'-'.$name],
                        'www_authenticate' => 'FancyServiceToken error="'.$want['reason'].'"', 'cache_control' => 'no-store'],
            ];
            $start = $sidecar === 'python'
                ? ['receive_calls' => $ok ? 2 : 0, 'body_bytes_to_app' => $ok ? 61234 : 0]
                : ['did_read' => $ok, 'body_listeners' => 0, 'body_bytes_to_app' => $ok ? 61234 : 0];
            $events[] = ['scenario' => $name, 'method' => 'POST', 'path' => '/ocr', 'status' => $ok ? 200 : 401, 'content_length' => 61234,
                'handler_entered' => $ok, 'handler_request_id' => $ok ? $rid : null, 'at_response_start' => $start];
            $log .= $ok
                ? "2026-11-12 INFO sidecar rid={$rid} ocr invoice-{$name}: 200 pages for request {$rid}\n"
                : "2026-11-12 WARNING fancy_service_token rid=- service token refused: {$want['reason']}\n";
        }

        return [['scenarios' => $scenarios, 'errors' => [], 'ingress' => ['valid' => ['status' => 200], 'unsafe-request-id' => ['status' => 200]]], $events, $log];
    }

    /** @return array<string,mixed> */
    private function context(string $sidecar): array
    {
        return ['sidecar' => $sidecar, 'request_id_prefix' => self::PREFIX, 'accept_until' => self::UNTIL,
            'previous_kid' => 'k-prev', 'current_kid' => 'k-cur', 'unsafe_request_id' => 'not a safe id; <script>'];
    }

    private function mutate(array $events, string $scenario, callable $change): array
    {
        return array_map(static fn (array $e): array => $e['scenario'] === $scenario ? $change($e) : $e, $events);
    }

    private function mutateDriver(array $driver, string $scenario, callable $change): array
    {
        $driver['scenarios'] = array_map(static fn (array $s): array => $s['name'] === $scenario ? $change($s) : $s, $driver['scenarios']);

        return $driver;
    }

    private function assertFailed(array $out, string $scenario, string $needle): void
    {
        $step = collect($out['steps'])->firstWhere('call', $scenario);
        $this->assertNotNull($step, "{$scenario} has a step");
        $this->assertFalse($step['pass'], "{$scenario} must fail");
        $this->assertStringContainsString($needle, implode(' ', $step['problems']));
        $this->assertNotSame([], $out['failures']);
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/sidecar-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('sidecar-auth-python-v1');
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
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
}
