<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Cowork\CoworkFixture;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\Cowork\SocketServer;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The cowork lane's socket server choice (App\Lab\Cowork\SocketServer):
 * fancy-sockets from a pinned git commit, or Genie's service by explicit choice.
 */
class CoworkSocketServerTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = 'f7b1dc18d6ef230cc961b1b17f739dc24ede7acf';

    public function test_the_default_is_pinned_fancy_sockets_with_direct_presence(): void
    {
        $sockets = SocketServer::fromConfig();
        $this->assertSame(SocketServer::FANCY_SOCKETS, $sockets->mode());
        $this->assertTrue($sockets->isOwn());
        $this->assertSame('direct', $sockets->presenceRouting());
        $this->assertStringEndsWith('/'.self::SHA, str_replace('\\', '/', $sockets->dir()));
    }

    public function test_a_missing_server_config_keeps_the_same_fancy_sockets_default(): void
    {
        config(['lab.cowork.sockets' => array_diff_key(config('lab.cowork.sockets'), ['server' => true])]);
        $this->assertSame(SocketServer::FANCY_SOCKETS, SocketServer::fromConfig()->mode());
    }

    public function test_the_explicit_genie_environment_override_keeps_server_routing(): void
    {
        $repository = Env::getRepository();
        $previous = $repository->get('FLABS_COWORK_SOCKETS');
        $repository->set('FLABS_COWORK_SOCKETS', 'genie');
        try {
            $settings = require config_path('lab.php');
            config(['lab.cowork.sockets' => $settings['cowork']['sockets']]);
        } finally {
            $previous === null ? $repository->clear('FLABS_COWORK_SOCKETS') : $repository->set('FLABS_COWORK_SOCKETS', $previous);
        }
        $sockets = SocketServer::fromConfig();
        $this->assertSame(SocketServer::GENIE, $sockets->mode());
        $this->assertFalse($sockets->isOwn());
        $this->assertSame('server', $sockets->presenceRouting());
    }

    public function test_fancy_sockets_whispers_presence_directly(): void
    {
        $sockets = new SocketServer(SocketServer::FANCY_SOCKETS, self::SHA, sys_get_temp_dir());
        $this->assertTrue($sockets->isOwn());
        $this->assertSame('direct', $sockets->presenceRouting());
        $this->assertStringEndsWith('/'.self::SHA, str_replace('\\', '/', $sockets->dir()));
    }

    public function test_an_unknown_server_or_a_short_commit_is_refused(): void
    {
        foreach ([['sockudo', self::SHA], [SocketServer::FANCY_SOCKETS, 'f7b1dc1'], [SocketServer::FANCY_SOCKETS, 'main']] as [$mode, $commit]) {
            try {
                new SocketServer($mode, $commit, sys_get_temp_dir());
                $this->fail("{$mode} at {$commit} was accepted");
            } catch (RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_a_misconfigured_lane_is_refused_before_anything_builds(): void
    {
        config(['lab.cowork.sockets.server' => SocketServer::FANCY_SOCKETS, 'lab.cowork.sockets.commit' => 'main']);
        [$laneId, $test] = $this->lane();
        $report = (new CoworkRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('40-character', $report->structural->reasoning);
    }

    public function test_on_fancy_sockets_a_lane_needs_no_genie_connection_and_builds_the_server_first(): void
    {
        $saved = [];
        foreach (CoworkRunner::SOCKET_ENV as $name) {
            $saved[$name] = getenv($name);
            putenv($name);
        }
        try {
            $sockets = new class(SocketServer::FANCY_SOCKETS, self::SHA, sys_get_temp_dir()) extends SocketServer
            {
                public function ensure(?callable $say = null): string
                {
                    throw new RuntimeException('fancy-sockets was asked to build');
                }
            };
            [$laneId, $test] = $this->lane();
            $report = (new CoworkRunner($this->hostThatMustNotBuild(), $this->fixtureThatMustNotBuild(), $sockets))->run($laneId, $test);
            $this->assertSame('unknown', $report->structural->outcome->value);
            $this->assertStringContainsString('fancy-sockets was asked to build', $report->structural->reasoning);
            $this->assertStringNotContainsString('Genie WebSockets', $report->structural->reasoning);
            $this->assertSame(SocketServer::FANCY_SOCKETS, $report->stack['sockets'] ?? null);
        } finally {
            foreach ($saved as $name => $value) {
                $value === false ? putenv($name) : putenv($name.'='.$value);
            }
        }
    }

    public function test_the_runner_never_writes_the_socket_connection_into_the_job(): void
    {
        // The connection travels as process env (drive's third argument) and
        // the job carries names only; `$env` is what the job file serialises.
        $source = (string) file_get_contents(base_path('app/Lab/Cowork/CoworkRunner.php'));
        $this->assertStringContainsString('$this->drive($runDir, $this->job($runDir, $fixtureDir, $hostDir, $env, $sockets->presenceRouting(), $brief[\'backend\'], $interpreter), $socketEnv)', $source);
        $this->assertStringNotContainsString('$env += $socketEnv', $source);
        $this->assertStringNotContainsString('$env = $env + $socketEnv', $source);
        $this->assertStringNotContainsString('array_merge($env, $socketEnv)', $source);

        // The server reads its app from a file that is deleted once it has read it, never argv.
        $server = (string) file_get_contents(base_path('app/Lab/Cowork/SocketServer.php'));
        $this->assertStringContainsString("'--config', \$config", $server);
        $this->assertStringContainsString('File::delete($config)', $server);
        $this->assertStringNotContainsString("'--app'", $server);
    }

    public function test_the_framing_package_is_credited_at_the_commit_its_candidate_was_built_from(): void
    {
        $ws = '452be55a12884fe8a031e698335fd5ae70975afe';
        [$sockets, $dir] = $this->builtTree($ws, 'sha512-candidate');

        $used = $sockets->dependencies();

        $this->assertCount(1, $used);
        $this->assertSame('fancy-ws', $used[0]['repo']);
        $this->assertSame('@particle-academy/fancy-ws', $used[0]['name']);
        $this->assertSame('npm', $used[0]['ecosystem']);
        $this->assertSame('0.2.0', $used[0]['version']);
        $this->assertSame($ws, $used[0]['reference']);
        File::deleteDirectory(dirname($dir));
    }

    public function test_a_candidate_whose_tarball_is_not_the_locked_one_fails_closed(): void
    {
        [$sockets, $dir] = $this->builtTree('452be55a12884fe8a031e698335fd5ae70975afe', 'sha512-something-else');

        try {
            $sockets->dependencies();
            $this->fail('a candidate whose integrity is not the locked one was credited');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('integrity', $e->getMessage());
        } finally {
            File::deleteDirectory(dirname($dir));
        }
    }

    public function test_the_build_runs_the_candidate_bridge_before_npm_ci(): void
    {
        $source = (string) file_get_contents(base_path('app/Lab/Cowork/SocketServer.php'));
        $bridge = strpos($source, "'run', '--if-present', 'candidates'");
        $ci = strpos($source, "'ci', '--no-audit', '--no-fund'");
        $this->assertIsInt($bridge, 'the build never runs the repo\'s `candidates` script');
        $this->assertIsInt($ci);
        $this->assertLessThan($ci, $bridge, 'the candidate tarball must exist before npm ci reads the lockfile');
    }

    /**
     * A fancy-sockets build tree that IS a clean checkout of its commit (the
     * directory is named after it, as SocketServer lays them out), with the
     * fancy-ws candidate built and installed.
     *
     * @return array{0:SocketServer, 1:string}
     */
    private function builtTree(string $wsCommit, string $builtIntegrity): array
    {
        $root = sys_get_temp_dir().'/flabs-sockets-'.bin2hex(random_bytes(4));
        $work = $root.'/work';
        File::ensureDirectoryExists($work);
        $json = static fn (array $v): string => (string) json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        File::put($work.'/package.json', $json(['name' => '@particle-academy/fancy-sockets', 'version' => '0.1.0', 'dependencies' => ['@particle-academy/fancy-ws' => '>=0.2.0 <2.0']]));
        File::put($work.'/package-lock.json', $json(['lockfileVersion' => 3, 'packages' => [
            '' => ['name' => '@particle-academy/fancy-sockets'],
            'node_modules/@particle-academy/fancy-ws' => ['version' => '0.2.0', 'resolved' => 'file:.fancy-ws-candidate/fancy-ws.tgz', 'integrity' => 'sha512-candidate'],
        ]]));
        File::put($work.'/fancy-ws-candidate.json', $json(['package' => '@particle-academy/fancy-ws', 'version' => '0.2.0', 'commit' => $wsCommit]));
        foreach ([['init', '--quiet'], ['add', '.'], ['-c', 'user.name=lab', '-c', 'user.email=lab@example.com', 'commit', '--quiet', '-m', 'tree']] as $args) {
            (new Process(['git', ...$args], $work))->mustRun();
        }
        $sha = trim((new Process(['git', 'rev-parse', 'HEAD'], $work))->mustRun()->getOutput());
        $dir = $root.'/'.$sha;
        File::moveDirectory($work, $dir);
        File::ensureDirectoryExists($dir.'/.fancy-ws-candidate');
        File::put($dir.'/.fancy-ws-candidate/built.json', $json(['commit' => $wsCommit, 'version' => '0.2.0', 'integrity' => $builtIntegrity]));
        File::ensureDirectoryExists($dir.'/node_modules/@particle-academy/fancy-ws');
        File::put($dir.'/node_modules/@particle-academy/fancy-ws/package.json', $json(['name' => '@particle-academy/fancy-ws', 'version' => '0.2.0', 'repository' => ['type' => 'git', 'url' => 'git+https://github.com/Particle-Academy/fancy-ws.git']]));

        return [new SocketServer(SocketServer::FANCY_SOCKETS, $sha, $root), $dir];
    }

    /** @return array{0:int, 1:LabTest} */
    private function lane(): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('cowork-laravel-v2');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => CoworkRunner::REFERENCE]], reviewPolicy: 'checks');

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

    private function fixtureThatMustNotBuild(): CoworkFixture
    {
        return new class extends CoworkFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be built for a refused lane.');
            }
        };
    }
}
