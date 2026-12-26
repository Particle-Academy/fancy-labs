<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\Lanes\ProcessDocRuntime;
use App\Lab\Lanes\ProcessFlowRuntime;
use App\Lab\NpmPackOutput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process as NativeProcess;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

/** Real offline npm build, pack, installation and Node imports; only remote git is substituted. */
final class LaneNpmCandidateTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private string $root;

    private string $originalBase;

    private array $heads = [];

    private array $commands = [];

    private string $name;

    private bool $failBuild = false;

    private ?string $npmVersion = null;

    private array $sourceManifests = [];

    private ?string $packedIntegrity = null;

    private string $missingPeer = '';

    private string|false $originalCanary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalCanary = getenv('LAB305_CANARY');
        putenv('LAB305_CANARY=must-not-reach-candidate-code');
        $this->originalBase = base_path();
        $this->root = storage_path('framework/testing/lane-npm-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/lab/lanes');
        File::copyDirectory($this->originalBase.'/lanes/node', $this->root.'/lab/lanes/node');
        File::ensureDirectoryExists($this->root.'/lab/node_modules/shared-baseline');
        File::put($this->root.'/lab/node_modules/shared-baseline/index.js', 'shared bytes');
        File::put($this->root.'/lab/package.json', '{"private":true,"dependencies":{"@particle-academy/holy-sheet":"^2.0.0","@particle-academy/dark-slide":"^0.1.0","@particle-academy/last-word":"^0.1.0"}}');
        File::put($this->root.'/lab/package-lock.json', '{"packages":{}}');
        File::put($this->root.'/state.json', '{}');
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.lanes.npm_candidates' => $this->root.'/candidates', 'lab.kit_site.npm' => 'npm']);
        $this->app->setBasePath($this->root.'/lab');
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        putenv($this->originalCanary === false ? 'LAB305_CANARY' : 'LAB305_CANARY='.$this->originalCanary);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function writers(): array
    {
        return [
            'holy-sheet' => ['holy-sheet-js', '@particle-academy/holy-sheet', 'workbook'],
            'dark-slide' => ['dark-slide-js', '@particle-academy/dark-slide', 'deck'],
            'last-word' => ['last-word-js', '@particle-academy/last-word', 'document'],
        ];
    }

    #[DataProvider('writers')]
    public function test_packing_never_runs_hooks_and_retains_npm_original_archive(string $repo, string $name, string $kind): void
    {
        $installer = $this->installer($name);
        $installer->install($repo, self::A);
        $entry = $installer->state()[$repo];
        $archive = new \PharData($entry['tarball']);
        $this->assertSame($this->sourceManifests[self::A], $archive['package/package.json']->getContent(), 'Packing must preserve the original candidate manifest, including its hooks.');
        $this->assertSame('sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true)), $entry['integrity']);
        $this->assertSame($this->packedIntegrity, $entry['integrity'], 'The lab must retain npm\'s original tarball, never rewrite it.');
        $this->assertSame(self::A, ProcessDocRuntime::node()->package($kind)['reference']);
    }

    public static function unsupportedNpm(): array
    {
        return [['10.9.9'], ['11.19.0'], ['11.19.1-beta.1'], ['unknown']];
    }

    #[DataProvider('unsupportedNpm')]
    public function test_old_npm_is_refused_before_any_pack_and_candidate_selection_is_preserved(string $version): void
    {
        $this->npmVersion = $version;
        $installer = $this->installer('@particle-academy/holy-sheet');
        $before = File::get($this->root.'/state.json');
        try {
            $installer->install('holy-sheet-js', self::A);
            $this->fail('Unsupported npm must not pack a candidate.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('11.19.1', $error->getMessage());
            $this->assertStringContainsString($version, $error->getMessage());
        }
        $this->assertSame($before, File::get($this->root.'/state.json'));
        $this->assertSame([], array_values(array_filter($this->commands, static fn (array $command): bool => array_intersect(['init', 'remote', 'fetch', 'checkout', 'ci', 'install', 'build', 'pack'], $command) !== [])));
    }

    #[DataProvider('writers')]
    public function test_built_candidates_restore_exactly_while_probe_only_lanes_earn_no_root_credit(string $repo, string $name, string $kind): void
    {
        $installer = $this->installer($name);
        $shared = $this->files($this->root.'/lab');
        $installer->install($repo, self::A);
        $a = $installer->state()[$repo];
        $this->assertSame('isolated-npm', $a['kind'] ?? null, 'Git install under ignore-scripts leaves the writer without its built dist entry.');
        $this->assertFileExists($a['path'].'/runtime/node_modules/'.$name.'/dist/index.js');
        $stateA = File::get($this->root.'/state.json');
        $bytesA = $this->files($a['path']);
        $this->assertSame(['name' => $name, 'version' => '1.0.0', 'reference' => self::A], array_intersect_key(ProcessDocRuntime::node()->package($kind), array_flip(['name', 'version', 'reference'])));
        $this->assertSame(['candidate' => self::A], ProcessDocRuntime::node()->schema($kind));
        $probe = ProcessDocRuntime::node()->package($kind);
        $installer->install($repo, self::B);
        $b = $installer->state()[$repo];
        $this->assertSame(['candidate' => self::B], ProcessDocRuntime::node()->schema($kind));
        $used = UsedPackages::forLane('documents', 'node', 'reference', 'checks', ['writer' => $probe], $this->root.'/lab');
        $this->assertSame([], $used, 'No native write completed in this lane, including before candidate selection changed.');
        $this->assertProbeOnlySettlement($probe, $repo, $kind);
        $commands = $this->commands;
        $bytesB = $this->files($b['path']);
        $installer->restore($repo);
        $this->assertSame($a, $installer->state()[$repo]);
        $this->assertSame($stateA, File::get($this->root.'/state.json'));
        $this->assertSame($bytesA, $this->files($a['path']));
        $this->assertSame($bytesB, $this->files($b['path']));
        $this->assertSame($commands, $this->commands, 'Restore must not run npm or git.');
        $installer->restore($repo);
        $this->assertSame([], $installer->state());
        $this->assertSame($shared, $this->files($this->root.'/lab'));
    }

    public function test_real_unbuilt_git_package_cannot_be_imported_even_when_the_commit_is_recorded(): void
    {
        $this->name = '@particle-academy/holy-sheet';
        $this->source($this->root.'/unbuilt', self::A);
        $p = new NativeProcess(['node', '--input-type=module', '-e', 'import("./dist/index.js")'], $this->root.'/unbuilt');
        $p->run();
        $this->assertNotSame(0, $p->getExitCode());
        $this->assertStringContainsString('ERR_MODULE_NOT_FOUND', $p->getErrorOutput());
    }

    public function test_changed_retained_writer_refuses_without_shared_fallback(): void
    {
        $installer = $this->installer('@particle-academy/holy-sheet');
        $installer->install('holy-sheet-js', self::A);
        $a = $installer->state()['holy-sheet-js'];
        $this->assertSame('isolated-npm', $a['kind'] ?? null);
        File::put($a['path'].'/runtime/node_modules/@particle-academy/holy-sheet/dist/index.js', 'tampered');
        $state = File::get($this->root.'/state.json');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no longer matches');
        try {
            ProcessDocRuntime::node()->package('workbook');
        } finally {
            $this->assertSame($state, File::get($this->root.'/state.json'));
        }
    }

    public function test_a_built_retained_flow_probe_without_a_run_earns_no_root_credit(): void
    {
        $installer = $this->installer('@particle-academy/fancy-flow');
        $shared = $this->files($this->root.'/lab');
        $installer->install('fancy-flow', self::A);
        $package = ProcessFlowRuntime::node()->package();
        $this->assertSame(self::A, $package['reference']);
        $this->assertSame('@particle-academy/fancy-flow', $package['name']);
        $used = UsedPackages::forLane('flow', 'node', 'reference', 'checks', ['engine' => $package], $this->root.'/lab');
        $this->assertSame([], $used, 'No native graph run completed in this lane.');
        $installer->restore('fancy-flow');
        $this->assertSame($shared, $this->files($this->root.'/lab'));
    }

    public function test_a_failed_build_preserves_the_prior_candidate_and_shared_bytes(): void
    {
        $installer = $this->installer('@particle-academy/holy-sheet');
        $installer->install('holy-sheet-js', self::A);
        $state = File::get($this->root.'/state.json');
        $a = $installer->state()['holy-sheet-js'];
        $bytes = $this->files($a['path']);
        $shared = $this->files($this->root.'/lab');
        $this->failBuild = true;
        try {
            $installer->install('holy-sheet-js', self::B);
            $this->fail('A failed build cannot become a candidate.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('deliberate build failure', $e->getMessage());
        }
        $this->assertSame($state, File::get($this->root.'/state.json'));
        $this->assertSame($bytes, $this->files($a['path']));
        $this->assertSame($shared, $this->files($this->root.'/lab'));
    }

    public function test_an_unverifiable_legacy_candidate_is_never_used_from_shared_modules(): void
    {
        File::put($this->root.'/state.json', json_encode(['holy-sheet-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/holy-sheet', 'commit' => self::A, 'original' => '^1.0.0']]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('shared fallback refused');
        ProcessDocRuntime::node()->package('workbook');
    }

    public static function moduleImports(): array
    {
        return ['ESM import' => ['esm'], 'CommonJS require' => ['commonjs'], 'createRequire' => ['createRequire']];
    }

    #[DataProvider('moduleImports')]
    public function test_a_missing_private_dependency_cannot_load_from_an_ancestor_shared_tree(string $mode): void
    {
        $this->missingPeer = $mode;
        File::ensureDirectoryExists($this->root.'/node_modules/lab305-shared-only');
        File::put($this->root.'/node_modules/lab305-shared-only/package.json', '{"name":"lab305-shared-only","type":"module","exports":"./index.js"}');
        File::put($this->root.'/node_modules/lab305-shared-only/index.js', 'export const shared=true;');
        $installer = $this->installer('@particle-academy/holy-sheet');
        $installer->install('holy-sheet-js', self::A);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the retained npm environment');
        ProcessDocRuntime::node()->package('workbook');
    }

    public function test_incomplete_measured_provenance_refuses_instead_of_using_shared_locks(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('incomplete measured package provenance');
        UsedPackages::forLane('documents', 'node', 'reference', 'checks', ['writer' => ['name' => '@particle-academy/holy-sheet', 'version' => '1.0.0', 'reference' => self::A, 'used_packages' => []]], $this->root.'/lab');
    }

    private function files(string $root): array
    {
        $files = [];
        foreach (File::allFiles($root, true) as $file) {
            $files[str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    private function assertProbeOnlySettlement(array $probe, string $repo, string $kind): void
    {
        $test = DB::table('lab_tests')->where('lab', 'documents')->where('kind', $kind)->first();
        $this->assertNotNull($test);
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test->id, 'lab' => 'documents', 'digest' => $test->digest, 'lane_order' => '[]', 'state' => 'running', 'review_policy' => 'model', 'mode' => 'lane', 'created_at' => now(), 'updated_at' => now()]);
        $lane = DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'position' => 1, 'runtime' => 'node', 'builder' => 'reference', 'reference' => 'fixture', 'status' => 'running', 'created_at' => now(), 'updated_at' => now()]);
        // Exercise the production settlement path, with no model/reviewer call.
        (new \ReflectionMethod(RunLaneJob::class, 'markFinished'))->invoke(new RunLaneJob($lane), true,
            ['structural' => ['outcome' => 'pass'], 'semantic' => ['outcome' => 'pass']], ['writer' => $probe]);
        $record = DB::table('lab_lanes')->find($lane);
        $used = json_decode($record->used, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('clean', $record->status);
        $this->assertSame([], $used, 'A clean verdict without a completed native operation must not turn a probe into root credit.');
    }

    private function source(string $dir, string $commit): void
    {
        File::ensureDirectoryExists($dir);
        File::put($dir.'/.npmrc', "ignore-scripts=true\noffline=true\n");
        $exports = $this->name === '@particle-academy/fancy-flow' ? ['./engine' => './dist/index.js', './registry' => './dist/index.js', './schema' => './dist/index.js'] : './dist/index.js';
        $manifest = json_encode(['name' => $this->name, 'version' => '1.0.0', 'type' => 'module', 'exports' => $exports, 'files' => ['dist'], 'scripts' => ['build' => 'node build.mjs', 'prepack' => 'node -e "process.exit(91)"', 'prepare' => 'node -e "process.exit(91)"', 'postpack' => 'node -e "process.exit(91)"']]);
        $this->sourceManifests[$commit] = $manifest;
        File::put($dir.'/package.json', $manifest);
        $module = 'export const Agent={version:()=>"1.0.0",toolDefinition:()=>({candidate:"'.$commit.'"}),jsonSchema:()=>({candidate:"'.$commit.'"}),validate:()=>[]};';
        if ($this->missingPeer !== '') {
            $module = match ($this->missingPeer) {
                'esm' => 'import "lab305-shared-only";',
                'commonjs' => 'import "./peer.cjs";',
                'createRequire' => 'import {createRequire} from "node:module";createRequire(import.meta.url)("lab305-shared-only");',
            }.$module;
        }
        if ($this->name === '@particle-academy/fancy-flow') {
            $module = 'export const PAUSE_PREFIX="paused:";export const '.implode(',', array_map(static fn ($name) => $name.'=()=>null', ['getNodeKind', 'kindIds', 'listNodeKinds', 'pauseForHuman', 'registerNodeKind', 'runFlow', 'text', 'truthy', 'tryResolvePath', 'registerLlmClient', 'registerWorkflowResolver', 'importWorkflow'])).';';
        }
        File::put($dir.'/build.mjs', 'import fs from "node:fs";if(process.env.LAB305_CANARY)throw Error("ambient environment leaked");fs.mkdirSync("dist",{recursive:true});fs.writeFileSync("dist/index.js",'.json_encode($module).');fs.writeFileSync("dist/peer.cjs",\'require("lab305-shared-only");\');');
    }

    private function installer(string $name): CandidateInstaller
    {
        $this->name = $name;
        Process::fake(function (PendingProcess $process) {
            $cmd = array_values((array) $process->command);
            $this->commands[] = $cmd;
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            $cwd = (string) $process->path;
            if (in_array('--version', $cmd, true) && $this->npmVersion !== null) {
                return Process::result($this->npmVersion."\n");
            }
            if (in_array('fetch', $cmd, true)) {
                File::ensureDirectoryExists((string) $process->path);

                return Process::result('');
            }
            if (in_array('checkout', $cmd, true)) {
                $this->heads[$cwd] = (string) end($cmd);
                $this->source($cwd, (string) end($cmd));

                return Process::result('');
            }
            if (in_array('rev-parse', $cmd, true)) {
                return Process::result($this->heads[$cwd]);
            }
            if (str_contains(implode(' ', $cmd), '@github:')) {
                // The existing git path: success and a correct commit, but no dist.
                File::put($cwd.'/package-lock.json', json_encode(['packages' => ['node_modules/'.$this->name => ['version' => '1.0.0', 'resolved' => 'git+https://github.com/Particle-Academy/holy-sheet-js#'.self::A]]]));

                return Process::result('');
            }
            if ($this->failBuild && in_array('build', $cmd, true)) {
                return Process::result('', 'deliberate build failure', 1);
            }
            if (strtolower(pathinfo((string) $cmd[0], PATHINFO_FILENAME)) === 'git') {
                throw new RuntimeException('Unexpected fixture Git command; never fall through to a real transport.');
            }
            $p = new NativeProcess($cmd, $cwd, ['LAB305_CANARY' => 'must-not-reach-candidate-code', ...$process->environment, 'NPM_CONFIG_OFFLINE' => 'true']);
            $p->setTimeout(90);
            $p->run();
            if ($p->isSuccessful() && in_array('pack', $cmd, true)) {
                $entry = NpmPackOutput::entries($p->getOutput())[0];
                $destination = $cmd[array_search('--pack-destination', $cmd, true) + 1];
                $this->packedIntegrity = 'sha512-'.base64_encode(hash_file('sha512', $destination.'/'.$entry['filename'], true));
            }

            return Process::result($p->getOutput(), $p->getErrorOutput(), $p->getExitCode());
        });

        return new CandidateInstaller($this->root.'/lab');
    }
}
