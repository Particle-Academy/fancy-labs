<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Passkeys\PasskeysBriefs;
use App\Lab\Passkeys\PasskeysCertificate;
use App\Lab\Passkeys\PasskeysChecks;
use App\Lab\Passkeys\PasskeysFixture;
use App\Lab\Passkeys\PasskeysPackages;
use App\Lab\Passkeys\PasskeysRunner;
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
use RuntimeException;
use Tests\TestCase;

/**
 * `passkeys`: a browser app built with fancy-passkeys-ui, driven in the
 * sidecar's headless browser with Chromium's virtual WebAuthn authenticator,
 * against a Laravel host (fancy-passkeys-php) and a Node host
 * (fancy-passkeys-js).
 *
 * What is tested here is the lab's side: the checks that judge a run, the
 * candidates, the fixture, the certificate and the wiring. The run itself is
 * the benchmark (`lab:run passkeys-laravel-v1 passkeys-node-v1 --review-policy=checks`).
 */
final class PasskeysBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    private const HTTPS = 'https://passkeys.test:4443';

    private const LOCAL = 'http://lab.localhost:4080';

    private const WRONG = 'http://evil.lab.localhost:4080';

    // ------------------------------------------------------------- the checks

    public function test_a_run_where_every_scenario_behaves_passes_every_step(): void
    {
        foreach (['boot', 'first use'] as $refusal) {
            $out = PasskeysChecks::evaluate($this->goodRun($refusal), []);

            $this->assertSame([], $out['failures'], $refusal);
            $this->assertSame(PasskeysChecks::STEPS, array_column($out['steps'], 'call'));
            foreach ($out['steps'] as $step) {
                $this->assertTrue($step['pass'], $step['call']);
                $this->assertNotSame('', $step['text'], $step['call']);
            }
        }
    }

    public function test_a_surface_that_drops_the_new_passkey_fails_only_its_own_step(): void
    {
        $run = $this->goodRun();
        $run['scenarios'][0]['surface_after_enrol'] = [];

        $failed = $this->failedSteps($run);
        $this->assertSame(['surface-shows-enrolled-passkey'], $failed);
    }

    public function test_a_sign_in_that_fails_or_happens_at_another_origin_fails(): void
    {
        $run = $this->goodRun();
        $run['scenarios'][0]['sign_in'] = ['status' => 'error', 'error' => 'verification_failed', 'status_code' => 401, 'code' => 'verification_failed', 'credential' => null, 'client_origin' => self::HTTPS];
        $this->assertContains('register-then-sign-in-https', $this->failedSteps($run));

        $run = $this->goodRun();
        $run['scenarios'][1]['register']['client_origin'] = self::WRONG;
        $this->assertContains('register-then-sign-in-localhost', $this->failedSteps($run));
    }

    public function test_a_replay_must_fail_at_the_consumed_challenge(): void
    {
        $run = $this->goodRun();
        $run['scenarios'][2]['same_state'] = ['status' => 401, 'code' => 'verification_failed'];
        $this->assertSame(['replayed-assertion'], $this->failedSteps($run), 'refused, but not at the challenge: the pull-first order is not what refused it');

        $run = $this->goodRun();
        $run['scenarios'][2]['fresh_state'] = ['status' => 200, 'code' => null];
        $this->assertSame(['replayed-assertion'], $this->failedSteps($run));
    }

    public function test_a_wrong_origin_assertion_must_reach_the_server_and_be_refused(): void
    {
        $run = $this->goodRun();
        $run['scenarios'][3]['reached_server'] = false;
        $this->assertSame(['wrong-origin-assertion'], $this->failedSteps($run), 'an assertion that never arrived tests nothing');

        $run = $this->goodRun();
        $run['scenarios'][3]['status_code'] = 200;
        $run['scenarios'][3]['session_after'] = PasskeysChecks::ACCOUNT;
        $this->assertSame(['wrong-origin-assertion'], $this->failedSteps($run));

        foreach (['origin_not_allowed', 'verification_failed'] as $code) {
            $run = $this->goodRun();
            $run['scenarios'][3]['code'] = $code;
            $this->assertSame([], $this->failedSteps($run), "{$code}: the backends differ here, and both refuse");
        }
    }

    public function test_a_clone_must_be_refused_redacted_and_flagged(): void
    {
        $run = $this->goodRun();
        $run['scenarios'][4]['flagged'] = false;
        $this->assertSame(['cloned-counter-assertion'], $this->failedSteps($run), 'refusing without the record throws the signal away');

        $run = $this->goodRun();
        $run['scenarios'][4]['code'] = 'counter_regressed';
        $this->assertSame(['cloned-counter-assertion'], $this->failedSteps($run), 'the precise code is an oracle: it must be redacted on the wire');
    }

    public function test_management_must_stage_the_revoke_and_the_revoked_passkey_must_stop_working(): void
    {
        $run = $this->goodRun();
        $run['scenarios'][5]['staged_confirm'] = false;
        $this->assertSame(['manage-list-and-revoke'], $this->failedSteps($run));

        $run = $this->goodRun();
        $run['scenarios'][5]['revoked_sign_in'] = ['status' => 'success', 'status_code' => 200];
        $this->assertSame(['manage-list-and-revoke'], $this->failedSteps($run));

        $run = $this->goodRun();
        $run['scenarios'][5]['listed_after_revoke'] = [['id' => 'laptop', 'cloned' => true], ['id' => 'phone', 'cloned' => false]];
        $this->assertSame(['manage-list-and-revoke'], $this->failedSteps($run));
    }

    public function test_an_ip_literal_origin_or_relying_party_must_never_get_a_ceremony(): void
    {
        $run = $this->goodRun();
        $run['scenarios'][6]['assertion_sent'] = true;
        $this->assertSame(['ip-literal-origin-browser'], $this->failedSteps($run));

        $run = $this->goodRun('first use');
        $run['scenarios'][7]['options_status'] = 200;
        $run['scenarios'][7]['options_issued'] = true;
        $this->assertSame(['ip-literal-config-refused'], $this->failedSteps($run));
    }

    public function test_a_scenario_the_driver_never_ran_or_that_stopped_fails_and_a_driver_error_fails(): void
    {
        $run = $this->goodRun();
        array_pop($run['scenarios']);
        $this->assertSame(['ip-literal-config-refused'], $this->failedSteps($run));

        $run = $this->goodRun();
        $run['scenarios'][2] = ['name' => 'replayed-assertion', 'error' => 'page.evaluate: boom'];
        $this->assertSame(['replayed-assertion'], $this->failedSteps($run));

        $run = $this->goodRun();
        $run['errors'] = ['the localhost backend did not start'];
        $this->assertContains('driver', array_column(PasskeysChecks::evaluate($run, [])['failures'], 'check'));
    }

    // -------------------------------------------------- candidates and fixture

    public function test_the_lab_knows_where_each_passkey_package_goes(): void
    {
        $installer = new CandidateInstaller;

        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-passkeys', 'repo' => 'fancy-passkeys-php'], $installer->resolve('fancy-passkeys-php'));
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-passkeys', 'repo' => 'fancy-passkeys-js'], $installer->resolve('fancy-passkeys-js'));
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-passkeys-ui', 'repo' => 'fancy-passkeys-ui'], $installer->resolve('fancy-passkeys-ui'));
        // The npm ones go only into the fixture project: an install into the
        // lab's node_modules would prune every other --no-save candidate.
        $this->assertSame(['host', 'fixture', 'fixture', 'venv'], array_column(PasskeysPackages::all(), 'target'));
    }

    public function test_the_fixture_refuses_without_the_ui_candidate_and_keys_on_what_it_installs(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        $fixture = new PasskeysFixture($root);

        try {
            $fixture->ensure();
            $this->fail('built a fixture with no UI candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-passkeys-ui', $e->getMessage());
        }

        $state = ['fancy-passkeys-ui' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-passkeys-ui', 'kind' => 'fixture-tarball', 'commit' => str_repeat('a', 40),
            'tarball' => '/x/ui.tgz', 'integrity' => 'sha512-one', 'original' => '']];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $first = $fixture->key();
        $this->assertSame(['fancy-passkeys-ui'], array_keys($fixture->candidates()));

        $state['fancy-passkeys-ui']['integrity'] = 'sha512-two';
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertNotSame($first, $fixture->key(), 'another tarball is another fixture');
    }

    public function test_the_laravel_host_is_the_sidecar_host_shape_with_the_passkeys_candidate(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.passkeys.root' => $root]);
        $host = SidecarHost::forPasskeys();

        $this->assertSame('fancy-passkeys-php', $host->repo());
        $this->assertSame(str_replace('\\', '/', $root), str_replace('\\', '/', $host->root()));
        $this->assertNull($host->candidate());

        File::put($root.'/lab-candidates.json', json_encode(['fancy-passkeys-php' => [
            'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-passkeys', 'kind' => 'host-path', 'commit' => str_repeat('b', 40), 'path' => '/x/pk', 'original' => '',
        ], 'fancy-service-token' => [
            'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-service-token', 'kind' => 'host-path', 'commit' => str_repeat('c', 40), 'path' => '/x/fst', 'original' => '',
        ]]));
        $this->assertSame(['fancy-passkeys-php' => ['name' => 'particle-academy/fancy-passkeys', 'kind' => 'composer', 'commit' => str_repeat('b', 40), 'path' => '/x/pk']],
            $host->labCandidatesRecord(), 'only its own candidate, in the shape UsedPackages::projectUsage credits');
        $this->assertSame('fancy-service-token', (new SidecarHost)->repo(), 'the sidecar host is unchanged');
    }

    public function test_a_path_candidate_is_credited_to_the_repo_its_record_names_not_a_guess_from_the_package_name(): void
    {
        // particle-academy/fancy-passkeys lives in the fancy-passkeys-php repo:
        // a guess from the package name ("fancy-passkeys") certifies nothing,
        // because lab:certify asks for the repo.
        $dir = $this->tempDir();
        $tree = $dir.'/tree';
        $package = ['name' => 'particle-academy/fancy-passkeys', 'version' => 'dev-lab-candidate',
            'dist' => ['type' => 'path', 'url' => $tree, 'reference' => 'abc123']];
        File::put($dir.'/composer.lock', json_encode(['packages' => [$package]]));
        File::ensureDirectoryExists($dir.'/vendor/composer');
        File::put($dir.'/vendor/composer/installed.json', json_encode(['packages' => [$package]]));
        File::put($dir.'/lab-candidates.json', json_encode(['fancy-passkeys-php' => [
            'name' => 'particle-academy/fancy-passkeys', 'kind' => 'composer', 'commit' => str_repeat('b', 40), 'path' => $tree,
        ]]));

        $used = UsedPackages::projectUsage($dir, ['particle-academy/fancy-passkeys'])['used'];

        $this->assertSame([['fancy-passkeys-php', str_repeat('b', 40)]], array_map(static fn (array $u): array => [$u['repo'], $u['reference']], $used));
    }

    public function test_the_certificate_is_made_locally_and_its_pin_is_the_spki_hash(): void
    {
        $dir = $this->tempDir();
        $pin = PasskeysCertificate::make('passkeys.test', $dir);

        $cert = (string) file_get_contents($dir.'/cert.pem');
        $parsed = openssl_x509_parse($cert);
        $this->assertSame('DNS:passkeys.test', $parsed['extensions']['subjectAltName']);
        $this->assertSame($pin, PasskeysCertificate::spki($cert));
        $this->assertSame(32, strlen((string) base64_decode($pin, true)));
        $this->assertTrue(openssl_x509_check_private_key($cert, (string) file_get_contents($dir.'/key.pem')));
    }

    // ------------------------------------------------------------------ wiring

    public function test_each_brief_is_an_approved_passkeys_test_with_only_the_zero_paid_lane(): void
    {
        $this->assertSame(['laravel', 'node'], array_column(PasskeysBriefs::all(), 'backend'));
        $this->assertContains('passkeys', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(PasskeysRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);

        foreach (PasskeysBriefs::all() as $b) {
            $test = (new LabTests)->findBySlug($b['slug']);
            $this->assertNotNull($test, $b['slug']);
            $this->assertSame([TestSpec::LAB_SITES, 'passkeys', 'approved'], [$test['lab'], $test['kind'], $test['status']]);
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertCount(1, $lanes);
            $this->assertSame(['php', 'reference', null, PasskeysRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        }
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new PasskeysRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => PasskeysRunner::REFERENCE], 'model');
        $report = (new PasskeysRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('passkeys', $report->toArray()['kind']);
    }

    public function test_a_passkeys_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'passkeys']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_passkeys_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => PasskeysRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('passkeys-laravel-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'register-then-sign-in-https', 'by' => 'browser', 'pass' => true, 'problems' => [], 'text' => '201 then 200']]], [], 'passkeys');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $dir = KitRunArtifacts::dir($laneId);
        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        foreach ([...PasskeysRunner::FILES, 'screenshots/wrong-origin-assertion.png', 'node-coverage/coverage-1-2-0.json'] as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = $dir->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count(PasskeysRunner::FILES) + 2, $listing['files']);

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('passkeys', $data['kind']);
            $this->assertSame('register-then-sign-in-https', $data['steps'][0]['call']);
            $this->getJson("/lab/lanes/{$laneId}/artifacts")->assertOk()->assertJsonPath('kind', 'passkeys');
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/Passkeys', CliSurfaces::WRITERS);
        $this->assertContains('lanes/passkeys', CliSurfaces::WRITERS);
    }

    public function test_the_kit_host_page_shows_the_passkeys_host_and_fixture_with_their_build_logs(): void
    {
        $root = $this->tempDir();
        config(['lab.passkeys.root' => $root, 'lab.sidecar.root' => $root.'/sidecar-none', 'lab.certify.candidates' => $root.'/lab-candidates.json']);
        File::ensureDirectoryExists($root.'/hosts/aaaaaaaaaaaa');
        File::put($root.'/hosts/aaaaaaaaaaaa/.sidecar-host.json', json_encode(['key' => 'aaaaaaaaaaaa', 'starter_commit' => str_repeat('7', 40), 'built_at' => '2026-11-13T20:00:00+00:00',
            'candidate' => ['name' => 'particle-academy/fancy-passkeys', 'commit' => str_repeat('b', 40)], 'timings_s' => ['composer install' => 20.7]]));
        File::put($root.'/hosts/aaaaaaaaaaaa/build.log', "### composer install\nok\n");
        File::ensureDirectoryExists($root.'/fixture/bbbbbbbbbbbb');
        File::put($root.'/fixture/bbbbbbbbbbbb/.fixture.json', json_encode(['key' => 'bbbbbbbbbbbb', 'built_at' => '2026-11-13T20:01:00+00:00',
            'candidates' => ['fancy-passkeys-ui' => ['name' => '@particle-academy/fancy-passkeys-ui', 'commit' => str_repeat('a', 40)]], 'timings_s' => ['npm install' => 2.7]]));
        File::put($root.'/fixture/bbbbbbbbbbbb/build.log', "### vite build\nok\n");

        $this->get('/records/kit-host')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Records/KitHost')
            ->where('sidecar_hosts.0.benchmark', 'passkeys')
            ->where('sidecar_hosts.0.candidate.commit', str_repeat('b', 40))
            ->where('sidecar_hosts.1.key', 'bbbbbbbbbbbb')
            ->where('sidecar_hosts.1.candidate.commit', str_repeat('a', 40))
            ->where('sidecar_hosts.1.building', false)
            ->where('sidecar_hosts.1.build_log_url', '/records/kit-host/bbbbbbbbbbbb/build-log'));

        $this->assertSame("### vite build\nok\n", $this->get('/records/kit-host/bbbbbbbbbbbb/build-log')->assertOk()->getContent());
        $this->assertNotNull(CliSurfaces::classify('passkeys-host', 'fixture/bbbbbbbbbbbb/.fixture.json'));
        $this->assertNotNull(CliSurfaces::classify('passkeys-host', 'hosts/aaaaaaaaaaaa/build.log'));
    }

    // ---------------------------------------------------------------- fixtures

    /** @return array<string,mixed> a driver result where every scenario behaved */
    private function goodRun(string $ipRefusal = 'boot'): array
    {
        $register = static fn (string $origin, string $id): array => [
            'register' => ['status' => 201, 'code' => null, 'client_origin' => $origin, 'credential' => $id],
            'surface_after_enrol' => [['id' => $id, 'cloned' => false]],
            'listed' => [['id' => $id, 'cloned' => false]],
            'authenticator' => [['id' => $id, 'rpId' => 'x', 'signCount' => 1, 'resident' => true]],
            'sign_in' => ['status' => 'success', 'error' => null, 'signed_in' => PasskeysChecks::ACCOUNT, 'status_code' => 200, 'code' => null, 'client_origin' => $origin, 'credential' => $id],
            'session_after' => PasskeysChecks::ACCOUNT,
            'screenshot' => 'screenshots/x.png',
        ];

        return [
            'backend' => 'node',
            'origins' => ['https' => self::HTTPS, 'localhost' => self::LOCAL, 'wrong' => self::WRONG, 'ip' => 'http://127.0.0.1:4080'],
            'errors' => [],
            'scenarios' => [
                ['name' => 'register-then-sign-in-https', 'phase' => 'https'] + $register(self::HTTPS, 'cred-https'),
                ['name' => 'register-then-sign-in-localhost', 'phase' => 'localhost'] + $register(self::LOCAL, 'laptop'),
                ['name' => 'replayed-assertion', 'same_state' => ['status' => 400, 'code' => 'challenge_not_found'], 'fresh_state' => ['status' => 401, 'code' => 'verification_failed'], 'session_after' => null],
                ['name' => 'wrong-origin-assertion', 'origin' => self::WRONG, 'sign_in' => ['status' => 'error'], 'status_code' => 400, 'code' => 'origin_not_allowed',
                    'client_origin' => self::WRONG, 'reached_server' => true, 'session_after' => null],
                ['name' => 'cloned-counter-assertion', 'warm_up' => ['status' => 'success'], 'counter_before_clone' => 4, 'status_code' => 401, 'code' => 'verification_failed', 'flagged' => true],
                ['name' => 'manage-list-and-revoke', 'surface_after_enrol' => [['id' => 'laptop', 'cloned' => true], ['id' => 'phone', 'cloned' => false]],
                    'listed_both' => [['id' => 'laptop', 'cloned' => true], ['id' => 'phone', 'cloned' => false]], 'staged_confirm' => true, 'revoke' => ['status' => 200, 'code' => null],
                    'listed_after_revoke' => [['id' => 'phone', 'cloned' => false]], 'phone_credential' => 'phone',
                    'revoked_sign_in' => ['status' => 'error', 'status_code' => 401, 'code' => 'verification_failed'],
                    'phone_sign_in' => ['status' => 'success', 'status_code' => 200, 'credential' => 'phone']],
                ['name' => 'ip-literal-origin-browser', 'origin' => 'http://127.0.0.1:4080', 'sign_in' => ['status' => 'error', 'error' => 'security_error'], 'assertion_sent' => false],
                $ipRefusal === 'boot'
                    ? ['name' => 'ip-literal-config-refused', 'booted' => false, 'refused_at' => 'boot', 'message' => 'TypeError: RelyingParty `id` must be a domain name']
                    : ['name' => 'ip-literal-config-refused', 'booted' => true, 'refused_at' => 'first use', 'options_status' => 500, 'options_issued' => false],
            ],
        ];
    }

    /** @return list<string> the steps that failed */
    private function failedSteps(array $run): array
    {
        return array_values(array_column(array_filter(PasskeysChecks::evaluate($run, [])['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('passkeys-laravel-v1');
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

    private function fixtureThatMustNotBuild(): PasskeysFixture
    {
        return new class extends PasskeysFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/passkeys-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
