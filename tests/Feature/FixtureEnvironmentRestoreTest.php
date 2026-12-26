<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\ProcessDocRuntime;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as ChildProcess;
use Tests\Support\NpmPackFixture;
use Tests\Support\PythonSourceFixture;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

final class FixtureEnvironmentRestoreTest extends TestCase
{
    private const OLD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const NEXT = 'cccccccccccccccccccccccccccccccccccccccc';

    private string $root;

    private string $packedIntegrity;

    private array $previous;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/fixture-environment-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root.'/sidecar/candidates');
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.sidecar.root' => $this->root.'/sidecar',
            'lab.lanes.python_venv' => $this->root.'/shared-venv']);
        $this->previous = ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-service-token', 'commit' => self::OLD,
            'original' => '', 'kind' => 'tarball', 'tarball' => $this->root.'/sidecar/candidates/old.tgz',
            'version' => '0.1.0', 'integrity' => 'sha512-old', 'metadata' => ['keep' => 1.0]];
        File::put($this->previous['tarball'], 'previous tarball bytes');
        $this->npmFiles($this->root, 'old', 'sha512-old');
        $this->writeState(['fancy-service-token-js' => $this->previous]);
        $this->app->instance(CandidateInstaller::class, new CandidateInstaller($this->root));
        $this->fakeInstall();
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_npm_replacement_is_isolated_and_restores_the_exact_legacy_entry_and_bytes(): void
    {
        $installer = app(CandidateInstaller::class);
        $before = file_get_contents($this->root.'/node_modules/@particle-academy/fancy-service-token/index.js');
        $installer->install('fancy-service-token-js', self::NEXT);
        $entry = $installer->state()['fancy-service-token-js'];
        $this->assertSame('isolated-npm', $entry['kind']);
        $this->assertNotSame($this->root, (new FixtureRuntime($this->root))->npmBase('fancy-service-token-js'));
        $this->assertSame($before, file_get_contents($this->root.'/node_modules/@particle-academy/fancy-service-token/index.js'));
        $installer->restore('fancy-service-token-js');
        $this->assertSame($this->previous, $installer->state()['fancy-service-token-js']);
        $this->assertSame($this->root, (new FixtureRuntime($this->root))->npmBase('fancy-service-token-js'));
        $this->assertSame($before, file_get_contents($this->root.'/node_modules/@particle-academy/fancy-service-token/index.js'));
        $this->assertDirectoryExists($entry['path']);
    }

    public function test_repeated_npm_swaps_restore_the_exact_intermediate_environment(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-service-token-js', self::NEXT);
        $first = $installer->state()['fancy-service-token-js'];
        $installer->install('fancy-service-token-js', self::NEXT);
        $second = $installer->state()['fancy-service-token-js'];
        $this->assertNotSame($first['path'], $second['path']);
        $installer->restore('fancy-service-token-js');
        $this->assertSame($first, $installer->state()['fancy-service-token-js']);
        $installer->restore('fancy-service-token-js');
        $this->assertSame($this->previous, $installer->state()['fancy-service-token-js']);
    }

    public function test_a_failed_isolated_install_leaves_the_shared_environment_and_state_untouched(): void
    {
        $state = file_get_contents($this->root.'/state.json');
        $this->fakeInstall(true);
        try {
            app(CandidateInstaller::class)->install('fancy-service-token-js', self::NEXT);
            $this->fail('A failed environment install must refuse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('isolated npm install', $e->getMessage());
        }
        $this->assertSame($state, file_get_contents($this->root.'/state.json'));
        $this->assertSame('old', file_get_contents($this->root.'/node_modules/@particle-academy/fancy-service-token/index.js'));
    }

    public function test_changed_legacy_environment_refuses_restore_without_changing_state(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-service-token-js', self::NEXT);
        $before = file_get_contents($this->root.'/state.json');
        File::put($this->root.'/node_modules/@particle-academy/fancy-service-token/index.js', 'changed by someone else');
        $this->artisan('lab:install-candidate', ['package' => 'fancy-service-token-js', '--restore' => true])->assertFailed();
        $this->assertSame($before, file_get_contents($this->root.'/state.json'));
    }

    public function test_python_installs_use_fresh_venvs_and_restore_untouched_legacy_bytes(): void
    {
        $previous = ['ecosystem' => 'pypi', 'name' => 'fancy-service-token', 'commit' => self::OLD, 'kind' => 'git', 'original' => '', 'version' => '0.1.0'];
        File::ensureDirectoryExists($this->root.'/shared-venv/Lib/site-packages/fancy_service_token-0.1.0.dist-info');
        File::put($this->root.'/shared-venv/Lib/site-packages/fancy_service_token-0.1.0.dist-info/direct_url.json', json_encode(['vcs_info' => ['commit_id' => self::OLD]]));
        File::put($this->root.'/shared-venv/Lib/site-packages/fancy_service_token-0.1.0.dist-info/METADATA', "Name: fancy-service-token\nVersion: 0.1.0\n");
        File::put($this->root.'/shared-venv/source.py', "old python bytes\0");
        File::put($this->root.'/shared-venv/Lib/site-packages/framework_dependency.py', 'approved existing framework');
        $this->writeState(['fancy-service-token-py' => $previous]);
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-service-token-py', self::NEXT);
        $entry = $installer->state()['fancy-service-token-py'];
        $this->assertSame('isolated-python', $entry['kind']);
        $this->assertSame('approved existing framework', file_get_contents($entry['path'].'/venv/Lib/site-packages/framework_dependency.py'));
        $this->assertStringStartsWith($entry['path'], (new FixtureRuntime($this->root))->python('fancy-service-token-py'));
        $installer->restore('fancy-service-token-py');
        $this->assertSame($previous, $installer->state()['fancy-service-token-py']);
        $this->assertSame("old python bytes\0", file_get_contents($this->root.'/shared-venv/source.py'));
    }

    public function test_real_node_execution_uses_the_isolated_import_export_and_original_arguments(): void
    {
        $root = $this->root.'/sidecar/candidates/runtime-proof';
        $this->npmFiles($root.'/runtime', '', 'sha512-proof');
        $package = $root.'/runtime/node_modules/@particle-academy/fancy-service-token';
        File::put($package.'/package.json', '{"name":"@particle-academy/fancy-service-token","type":"module","exports":{"import":"./import.mjs","require":"./require.cjs"}}');
        File::put($package.'/import.mjs', 'export const value = "isolated import";');
        File::put($package.'/require.cjs', 'exports.value = "WRONG require condition";');
        File::put($this->root.'/consumer.mjs', 'import {value} from "@particle-academy/fancy-service-token"; console.log(JSON.stringify([value,process.argv.slice(2)]));');
        $entry = ['kind' => 'isolated-npm', 'ecosystem' => 'npm', 'name' => $this->previous['name'], 'commit' => self::NEXT, 'path' => $root];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/sidecar/candidates', $this->root))->snapshot($entry);
        $this->writeState(['fancy-service-token-js' => $entry]);
        $command = (new FixtureRuntime($this->root))->node('fancy-service-token-js', $this->root.'/consumer.mjs', ['one', 'two words']);
        $child = new ChildProcess($command, $this->root);
        $child->run();
        $this->assertSame(0, $child->getExitCode(), $child->getErrorOutput());
        $this->assertSame(['isolated import', ['one', 'two words']], json_decode(trim($child->getOutput()), true));
    }

    public function test_changed_isolated_runtime_refuses_before_execution(): void
    {
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-service-token-js', self::NEXT);
        $entry = $installer->state()['fancy-service-token-js'];
        File::put($entry['path'].'/runtime/node_modules/@particle-academy/fancy-service-token/index.js', 'tampered');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('recorded bytes');
        (new FixtureRuntime($this->root))->node('fancy-service-token-js', $this->root.'/consumer.mjs');
    }

    public function test_real_python_execution_uses_the_selected_venv_and_does_not_modify_its_bytes(): void
    {
        $root = $this->root.'/sidecar/candidates/python-proof';
        File::ensureDirectoryExists($root);
        $create = new ChildProcess([(string) config('lab.lanes.python'), '-m', 'venv', '--without-pip', $root.'/venv'], base_path());
        $create->run();
        $this->assertSame(0, $create->getExitCode(), $create->getErrorOutput());
        $python = ProcessDocRuntime::venvPython($root.'/venv');
        $probe = new ChildProcess([$python, '-I', '-B', '-c', 'import sysconfig;print(sysconfig.get_path("purelib"))']);
        $probe->run();
        $this->assertSame(0, $probe->getExitCode(), $probe->getErrorOutput());
        File::put(trim($probe->getOutput()).'/candidate_proof.py', 'VALUE = "isolated Python"');
        $entry = ['kind' => 'isolated-python', 'ecosystem' => 'pypi', 'name' => 'fancy-service-token', 'commit' => self::NEXT, 'path' => $root];
        $history = new FixtureCandidateHistory($this->root.'/sidecar/candidates', $this->root);
        $entry['artifact'] = $history->snapshot($entry);
        $this->writeState(['fancy-service-token-py' => $entry]);
        $child = new ChildProcess([(new FixtureRuntime($this->root))->python('fancy-service-token-py'), '-I', '-B', '-c', 'import candidate_proof;print(candidate_proof.VALUE)']);
        $child->run();
        $this->assertSame(0, $child->getExitCode(), $child->getErrorOutput());
        $this->assertSame('isolated Python', trim($child->getOutput()));
        $this->assertSame($entry['artifact'], $history->snapshot($entry), 'Runtime caches must not invalidate immutable candidate bytes.');
    }

    private function writeState(array $state): void
    {
        File::put($this->root.'/state.json', json_encode($state, JSON_PRESERVE_ZERO_FRACTION));
    }

    private function npmFiles(string $base, string $code, string $integrity): void
    {
        File::ensureDirectoryExists($base.'/node_modules/@particle-academy/fancy-service-token');
        File::put($base.'/node_modules/@particle-academy/fancy-service-token/index.js', $code);
        File::put($base.'/node_modules/@particle-academy/fancy-service-token/package.json', '{"name":"@particle-academy/fancy-service-token","version":"0.1.0"}');
        File::put($base.'/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/@particle-academy/fancy-service-token' => ['version' => '0.1.0', 'integrity' => $integrity]]]));
    }

    public function test_failed_python_replacement_keeps_the_legacy_entry_and_source_bytes(): void
    {
        File::ensureDirectoryExists($this->root.'/shared-venv/Lib/site-packages/');
        File::put($this->root.'/shared-venv/Lib/site-packages/approved.py', 'prior dependency');
        $this->writeState([]);
        $before = file_get_contents($this->root.'/state.json');
        $this->fakeInstall(true);
        try {
            app(CandidateInstaller::class)->install('fancy-service-token-py', self::NEXT);
            $this->fail('A pip failure must not publish a candidate.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('pip install', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents($this->root.'/state.json'));
        $this->assertSame('prior dependency', file_get_contents($this->root.'/shared-venv/Lib/site-packages/approved.py'));
    }

    public function test_new_python_candidates_restore_to_no_candidate_without_deleting_environments(): void
    {
        File::ensureDirectoryExists($this->root.'/shared-venv/Lib/site-packages');
        File::put($this->root.'/shared-venv/Lib/site-packages/approved.py', 'prior dependency');
        config(['lab.fun_lab.root' => $this->root.'/fun-lab', 'lab.http_guard.root' => $this->root.'/http-guard']);
        $this->writeState([]);
        $installer = app(CandidateInstaller::class);
        foreach (['fancy-fun-lab-py', 'fancy-http-guard-py'] as $repo) {
            $installer->install($repo, self::NEXT);
            $entry = $installer->state()[$repo];
            $this->assertSame('isolated-python', $entry['kind']);
            $installer->restore($repo);
            $this->assertArrayNotHasKey($repo, $installer->state());
            $this->assertDirectoryExists($entry['path']);
        }
    }

    public function test_npm_coverage_refuses_a_first_party_module_from_the_wrong_environment(): void
    {
        $dir = $this->root.'/coverage';
        File::ensureDirectoryExists($dir);
        $url = 'file:///'.str_replace('\\', '/', ltrim($this->root, '/')).'/node_modules/@particle-academy/fancy-service-token/index.js';
        File::put($dir.'/coverage.json', json_encode(['result' => [['url' => $url, 'functions' => [['functionName' => 'verify', 'ranges' => [['startOffset' => 10, 'endOffset' => 20, 'count' => 1]]]]]]]));
        $child = new ChildProcess([(string) config('lab.lanes.node'), base_path('lanes/sidecar/node/coverage.mjs'), $dir, $dir.'/out.json', $this->root.'/selected-environment']);
        $child->run();
        $this->assertNotSame(0, $child->getExitCode());
        $this->assertStringContainsString('outside the selected fixture environment', $child->getErrorOutput());
        $this->assertFileDoesNotExist($dir.'/out.json');
    }

    public function test_python_credit_refuses_code_loaded_outside_the_selected_environment(): void
    {
        File::ensureDirectoryExists($this->root.'/shared-venv/Lib/site-packages');
        $this->writeState([]);
        $installer = app(CandidateInstaller::class);
        $installer->install('fancy-service-token-py', self::NEXT);
        $entry = $installer->state()['fancy-service-token-py'];
        $report = ['distributions' => [['name' => 'fancy-service-token', 'version' => '0.1.0', 'commit' => self::NEXT,
            'files' => [$entry['path'].'/venv/pyvenv.cfg']]]];
        (new FixtureRuntime($this->root))->verifyPythonReport('fancy-service-token-py', $report);
        $report['distributions'][0]['files'] = [$this->root.'/shared-venv/outside.py'];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('outside the selected fixture environment');
        (new FixtureRuntime($this->root))->verifyPythonReport('fancy-service-token-py', $report);
    }

    private function fakeInstall(bool $fail = false): void
    {
        Process::fake(function (PendingProcess $process) use ($fail) {
            $command = (array) $process->command;
            if (($proof = PythonSourceFixture::response($process)) !== null) {
                return $proof;
            }
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            if (in_array('--version', $command, true)) {
                return Process::result("11.19.1\n");
            }
            if (in_array('fetch', $command, true)) {
                File::ensureDirectoryExists($process->path.'/.git');
                // fancy-service-token-js commits its lockfile, so it is built with `npm ci`.
                File::put($process->path.'/package-lock.json', '{"lockfileVersion":3}');
            }
            if (in_array('pack', $command, true)) {
                $destination = $command[array_search('--pack-destination', $command, true) + 1];
                $pack = NpmPackFixture::make($destination.'/candidate.tgz', '@particle-academy/fancy-service-token', '0.1.0', ['index.js' => 'new']);
                $this->packedIntegrity = $pack['integrity'];

                return Process::result(json_encode([$pack]));
            }
            if (in_array('install', $command, true) && ! in_array('pip', $command, true)) {
                $this->assertNotSame($this->root, $process->path, 'Never install into the shared lab.');
                if ($fail) {
                    return Process::result('', 'deliberate failure', 1);
                }
                $this->npmFiles($process->path, 'new', $this->packedIntegrity);
            }
            if (in_array('venv', $command, true)) {
                File::ensureDirectoryExists(end($command).'/Lib/site-packages');
                File::put(end($command).'/pyvenv.cfg', 'isolated');
            }
            if (in_array('pip', $command, true)) {
                $this->assertStringNotContainsString('shared-venv', $command[0]);
                if ($fail) {
                    return Process::result('', 'deliberate pip failure', 1);
                }
            }
            if (($command[0] ?? '') !== 'git' && in_array('-c', $command, true)) {
                return Process::result(json_encode(['commit' => self::NEXT, 'version' => '0.1.0']));
            }

            return Process::result(in_array('rev-parse', $command, true) ? self::NEXT : '');
        });
    }
}
