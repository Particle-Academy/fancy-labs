<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\FancyLiveChecks;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\LaravelHost\LaravelHostScenarios;
use App\Lab\LaravelHost\StepBook;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `fancy-live-host-v1`: particle-academy/fancy-live in a REAL Laravel host
 * (the starter kit, the candidate, and the half a consumer writes, the overlay
 * lanes/laravel-host/fancy-live/host), publishing to the lab's fake Pusher
 * HTTP API.
 *
 * The runs under tests/Fixtures/laravel-host/fancy-live are REAL captures
 * (LaravelHostRunner::capture): `good` at the candidate (main, 35d778b), and
 * one per deliberately broken host, each built from a copy of the candidate
 * with ONE patch (named in the fixture's `sabotage`). Each fails exactly its
 * step, the good one none: a check that passes every host proves nothing.
 * Every step also has a mutant that fails exactly it.
 */
final class LaravelHostFancyLiveTest extends TestCase
{
    private const LANE = 'fancy-live';

    public function test_the_real_good_run_passes_every_step(): void
    {
        $out = FancyLiveChecks::evaluate($this->real('good'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(FancyLiveChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(FancyLiveChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_good_run_is_a_real_capture_of_every_scenario_and_the_client_leg(): void
    {
        $run = $this->real('good');
        $this->assertSame('none', $run['sabotage']);
        $this->assertSame('fancy-live', $run['repo']);
        $this->assertTrue($run['fixture_visible']);
        $this->assertSame(LaravelHostScenarios::inProcess('fancy-live'), array_keys($run['inproc']['scenarios']));
        $this->assertSame('0.1.0', $run['inproc']['versions']['fancy-live']['changelog']);
        $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+$#', $run['base']);
        $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+$#', $run['aux']);
        // The host really broadcast through the package: one request reached the fake API.
        $this->assertCount(1, $run['live']['touch_requests']);
        $this->assertSame(200, $run['live']['login']['status']);
    }

    /** @return array<string, array{0:string, 1:list<string>}> */
    public static function brokenHosts(): array
    {
        return [
            // LiveBroadcaster::auth() no longer refuses a request with no user.
            'the package signs for a missing user' => ['live-guard-dropped', ['auth-denied']],
            // Publisher signs "POST\npath\nquery\n": one trailing newline.
            'the HTTP API signature is over the wrong string' => ['live-sign-string', ['publish-wire']],
            // Publisher's payload limit raised from 10,000 bytes to 1,000,000.
            'an oversized payload is sent' => ['live-limit-removed', ['publish-limits']],
            // NativeHttpTransport follows redirects.
            'the transport follows a redirect' => ['live-follows-redirect', ['failure-handling']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('brokenHosts')]
    public function test_a_deliberately_broken_host_fails_exactly_its_step(string $fixture, array $expected): void
    {
        $run = $this->real($fixture);
        $this->assertSame($fixture, $run['sabotage'], 'a broken-host fixture names its patch');

        $this->assertSame($expected, $this->failed(FancyLiveChecks::evaluate($run)));
    }

    /**
     * Each mutant breaks one fact the run recorded, and must fail exactly the
     * steps named. They pin the checks themselves, not the host.
     *
     * @return array<string, array{0:list<string>, 1:callable}>
     */
    public static function mutants(): array
    {
        $secret = 'lab-fixture-secret-9f2c4e1a';

        return [
            'a guest was signed' => [['auth-private'], static function (array &$r): void {
                $r['live']['guest'] = ['status' => 200, 'body' => '{"auth":"lab-public-key:abc"}', 'type' => 'application/json', 'location' => null];
            }],
            'the private signature is wrong' => [['auth-private'], static function (array &$r): void {
                $r['live']['private_own']['body'] = '{"auth":"lab-public-key:'.str_repeat('0', 64).'"}';
            }],
            'a JSONP answer' => [['auth-private'], static function (array &$r): void {
                $r['live']['private_jsonp']['body'] = 'lab_jsonp_probe('.$r['live']['private_jsonp']['body'].');';
            }],
            'another user\'s room was signed' => [['auth-denied'], static function (array &$r): void {
                $r['live']['private_other'] = ['status' => 200, 'body' => '{"auth":"lab-public-key:abc"}', 'type' => 'application/json', 'location' => null];
            }],
            'the policy was asked without a user' => [['auth-denied'], static function (array &$r): void {
                $r['inproc']['scenarios']['guard-no-user']['policy_calls'] = 1;
            }],
            'an encrypted channel was signed in-process' => [['auth-denied'], static function (array &$r): void {
                $r['inproc']['scenarios']['guard-public-channel']['threw']['private-encrypted-plain'] = null;
            }],
            'the presence identity came from the request' => [['auth-presence'], static function (array &$r): void {
                $body = json_decode($r['live']['presence']['body'], true);
                $body['channel_data'] = json_encode(['user_id' => 999, 'user_info' => ['name' => 'Room Owner']]);
                $r['live']['presence']['body'] = json_encode($body);
            }],
            'two requests for one broadcast' => [['publish-wire'], static function (array &$r): void {
                $r['live']['touch_requests'][] = $r['live']['touch_requests'][0];
            }],
            'body_md5 is not the body\'s' => [['publish-wire'], static function (array &$r): void {
                $r['inproc']['scenarios']['publish-direct']['requests'][0]['body'] .= ' ';
            }],
            'the sender was not excluded' => [['publish-wire'], static function (array &$r): void {
                $body = json_decode($r['live']['touch_requests'][0]['body'], true);
                unset($body['socket_id']);
                $r['live']['touch_requests'][0]['body'] = json_encode($body);
            }],
            'a refused payload reached the API' => [['publish-limits'], static function (array &$r): void {
                $r['inproc']['scenarios']['limit-payload']['requests'] = [['method' => 'POST']];
            }],
            'a reserved event refused for the wrong reason' => [['publish-limits'], static function (array &$r): void {
                $r['inproc']['scenarios']['limit-reserved-event']['reason'] = 'invalid_channel';
            }],
            'a 500 read as success' => [['failure-handling'], static function (array &$r): void {
                $r['inproc']['scenarios']['fail-http-500']['threw'] = null;
            }],
            'a retry after a 401' => [['failure-handling'], static function (array &$r): void {
                $r['inproc']['scenarios']['fail-http-401']['requests'][] = $r['inproc']['scenarios']['fail-http-401']['requests'][0];
            }],
            'a slow refusal' => [['failure-handling'], static function (array &$r): void {
                $r['inproc']['scenarios']['fail-unreachable']['elapsed_ms'] = 9000;
            }],
            'a path in the endpoint accepted' => [['failure-handling'], static function (array &$r): void {
                $r['inproc']['scenarios']['fail-bad-config']['reasons']['path'] = null;
            }],
            'the secret in a response' => [['secret-hygiene'], static function (array &$r) use ($secret): void {
                $r['live']['bodies'][] = '{"secret":"'.$secret.'"}';
            }],
            'the secret in the log' => [['secret-hygiene'], static function (array &$r) use ($secret): void {
                $r['live']['log'] = '[error] publish failed with '.$secret;
            }],
            'the secret in a dump' => [['secret-hygiene'], static function (array &$r) use ($secret): void {
                $r['inproc']['scenarios']['secret-debug']['print_r'] .= $secret;
            }],
            '/up is a 500' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['status'] = 500;
            }],
            '/up is a 200 that is not the health answer' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['health_page'] = false;
            }],
            'no version recorded' => [['versions'], static function (array &$r): void {
                $r['inproc']['versions']['fancy-live']['changelog'] = null;
            }],
            'a scenario never observed' => [['publish-limits'], static function (array &$r): void {
                unset($r['inproc']['scenarios']['limit-duplicate']);
            }],
        ];
    }

    /** @param list<string> $steps */
    #[DataProvider('mutants')]
    public function test_each_mutant_fails_exactly_its_step(array $steps, callable $mutate): void
    {
        $run = $this->real('good');
        $mutate($run);

        $this->assertSame($steps, $this->failed(FancyLiveChecks::evaluate($run)));
    }

    public function test_every_step_is_failed_alone_by_some_mutant(): void
    {
        $alone = [];
        foreach (self::mutants() as [$steps]) {
            if (count($steps) === 1) {
                $alone[] = $steps[0];
            }
        }

        $this->assertSame(FancyLiveChecks::STEPS, array_values(array_intersect(FancyLiveChecks::STEPS, $alone)));
    }

    public function test_unknown_is_never_a_pass_and_never_a_fail(): void
    {
        // The server is not reading the seeded database: every live step is unknown.
        $run = $this->real('good');
        $run['fixture_visible'] = false;
        $out = FancyLiveChecks::evaluate($run);
        $this->assertSame(['auth-private', 'auth-denied', 'auth-presence', 'publish-wire', 'secret-hygiene'], $this->failed($out));
        $this->assertTrue(StepBook::onlyUnknown($out['failures']));

        // ...but a real in-process failure in a live step is still a failure.
        $run['inproc']['scenarios']['guard-no-user']['policy_calls'] = 1;
        $out = FancyLiveChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'auth-denied')['unknown']);
        $this->assertFalse(StepBook::onlyUnknown($out['failures']));
    }

    public function test_a_capture_error_fails_and_an_empty_run_passes_nothing(): void
    {
        $run = $this->real('good');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertNotSame([], FancyLiveChecks::evaluate($run)['failures']);

        $run = $this->real('good');
        $run['live']['errors'] = ['the client leg died'];
        $this->assertNotSame([], FancyLiveChecks::evaluate($run)['failures']);

        $out = FancyLiveChecks::evaluate([]);
        $this->assertSame(FancyLiveChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    public function test_the_brief_names_every_check_in_order_and_the_script_every_step(): void
    {
        $brief = LaravelHostBriefs::find('fancy-live-host-v1');
        $this->assertSame('fancy-live', $brief['repo']);
        preg_match_all('/^- ([a-z-]+):/m', $brief['structural'], $named);
        $this->assertSame(FancyLiveChecks::STEPS, $named[1]);

        $doc = LaravelHostScenarios::load('fancy-live');
        $this->assertSame(array_values(array_diff(FancyLiveChecks::STEPS, ['host-boots', 'versions'])), array_keys($doc['steps']));
        $ids = LaravelHostScenarios::inProcess('fancy-live');
        $this->assertSame(array_values(array_unique($ids)), $ids);
        $this->assertTrue(LaravelHostScenarios::hasAux('fancy-live'));
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array<string,mixed> */
    private function step(array $out, string $call): array
    {
        foreach ($out['steps'] as $step) {
            if ($step['call'] === $call) {
                return $step;
            }
        }
        $this->fail("no step {$call}");
    }

    /** @return array<string,mixed> */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/laravel-host/'.self::LANE."/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }
}
