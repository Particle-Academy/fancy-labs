<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\Cowork\CoworkBriefs;
use App\Lab\Cowork\CoworkFixture;
use App\Lab\Cowork\CoworkNodeHost;
use App\Lab\Cowork\CoworkPackages;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * cowork-node-v1: the `cowork` benchmark's scenarios and checks with
 * fancy-cowork-js (@particle-academy/fancy-cowork) as the server, a node:http
 * host, over Genie's WebSockets service. A NEW test beside cowork-laravel-v2,
 * drafted and waiting for a person's approval.
 */
final class CoworkNodeLaneTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------------- the test

    public function test_the_node_test_is_a_draft_awaiting_approval_that_nothing_here_approves(): void
    {
        $test = (new LabTests)->findBySlug('cowork-node-v1');
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'cowork', 'awaiting_approval', 1], [$test['lab'], $test['kind'], $test['status'], (int) $test['revision']]);
        $this->assertNotSame('builtin', $test['author'], 'a builtin is seeded approved; this is not');
        $this->assertSame(CoworkBriefs::find('cowork-node-v1')['structural'], $test['structural']);
        $this->assertTrue(hash_equals($test['digest'], LabTests::specOf($test)->digest()));

        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, CoworkRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        // Idempotent, and never approves.
        $migration = require database_path('migrations/2026_11_15_000200_add_cowork_node_test.php');
        $migration->up();
        $this->assertSame(1, DB::table('lab_tests')->where('slug', 'cowork-node-v1')->count());
        $this->assertSame('awaiting_approval', (new LabTests)->findBySlug('cowork-node-v1')['status']);
        $source = (string) file_get_contents(database_path('migrations/2026_11_15_000200_add_cowork_node_test.php'));
        $this->assertStringNotContainsString('->approve(', $source);
    }

    public function test_the_laravel_tests_are_untouched_and_the_node_brief_is_kept_out_of_the_seeded_list(): void
    {
        // Migration 2026_11_14_000100 approves every brief in CoworkBriefs::all() it has not seen.
        $this->assertSame(['cowork-laravel-v1', 'cowork-laravel-v2'], array_column(CoworkBriefs::all(), 'slug'));
        $this->assertSame(['cowork-node-v1'], array_column(CoworkBriefs::node(), 'slug'));
        $this->assertSame('node', CoworkBriefs::find('cowork-node-v1')['backend']);
        foreach (['cowork-laravel-v1', 'cowork-laravel-v2'] as $slug) {
            $this->assertSame('approved', (new LabTests)->findBySlug($slug)['status']);
        }
    }

    public function test_the_node_brief_names_every_check_and_never_uses_the_words(): void
    {
        $b = CoworkBriefs::find('cowork-node-v1');
        $words = strtolower($b['title'].' '.$b['brief'].' '.$b['structural']);
        $this->assertStringNotContainsString('impersonat', $words);
        $this->assertStringNotContainsString('chat', $words);
        foreach (['cowork.unconfigured.identity', 'doctor()', 'cowork.consent.pending', 'data-cowork-blocked', 'idlems', 'cowork.denied.control', 'cowork.denied.authorize',
            'cowork.denied.origin', 'cowork.denied.size', 'cowork.denied.rate', 'lab.host-refused', '@particle-academy/fancy-cowork', 'hmac-sha256', 'signpusherauth',
            'mutual follow on the same route', 'shared field, textarea and contenteditable', 'session-scope ranking', 'inline objects rebuilt every render',
            'an early-joined channel', 'late join seen without a reload', 'starter leaves, then the session expires'] as $named) {
            $this->assertStringContainsString($named, $words, "the structural words do not name {$named}");
        }
        // The same checks as the Laravel leg: every bullet of v2's approved mirrored words appears here.
        $laravel = CoworkBriefs::find('cowork-laravel-v2')['amendment']['structural'];
        foreach (['mutual follow on the same route:', 'late join seen without a reload:', 'masked fields:', 'ranked control (admin rank 10'] as $bullet) {
            $this->assertStringContainsString($bullet, $laravel);
            $this->assertStringContainsString($bullet, $b['structural']);
        }
    }

    // ---------------------------------------------------------- the candidate

    public function test_fancy_cowork_js_is_routed_packed_only_for_the_node_host(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-cowork', 'target' => 'fixture'], CoworkPackages::find('fancy-cowork-js'));
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-cowork', 'repo' => 'fancy-cowork-js'], (new CandidateInstaller)->resolve('fancy-cowork-js'));
        // The client still comes from the kit site project, and the PHP leg is unchanged.
        $this->assertNull(CoworkPackages::find('agent-integrations'));
        $this->assertSame('host', CoworkPackages::find('fancy-cowork-php')['target']);
    }

    public function test_the_node_host_refuses_without_the_candidate_and_keys_on_it(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.cowork.root' => $root]);
        $host = new CoworkNodeHost($root);
        $this->assertNull($host->candidate());
        try {
            $host->ensure();
            $this->fail('built without a candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-cowork-js', $e->getMessage());
        }

        $empty = $host->key();
        $record = ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-cowork', 'kind' => 'fixture-tarball', 'commit' => str_repeat('B', 40), 'tarball' => '/x/cw.tgz', 'integrity' => 'sha512-one', 'version' => '0.1.0', 'original' => ''];
        File::put($root.'/lab-candidates.json', json_encode(['fancy-cowork-js' => $record]));
        $this->assertSame(str_repeat('b', 40), $host->candidate()['commit']);
        $one = $host->key();
        File::put($root.'/lab-candidates.json', json_encode(['fancy-cowork-js' => ['integrity' => 'sha512-two'] + $record]));
        $this->assertNotSame($empty, $one);
        $this->assertNotSame($one, $host->key());
        $this->assertStringStartsWith(str_replace('\\', '/', $root).'/node-host/', str_replace('\\', '/', $host->dir()));

        // A tarball for another package name is not this candidate.
        File::put($root.'/lab-candidates.json', json_encode(['fancy-cowork-js' => ['name' => '@particle-academy/other'] + $record]));
        $this->assertNull($host->candidate());
    }

    public function test_the_node_host_is_credited_at_the_candidate_commit_from_what_it_ran(): void
    {
        $dir = $this->tempDir();
        $name = '@particle-academy/fancy-cowork';
        File::ensureDirectoryExists($dir.'/node_modules/'.$name);
        File::put($dir.'/node_modules/'.$name.'/package.json', json_encode(['name' => $name, 'version' => '0.1.0', 'repository' => ['type' => 'git', 'url' => 'git+https://github.com/Particle-Academy/fancy-cowork-js.git']]));
        File::put($dir.'/package-lock.json', json_encode(['packages' => ['node_modules/'.$name => ['version' => '0.1.0', 'resolved' => 'file:/x/cw.tgz', 'integrity' => 'sha512-good']]]));
        File::put($dir.'/lab-candidates.json', json_encode(['fancy-cowork-js' => ['name' => $name, 'commit' => str_repeat('b', 40), 'tarball' => '/x/cw.tgz', 'integrity' => 'sha512-good']]));

        $used = UsedPackages::projectUsage($dir, [$name])['used'];
        $this->assertSame([['fancy-cowork-js', str_repeat('b', 40)]], array_map(static fn (array $u): array => [$u['repo'], $u['reference']], $used));
        $this->assertSame(['fancy-cowork-js', 'agent-integrations', 'fancy-query'], CoworkRunner::MUST_LOAD['node']);
        $this->assertSame(['fancy-cowork-php', 'agent-integrations', 'fancy-query'], CoworkRunner::MUST_LOAD['laravel']);
    }

    // ---------------------------------------------------------------- the host

    public function test_the_node_host_imports_only_node_builtins_and_the_package_and_never_writes_the_secret(): void
    {
        $source = (string) file_get_contents(base_path('lanes/cowork/node-host.mjs'));
        preg_match_all('/^import .* from \'([^\']+)\';$/m', $source, $m);
        foreach ($m[1] as $module) {
            $this->assertTrue(str_starts_with($module, 'node:') || $module === '@particle-academy/fancy-cowork', "node-host.mjs imports {$module}: no third-party code");
        }
        $this->assertContains('@particle-academy/fancy-cowork', $m[1]);
        // The publisher is the lane's own: a signed POST to the HTTP events API.
        $this->assertStringContainsString("createHmac('sha256', socket.secret)", $source);
        $this->assertStringContainsString('/apps/${socket.appId}/events', $source);
        $this->assertStringContainsString('signPusherAuth(', $source);
        // The secret is read once and only ever used to sign.
        $this->assertSame(1, substr_count($source, 'REVERB_APP_SECRET'));
        $this->assertSame(2, substr_count($source, 'socket.secret'), 'the secret is used to sign events and channel auth, nothing else');
        // Measured on Genie's service: bursts are answered 429 (retried, in order), and a
        // UTF-8 body was read as Latin-1 (so the body is ASCII, as PHP's json_encode writes it).
        $this->assertStringContainsString('res.status === 429 && attempt < RETRIES', $source);
        $this->assertStringContainsString('queue = sent.catch', $source, 'one publish at a time, so a retry cannot reorder field writes');
        $this->assertStringContainsString('data: asciiJson(payload)', $source);
        $this->assertTrue(mb_check_encoding($source, 'ASCII'), 'node-host.mjs is ASCII only');
        $this->assertStringContainsString("process.stdin.on('end'", $source, 'closing stdin stops it, so its V8 coverage is written');
        $this->assertStringContainsString("'--doctor'", $source);
    }

    public function test_a_node_lane_runs_the_node_host_gracefully_with_coverage_and_the_package_doctor(): void
    {
        $runner = new CoworkRunner;
        $job = (new ReflectionMethod($runner, 'job'))->invoke($runner, '/run', '/fixture', '/node-host', ['CW_SCENARIO' => '/run/scenario.json'], 'server', 'node');
        $this->assertSame(['kind' => 'node', 'command' => [(string) config('lab.lanes.node'), '--use-system-ca', 'node-host.mjs', '--port', '{port}'], 'graceful' => true], $job['backend']);
        $this->assertSame('/node-host', $job['host_dir']);
        $this->assertSame('/run/node-coverage', $job['env']['NODE_V8_COVERAGE']);
        $this->assertSame(CoworkRunner::SOCKET_ENV, $job['pass_env']);

        $laravel = (new ReflectionMethod($runner, 'job'))->invoke($runner, '/run', '/fixture', '/host', ['CW_SCENARIO' => '/run/scenario.json']);
        $this->assertSame('laravel', $laravel['backend']['kind']);
        $this->assertFalse($laravel['backend']['graceful']);
        $this->assertStringEndsWith('laravel-router.php', end($laravel['backend']['command']));
        $this->assertArrayNotHasKey('NODE_V8_COVERAGE', $laravel['env']);

        $driver = (string) file_get_contents(base_path('lanes/cowork/driver.mjs'));
        $this->assertStringContainsString('job.backend.graceful', $driver);
        $this->assertStringContainsString('child.stdin.end()', $driver);
    }

    public function test_a_node_lane_without_the_fancy_cowork_js_candidate_is_refused_before_anything_builds(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json', 'lab.cowork.root' => $root]);
        [$laneId, $test] = $this->nodeLane();
        $report = $this->withSocketEnv(fn () => (new CoworkRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild(), null, new CoworkNodeHost($root)))->run($laneId, $test));

        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-cowork-js', $report->structural->reasoning);
        $this->assertSame('node', $report->stack['backend']);
    }

    // ---------------------------------------------------------------- helpers

    /** A lane on cowork-node-v1. Approved here, in this test's own database only: a run needs an approved test. */
    private function nodeLane(): array
    {
        Queue::fake();
        $tests = new LabTests;
        $id = (int) $tests->findBySlug('cowork-node-v1')['id'];
        $tests->approve($id);
        $row = $tests->findBySlug('cowork-node-v1');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => CoworkRunner::REFERENCE]], reviewPolicy: 'checks');

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function hostThatMustNotBuild(): SidecarHost
    {
        return new class extends SidecarHost
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The Laravel host must not be prepared for a Node lane.');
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

    private function withSocketEnv(callable $fn): mixed
    {
        $saved = [];
        foreach (CoworkRunner::SOCKET_ENV as $name) {
            $saved[$name] = getenv($name);
            putenv($name.'=placeholder');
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
        $dir = storage_path('framework/testing/cowork-node-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
