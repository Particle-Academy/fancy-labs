<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\Graph\GraphAdapterCandidate;
use App\Lab\Graph\GraphAdapterRuntime;
use App\Lab\Graph\GraphFixture;
use App\Lab\Graph\GraphRunner;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Phar;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class GraphAdapterRuntimeTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $source;

    private array $graph;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/graph-peer-'.bin2hex(random_bytes(6)));
        $this->source = $this->root.'/graph/fixture/baseline';
        File::ensureDirectoryExists($this->source.'/node_modules');
        config(['lab.graph.root' => $this->root.'/graph', 'lab.certify.candidates' => $this->root.'/state.json', 'lab.kit_site.root' => $this->root.'/kit']);
        Queue::fake();
        $graphCode = 'import {identity} from "@particle-academy/fancy-3d-three"; import {peer} from "retained-peer"; export const probe = () => identity+"|"+peer;';
        $this->graph = $this->pack('fancy-graph', 'a', $graphCode);
        $this->module('@particle-academy/fancy-graph', '0.4.0', $graphCode);
        $this->module(GraphAdapterCandidate::NAME, '0.3.0', 'export const identity = "release";');
        $this->module('retained-peer', '1.2.3', 'import {value} from "nested-peer"; export const peer = "locked:"+value;');
        $this->module('retained-peer/node_modules/nested-peer', '4.5.6', 'export const value = "nested";');
        $this->module(GraphAdapterCandidate::NAME.'/node_modules/retained-math', '2.3.4', 'export const value = "math";');
        File::ensureDirectoryExists($this->source.'/node_modules/retained-peer/.hidden');
        File::put($this->source.'/node_modules/retained-peer/.hidden/canary', "keep\x00\r\nbytes\n");
        $manifest = ['name' => 'test-graph-consumer', 'private' => true, 'type' => 'module',
            'dependencies' => ['@particle-academy/fancy-graph' => 'file:'.$this->graph['tarball'], GraphAdapterCandidate::NAME => '^0.3.0']];
        File::put($this->source.'/package.json', json_encode($manifest));
        $packages = ['' => ['name' => $manifest['name'], 'dependencies' => $manifest['dependencies']]];
        foreach (['@particle-academy/fancy-graph', GraphAdapterCandidate::NAME, 'retained-peer', 'retained-peer/node_modules/nested-peer',
            GraphAdapterCandidate::NAME.'/node_modules/retained-math'] as $name) {
            $p = json_decode(file_get_contents($this->source.'/node_modules/'.$name.'/package.json'), true);
            $packages['node_modules/'.$name] = ['version' => $p['version'], 'resolved' => 'https://example.invalid/'.$name,
                'integrity' => $name === '@particle-academy/fancy-graph' ? $this->graph['integrity'] : 'sha512-locked'];
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            File::put($this->source.'/'.$file, json_encode(['lockfileVersion' => 3, 'packages' => $packages]));
        }
        File::put($this->source.'/.last-used', '');
        File::put($this->source.'/.fixture.json', '{"key":"baseline","immutable":"keep"}');
        File::ensureDirectoryExists($this->source.'/dist');
        File::put($this->source.'/dist/index.html', 'original build');
        File::put($this->root.'/state.json', json_encode(['fancy-graph' => $this->graph, 'unrelated' => ['keep' => true]]));
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_selected_adapter_executes_and_records_its_commit_while_all_other_resolved_peers_survive(): void
    {
        $before = $this->snapshot();
        $state = file_get_contents($this->root.'/state.json');
        $peer = $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";');
        $this->assertSame('release|locked:nested', $this->probe($this->source)['value']);
        $fixture = (new GraphAdapterRuntime)->ensure($this->source, $this->root.'/graph/fixture/selected-b', $this->graph, $peer,
            fn (string $runtime): array => $this->build($runtime));
        $runtime = $fixture['dir'];
        $executed = $this->probe($runtime);
        $this->assertSame('selected-b|locked:nested', $executed['value']);
        $this->assertContains(GraphAdapterCandidate::NAME, $executed['loaded']);
        $used = UsedPackages::fromLabNpm($runtime, $executed['loaded'], ['fancy-graph' => $this->graph, 'fancy-3d-three' => $peer]);
        $this->assertSame(str_repeat('b', 40), array_column($used, 'reference', 'repo')['fancy-3d-three']);
        $this->assertSame(str_repeat('a', 40), array_column($used, 'reference', 'repo')['fancy-graph']);
        foreach (['retained-peer', 'retained-peer/node_modules/nested-peer', GraphAdapterCandidate::NAME.'/node_modules/retained-math'] as $name) {
            foreach (['package.json', 'index.js'] as $file) {
                $this->assertSame(hash_file('sha256', $this->source.'/node_modules/'.$name.'/'.$file), hash_file('sha256', $runtime.'/node_modules/'.$name.'/'.$file));
            }
        }
        $this->assertSame("keep\x00\r\nbytes\n", file_get_contents($runtime.'/node_modules/retained-peer/.hidden/canary'));
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $old = json_decode(file_get_contents($this->source.'/'.$file), true)['packages'];
            $new = json_decode(file_get_contents($runtime.'/'.$file), true)['packages'];
            unset($old[''], $new[''], $old['node_modules/'.GraphAdapterCandidate::NAME], $new['node_modules/'.GraphAdapterCandidate::NAME]);
            $this->assertSame($old, $new, 'Only the selected adapter resolution may change.');
        }
        GraphAdapterCandidate::verifyInstalled($runtime, $peer);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($state, file_get_contents($this->root.'/state.json'));
        $this->assertSame('selected-b|locked:nested', file_get_contents($runtime.'/dist/index.html'), 'A derived fixture must rebuild against the selected runtime.');
    }

    public function test_cached_runtime_is_reused_exactly_and_tampering_is_refused_without_rebuilding(): void
    {
        $peer = $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";');
        $dir = $this->root.'/graph/fixture/selected-b';
        $fixture = (new GraphAdapterRuntime)->ensure($this->source, $dir, $this->graph, $peer, fn (string $r): array => $this->build($r));
        $again = (new GraphAdapterRuntime)->ensure($this->source, $dir, $this->graph, $peer,
            function (): array {
                $this->fail('A complete immutable fixture was rebuilt.');
            });
        $this->assertSame($fixture['dir'], $again['dir']);
        File::put($again['dir'].'/node_modules/'.GraphAdapterCandidate::NAME.'/index.js', 'export const identity = "tampered";');
        $this->expectException(RuntimeException::class);
        (new GraphAdapterRuntime)->ensure($this->source, $dir, $this->graph, $peer,
            function (): array {
                $this->fail('A tampered fixture was silently rebuilt.');
            });
    }

    #[DataProvider('metadataChanges')]
    public function test_cached_metadata_cannot_change_the_executed_path_or_credited_identity(string $change): void
    {
        $peer = $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";');
        $dir = $this->root.'/graph/fixture/selected-b';
        (new GraphAdapterRuntime)->ensure($this->source, $dir, $this->graph, $peer, fn (string $r): array => $this->build($r));
        $marker = json_decode(file_get_contents($dir.'/.graph-adapter.json'), true);
        if ($change === 'commit') {
            $marker['info']['candidates']['fancy-3d-three']['commit'] = str_repeat('c', 40);
        } elseif ($change === 'version') {
            $marker['info']['adapter']['version'] = '99.0.0';
        } else {
            $marker['info']['dir'] = $this->source;
        }
        File::put($dir.'/.graph-adapter.json', json_encode($marker));
        $this->expectException(RuntimeException::class);
        (new GraphAdapterRuntime)->ensure($this->source, $dir, $this->graph, $peer,
            function (): array {
                $this->fail('A metadata alteration was silently rebuilt.');
            });
    }

    public static function metadataChanges(): array
    {
        return ['wrong credited commit' => ['commit'], 'wrong displayed version' => ['version'], 'injected runtime path' => ['path']];
    }

    #[DataProvider('malformedCacheFiles')]
    public function test_malformed_cache_json_is_a_contextual_refusal_without_warnings(string $file): void
    {
        $peer = $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";');
        $dir = $this->root.'/graph/fixture/selected-b';
        (new GraphAdapterRuntime)->ensure($this->source, $dir, $this->graph, $peer, fn (string $r): array => $this->build($r));
        File::put($dir.'/'.$file, '{broken JSON');
        $this->expectException(RuntimeException::class);
        (new GraphAdapterRuntime)->ensure($this->source, $dir, $this->graph, $peer,
            function (): array {
                $this->fail('An unreadable cache was silently rebuilt.');
            });
    }

    public static function malformedCacheFiles(): array
    {
        return ['cache record' => ['.graph-adapter.json'], 'root ledger' => ['runtime/package-lock.json'],
            'hidden ledger' => ['runtime/node_modules/.package-lock.json'], 'consumer manifest' => ['runtime/package.json']];
    }

    public function test_the_persisted_lane_credits_its_executed_snapshot_when_the_registry_changes_mid_run(): void
    {
        [$laneId] = $this->runLane(swapRegistry: true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $used = json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(str_repeat('b', 40), array_column($used, 'reference', 'repo')['fancy-3d-three'] ?? null);
        $this->assertSame(str_repeat('a', 40), array_column($used, 'reference', 'repo')['fancy-graph'] ?? null);
        $this->assertSame('clean', $lane->status);
    }

    public function test_a_selected_adapter_without_measured_coverage_cannot_pass_the_graph_lane(): void
    {
        [$laneId] = $this->runLane(omitAdapterCoverage: true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $this->assertSame('failed', $lane->status, 'A selected adapter that was not measured cannot be certified.');
        $this->assertStringContainsString('did not load fancy-3d-three', $lane->report);
    }

    #[DataProvider('coreSelections')]
    public function test_a_selected_core_executes_without_resolving_or_changing_other_peers(bool $withAdapter): void
    {
        $this->enableCoreProbe();
        $before = $this->snapshot();
        $state = file_get_contents($this->root.'/state.json');
        $core = $this->pack('fancy-3d', 'c', 'export const coreIdentity = () => "selected-core";');
        $peer = $withAdapter ? $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";') : null;
        $info = (new GraphAdapterRuntime)->ensure($this->source, $this->root.'/graph/fixture/core-c', $this->graph, $peer,
            fn (string $runtime): array => $this->build($runtime), $core);
        $measured = $this->probe($info['dir']);
        $this->assertSame('selected-core|'.($withAdapter ? 'selected-b' : 'release').'|locked:nested', $measured['value']);
        $this->assertContains('@particle-academy/fancy-3d', $measured['loaded']);
        $this->assertSame($core['commit'], $info['candidates']['fancy-3d']['commit']);
        $used = UsedPackages::fromLabNpm($info['dir'], $measured['loaded'], $info['candidates']);
        $this->assertSame($core['commit'], array_column($used, 'reference', 'repo')['fancy-3d']);
        if (! $withAdapter) {
            $this->assertSame(hash_file('sha256', $this->source.'/node_modules/'.GraphAdapterCandidate::NAME.'/index.js'),
                hash_file('sha256', $info['dir'].'/node_modules/'.GraphAdapterCandidate::NAME.'/index.js'));
            $this->assertArrayNotHasKey('fancy-3d-three', $info['candidates']);
        }
        foreach (['retained-peer', 'retained-peer/node_modules/nested-peer', GraphAdapterCandidate::NAME.'/node_modules/retained-math'] as $name) {
            foreach (['package.json', 'index.js'] as $file) {
                $this->assertSame(hash_file('sha256', $this->source.'/node_modules/'.$name.'/'.$file), hash_file('sha256', $info['dir'].'/node_modules/'.$name.'/'.$file));
            }
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $old = json_decode(file_get_contents($this->source.'/'.$file), true)['packages'];
            $new = json_decode(file_get_contents($info['dir'].'/'.$file), true)['packages'];
            foreach (['', 'node_modules/@particle-academy/fancy-3d', ...($withAdapter ? ['node_modules/'.GraphAdapterCandidate::NAME] : [])] as $key) {
                unset($old[$key], $new[$key]);
            }
            $this->assertSame($old, $new, 'Every unselected resolution must remain exact.');
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($state, file_get_contents($this->root.'/state.json'));
    }

    #[DataProvider('coreSelections')]
    public function test_core_selection_restore_returns_to_the_exact_retained_runtime(bool $withAdapter): void
    {
        $this->enableCoreProbe();
        $fixture = $this->retainedFixture();
        $baseline = $fixture->ensure()['dir'];
        $before = $this->snapshot();
        $original = file_get_contents($this->root.'/state.json');
        $state = ['fancy-graph' => $this->graph,
            'fancy-3d' => $this->pack('fancy-3d', 'c', 'export const coreIdentity = () => "selected-core";')];
        if ($withAdapter) {
            $state['fancy-3d-three'] = $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";');
        }
        File::put($this->root.'/state.json', json_encode($state));
        config(['lab.kit_site.npm' => $this->root.'/must-not-run-npm']);
        $selected = $fixture->ensure();
        $this->assertNotSame($baseline, $selected['dir']);
        $this->assertSame($fixture->dir(), $selected['dir']);
        $this->assertSame('selected-core|'.($withAdapter ? 'selected-b' : 'release').'|locked:nested', $this->probe($selected['dir'])['value']);
        $this->assertSame($selected['dir'], $fixture->ensure()['dir']);
        $this->assertCount(1, $fixture->builds);
        $firstState = file_get_contents($this->root.'/state.json');
        $state['fancy-3d'] = $this->pack('fancy-3d', 'd', 'export const coreIdentity = () => "next-core";');
        File::put($this->root.'/state.json', json_encode($state));
        $next = $fixture->ensure();
        $this->assertNotSame($selected['dir'], $next['dir']);
        $this->assertStringStartsWith('next-core|', $this->probe($next['dir'])['value']);
        $this->assertDirectoryExists($selected['dir']);
        File::put($this->root.'/state.json', $firstState);
        $this->assertSame($selected['dir'], $fixture->ensure()['dir']);
        $this->assertCount(2, $fixture->builds);
        File::put($this->root.'/state.json', $original);
        $this->assertSame($baseline, $fixture->ensure()['dir']);
        $this->assertSame('released-core|release|locked:nested', $this->probe($baseline)['value']);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($original, file_get_contents($this->root.'/state.json'));
    }

    #[DataProvider('coreSelections')]
    public function test_the_persisted_lane_credits_the_executed_core_when_registry_selection_changes(bool $withAdapter): void
    {
        [$laneId] = $this->runLane(swapRegistry: true, selectCore: true, selectAdapter: $withAdapter);
        $lane = DB::table('lab_lanes')->find($laneId);
        $this->assertSame('clean', $lane->status);
        $used = json_decode($lane->used, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(str_repeat('c', 40), array_column($used, 'reference', 'repo')['fancy-3d'] ?? null);
    }

    #[DataProvider('coreSelections')]
    public function test_a_selected_core_without_measured_coverage_cannot_pass(bool $withAdapter): void
    {
        [$laneId] = $this->runLane(selectCore: true, selectAdapter: $withAdapter, omitCoreCoverage: true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $this->assertSame('failed', $lane->status);
        $this->assertStringContainsString('did not load fancy-3d', $lane->report);
    }

    public function test_a_nested_released_core_cannot_be_credited_as_the_selected_core(): void
    {
        $this->enableCoreProbe(viaNestedCore: true);
        $core = $this->pack('fancy-3d', 'c', 'export const coreIdentity = () => "selected-core";');
        $before = $this->snapshot();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('multiple installed copies');
        try {
            (new GraphAdapterRuntime)->ensure($this->source, $this->root.'/graph/fixture/shadow-core', $this->graph, null,
                fn (string $runtime): array => $this->build($runtime), $core);
        } finally {
            $this->assertSame($before, $this->snapshot());
        }
    }

    #[DataProvider('coreCacheChanges')]
    public function test_cached_core_bytes_and_credited_identity_cannot_be_changed(string $change): void
    {
        $this->enableCoreProbe();
        $core = $this->pack('fancy-3d', 'c', 'export const coreIdentity = () => "selected-core";');
        $target = $this->root.'/graph/fixture/core-cache';
        $runtime = new GraphAdapterRuntime;
        $info = $runtime->ensure($this->source, $target, $this->graph, null, fn (string $r): array => $this->build($r), $core);
        if ($change === 'bytes') {
            File::append($info['dir'].'/node_modules/@particle-academy/fancy-3d/index.js', '\n// changed');
        } else {
            $marker = json_decode(file_get_contents($target.'/.graph-adapter.json'), true);
            if ($change === 'commit') {
                $marker['info']['candidates']['fancy-3d']['commit'] = str_repeat('d', 40);
            } else {
                unset($marker['info']['core']);
            }
            File::put($target.'/.graph-adapter.json', json_encode($marker));
        }
        $this->expectException(RuntimeException::class);
        $runtime->ensure($this->source, $target, $this->graph, null,
            function (): array {
                $this->fail('A tampered selected-core fixture was rebuilt.');
            }, $core);
    }

    public static function coreCacheChanges(): array
    {
        return ['installed bytes' => ['bytes'], 'credited commit' => ['commit'], 'omitted core identity' => ['identity']];
    }

    public static function coreSelections(): array
    {
        return ['core alone' => [false], 'core and adapter' => [true]];
    }

    public function test_an_unsafe_archive_cannot_overwrite_a_nonselected_package(): void
    {
        $peer = $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";', ['package/node_modules/retained-peer/index.js' => 'evil']);
        $before = $this->snapshot();
        try {
            (new GraphAdapterRuntime)->ensure($this->source, $this->root.'/graph/fixture/unsafe', $this->graph, $peer, fn (string $r): array => $this->build($r));
            $this->fail('Bundled unselected dependency was accepted.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('packed graph adapter entry', $error->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_graph_fixture_derives_from_its_retained_baseline_and_restore_selects_the_exact_prior_runtime(): void
    {
        $fixture = new class(fn (string $r): array => $this->build($r)) extends GraphFixture
        {
            public array $builds = [];

            public function __construct(private readonly \Closure $builder) {}

            protected function buildAssets(string $dir, callable $say): array
            {
                $this->builds[] = $dir;

                return ($this->builder)($dir);
            }
        };
        $baseline = $fixture->dir();
        File::copyDirectory($this->source, $baseline);
        $this->source = $baseline;
        File::put($baseline.'/.fixture.json', json_encode([
            'key' => $fixture->key(), 'candidate' => $this->graph,
            'adapter' => ['spec' => '^0.3.0', 'version' => '0.3.0'],
            'candidates' => ['fancy-graph' => $this->graph], 'three' => null,
            'built_at' => now()->toIso8601String(), 'timings_s' => [],
            'package_sha256' => hash_file('sha256', $baseline.'/package.json'),
            'lock_sha256' => hash_file('sha256', $baseline.'/package-lock.json'),
            'modules_sha256' => (new FixtureCandidateHistory($baseline))->snapshot([
                'ecosystem' => 'npm', 'kind' => 'isolated-npm', 'name' => $this->graph['name'],
                'commit' => $this->graph['commit'], 'path' => $baseline.'/node_modules',
            ])['sha256'],
        ]));
        $before = $this->snapshot();
        $state = file_get_contents($this->root.'/state.json');
        $peer = $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";');
        File::put($this->root.'/state.json', json_encode(['fancy-graph' => $this->graph, 'fancy-3d-three' => $peer]));
        // The selected fixture must derive from the already resolved parent;
        // an attempt to invoke npm is a regression, with no network fallback.
        config(['lab.kit_site.npm' => $this->root.'/must-not-run-npm']);
        $selected = $fixture->ensure();
        $this->assertSame($fixture->dir(), $selected['dir']);
        $this->assertNotSame($baseline, $selected['dir']);
        $this->assertSame('selected-b|locked:nested', $this->probe($selected['dir'])['value']);
        $this->assertSame($peer['commit'], $selected['candidates']['fancy-3d-three']['commit']);
        $again = $fixture->ensure();
        $this->assertSame($selected['dir'], $again['dir']);
        $this->assertCount(1, $fixture->builds, 'The selected immutable runtime must be built only once.');
        $next = $this->pack('fancy-3d-three', 'c', 'export const identity = "selected-c";');
        File::put($this->root.'/state.json', json_encode(['fancy-graph' => $this->graph, 'fancy-3d-three' => $next]));
        $this->assertSame('selected-c|locked:nested', $this->probe($fixture->ensure()['dir'])['value']);
        $this->assertDirectoryExists($selected['dir'], 'A replacement must retain the previous fixture.');
        File::put($this->root.'/state.json', json_encode(['fancy-graph' => $this->graph, 'fancy-3d-three' => $peer]));
        $this->assertSame($selected['dir'], $fixture->ensure()['dir']);
        $this->assertCount(2, $fixture->builds);
        File::put($this->root.'/state.json', $state);
        $this->assertSame($baseline, $fixture->ensure()['dir']);
        $this->assertSame('release|locked:nested', $this->probe($baseline)['value']);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($state, file_get_contents($this->root.'/state.json'));
    }

    public function test_baseline_installation_suppresses_real_candidate_lifecycle_scripts(): void
    {
        $canary = $this->root.'/lifecycle-ran';
        $script = 'require("node:fs").writeFileSync('.json_encode(str_replace('\\', '/', $canary)).', "ran");';
        $local = static fn (array $entry): string => 'file:'.str_replace('\\', '/', $entry['tarball']);
        $peer = $this->pack('fancy-3d-three', 'b', 'export const identity = "release";',
            ['package/canary.cjs' => $script], ['scripts' => ['install' => 'node canary.cjs']]);
        $react = $this->pack('react', 'e', 'export {};', [], ['name' => 'react', 'version' => '19.2.0']);
        $three = $this->pack('three', 'f', 'export {};', [], ['name' => 'three', 'version' => '0.187.0']);
        $retained = $this->pack('retained-peer', 'c', 'export const peer = "locked:nested";', [], ['name' => 'retained-peer', 'version' => '1.2.3']);
        $graph = $this->pack('fancy-graph', 'd',
            'import {identity} from "@particle-academy/fancy-3d-three"; import {peer} from "retained-peer"; export const probe=()=>identity+"|"+peer;',
            ['package/canary.cjs' => $script], ['scripts' => ['install' => 'node canary.cjs'],
                'devDependencies' => [GraphAdapterCandidate::NAME => $local($peer)],
                'dependencies' => ['react' => $local($react), 'three' => $local($three), 'retained-peer' => $local($retained)]]);
        $dependencies = ['@particle-academy/fancy-graph' => $local($graph), GraphAdapterCandidate::NAME => $local($peer)];
        $control = $this->root.'/lifecycle-control';
        File::ensureDirectoryExists($control);
        File::put($control.'/package.json', json_encode(['private' => true, 'dependencies' => $dependencies]));
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts=false', '--offline', '--no-audit', '--no-fund'],
            $control, KitProcessEnv::make($this->root.'/unused.sqlite'), null, 60);
        $process->mustRun();
        $this->assertFileExists($canary, 'The real npm control must demonstrate a live lifecycle canary.');
        File::delete($canary);
        File::put($this->root.'/state.json', json_encode(['fancy-graph' => $graph]));
        $fixture = new class(fn (string $r): array => $this->build($r)) extends GraphFixture
        {
            public function __construct(private readonly \Closure $builder) {}

            protected function buildAssets(string $dir, callable $say): array
            {
                return ($this->builder)($dir);
            }
        };
        $info = $fixture->ensure();
        $this->assertSame('release|locked:nested', $this->probe($info['dir'])['value']);
        $this->assertFileDoesNotExist($canary, 'The real fixture install must not run packed candidate lifecycle scripts.');
    }

    private function build(string $runtime): array
    {
        File::ensureDirectoryExists($runtime.'/dist');
        File::put($runtime.'/dist/index.html', $this->probe($runtime)['value']);

        return ['build_s' => 0];
    }

    /** Real executed synthetic modules/V8 provenance; browser observations reuse the captured 0.4 control. */
    private function runLane(bool $swapRegistry = false, bool $omitAdapterCoverage = false, bool $selectCore = false, bool $selectAdapter = true, bool $omitCoreCoverage = false): array
    {
        if ($selectCore) {
            $this->enableCoreProbe();
        }
        $peer = $selectAdapter ? $this->pack('fancy-3d-three', 'b', 'export const identity = "selected-b";') : null;
        $core = $selectCore ? $this->pack('fancy-3d', 'c', 'export const coreIdentity = () => "selected-core";') : null;
        $state = ['fancy-graph' => $this->graph] + ($peer === null ? [] : ['fancy-3d-three' => $peer]) + ($core === null ? [] : ['fancy-3d' => $core]);
        File::put($this->root.'/state.json', json_encode($state));
        $info = (new GraphAdapterRuntime)->ensure($this->source, $this->root.'/graph/fixture/lane-b', $this->graph, $peer, fn (string $r): array => $this->build($r), $core);
        $change = function () use ($swapRegistry, $selectCore, $selectAdapter): void {
            if ($swapRegistry) {
                $state = ['fancy-graph' => $this->graph];
                if ($selectAdapter) {
                    $state['fancy-3d-three'] = $this->pack('fancy-3d-three', 'c', 'export const identity = "selected-c";');
                }
                if ($selectCore) {
                    $state['fancy-3d'] = $this->pack('fancy-3d', 'd', 'export const coreIdentity = () => "next-core";');
                }
                File::put($this->root.'/state.json', json_encode($state));
            }
        };
        $fixture = new class($info, $change) extends GraphFixture
        {
            public function __construct(private readonly array $info, private readonly \Closure $change) {}

            public function ensure(?callable $say = null): array
            {
                ($this->change)();

                return $this->info;
            }
        };
        $drive = function (string $runtime) use ($omitAdapterCoverage, $omitCoreCoverage): array {
            $measured = $this->probe($runtime);
            $capture = json_decode(file_get_contents(base_path('tests/Fixtures/graph/run-cosmos-050.json')), true);
            $driver = $capture['driver'];
            $driver['coverage'] = ['packages' => array_values(array_filter($measured['loaded'],
                static fn (string $name): bool => (! $omitAdapterCoverage || $name !== GraphAdapterCandidate::NAME)
                    && (! $omitCoreCoverage || $name !== '@particle-academy/fancy-3d')))];

            return ['driver' => $driver, 'timing' => ['browser_s' => 0]];
        };
        $runner = new class($fixture, $drive) extends GraphRunner
        {
            public function __construct(GraphFixture $fixture, private readonly \Closure $drive)
            {
                parent::__construct($fixture);
            }

            public function execute(string $fixtureDir, string $runDir): array
            {
                return ($this->drive)($fixtureDir);
            }
        };
        $this->app->instance(GraphRunner::class, $runner);
        $tests = new LabTests;
        $test = $tests->findBySlug('graph-views-v1');
        if ($test['status'] !== 'approved') {
            $test = $tests->approveAsAgent($test['id'], 'test', 'isolated graph adapter provenance test');
        }
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => GraphRunner::REFERENCE]], reviewPolicy: 'checks');
        $laneId = $run['lanes'][0]['id'];
        (new RunLaneJob($laneId))->handle();

        return [$laneId, LabTest::fromRow($test)];
    }

    private function snapshot(): array
    {
        return (new FixtureCandidateHistory($this->root.'/graph/fixture'))->snapshot([
            'ecosystem' => 'npm', 'kind' => 'isolated-npm', 'name' => '@particle-academy/fancy-graph',
            'commit' => $this->graph['commit'], 'path' => $this->source,
        ]);
    }

    private function enableCoreProbe(bool $viaNestedCore = false): void
    {
        $name = '@particle-academy/fancy-3d';
        $this->module($name, '0.7.0', 'export const coreIdentity = () => "released-core";');
        if ($viaNestedCore) {
            $this->module(GraphAdapterCandidate::NAME.'/node_modules/'.$name, '0.7.0', 'export const coreIdentity = () => "nested-released-core";');
            $this->module(GraphAdapterCandidate::NAME, '0.3.0', 'import {coreIdentity} from "@particle-academy/fancy-3d"; export const identity = coreIdentity();');
        }
        $code = $viaNestedCore
            ? 'import {identity} from "@particle-academy/fancy-3d-three"; import {peer} from "retained-peer"; export const probe = () => identity+"|"+peer;'
            : 'import {coreIdentity} from "@particle-academy/fancy-3d"; import {identity} from "@particle-academy/fancy-3d-three"; import {peer} from "retained-peer"; export const probe = () => coreIdentity()+"|"+identity+"|"+peer;';
        $this->graph = $this->pack('fancy-graph', 'e', $code);
        $this->module('@particle-academy/fancy-graph', '0.4.0', $code);
        $package = json_decode(file_get_contents($this->source.'/package.json'), true);
        $package['dependencies']['@particle-academy/fancy-graph'] = 'file:'.$this->graph['tarball'];
        File::put($this->source.'/package.json', json_encode($package));
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode(file_get_contents($this->source.'/'.$file), true);
            $lock['packages']['']['dependencies'] = $package['dependencies'];
            $lock['packages']['node_modules/@particle-academy/fancy-graph']['integrity'] = $this->graph['integrity'];
            $lock['packages']['node_modules/'.$name] = ['version' => '0.7.0', 'resolved' => 'https://example.invalid/core-0.7.0', 'integrity' => 'sha512-locked-core'];
            if ($viaNestedCore) {
                $lock['packages']['node_modules/'.GraphAdapterCandidate::NAME.'/node_modules/'.$name] = $lock['packages']['node_modules/'.$name];
            }
            File::put($this->source.'/'.$file, json_encode($lock));
        }
        File::put($this->root.'/state.json', json_encode(['fancy-graph' => $this->graph, 'unrelated' => ['keep' => true]]));
    }

    private function retainedFixture(): GraphFixture
    {
        $fixture = new class(fn (string $r): array => $this->build($r)) extends GraphFixture
        {
            public array $builds = [];

            public function __construct(private readonly \Closure $builder) {}

            protected function buildAssets(string $dir, callable $say): array
            {
                $this->builds[] = $dir;

                return ($this->builder)($dir);
            }
        };
        $baseline = $fixture->dir();
        File::copyDirectory($this->source, $baseline);
        $this->source = $baseline;
        File::put($baseline.'/.fixture.json', json_encode([
            'key' => $fixture->key(), 'candidate' => $this->graph,
            'adapter' => ['spec' => '^0.3.0', 'version' => '0.3.0'],
            'candidates' => ['fancy-graph' => $this->graph], 'three' => null,
            'built_at' => now()->toIso8601String(), 'timings_s' => [],
            'package_sha256' => hash_file('sha256', $baseline.'/package.json'),
            'lock_sha256' => hash_file('sha256', $baseline.'/package-lock.json'),
            'modules_sha256' => (new FixtureCandidateHistory($baseline))->snapshot([
                'ecosystem' => 'npm', 'kind' => 'isolated-npm', 'name' => $this->graph['name'],
                'commit' => $this->graph['commit'], 'path' => $baseline.'/node_modules',
            ])['sha256'],
        ]));

        return $fixture;
    }

    /** Execute the synthetic consumer, and derive loaded packages from actual V8 function coverage. */
    private function probe(string $runtime): array
    {
        $coverage = $this->root.'/coverage-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($coverage);
        $process = new Process([(string) config('lab.lanes.node'), '--input-type=module', '--eval',
            'import {probe} from "@particle-academy/fancy-graph"; process.stdout.write(probe());'],
            $runtime, KitProcessEnv::make($this->root.'/unused.sqlite', ['NODE_V8_COVERAGE' => $coverage]), null, 30);
        $process->mustRun();
        $loaded = [];
        foreach (glob($coverage.'/*.json') ?: [] as $file) {
            foreach (json_decode(file_get_contents($file), true)['result'] as $script) {
                if (preg_match('~/node_modules/(@particle-academy/[^/]+)/~', str_replace('\\', '/', $script['url']), $match)
                    && array_filter($script['functions'], static fn (array $function): bool => array_sum(array_column($function['ranges'], 'count')) > 0)) {
                    $loaded[] = $match[1];
                }
            }
        }

        return ['value' => $process->getOutput(), 'loaded' => array_values(array_unique($loaded))];
    }

    private function module(string $path, string $version, string $code): void
    {
        $name = str_contains($path, '/node_modules/') ? substr($path, strrpos($path, '/node_modules/') + 14) : $path;
        File::ensureDirectoryExists($this->source.'/node_modules/'.$path);
        File::put($this->source.'/node_modules/'.$path.'/package.json', json_encode(['name' => $name, 'version' => $version, 'type' => 'module', 'exports' => './index.js']));
        File::put($this->source.'/node_modules/'.$path.'/index.js', $code);
    }

    private function pack(string $repo, string $letter, string $code, array $extra = [], array $manifestExtra = []): array
    {
        $dir = $this->root.'/graph/candidates/'.$repo.'-'.$letter;
        File::ensureDirectoryExists($dir);
        $tar = new PharData($dir.'/packed.tar');
        $manifest = array_replace(['name' => '@particle-academy/'.$repo, 'version' => '0.4.0', 'type' => 'module', 'exports' => './index.js'], $manifestExtra);
        $tar->addFromString('package/package.json', json_encode($manifest));
        $tar->addFromString('package/index.js', $code);
        foreach ($extra as $name => $bytes) {
            $tar->addFromString($name, $bytes);
        }
        $tar->compress(Phar::GZ, '.tgz');
        unset($tar);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $manifest['name'], 'version' => $manifest['version'],
            'commit' => str_repeat($letter, 40), 'tarball' => $dir.'/packed.tgz', 'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $dir.'/packed.tgz', true))];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/graph/candidates'))->snapshot($entry);

        return $entry;
    }
}
