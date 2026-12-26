<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use App\Lab\Graph\GraphFixture;
use App\Lab\Graph\GraphPackages;
use App\Lab\Graph\GraphRunner;
use App\Lab\Records\CliSurfaces;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Phar;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

final class GraphAdapterCandidateTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/graph-adapter-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/graph/candidates');
        config(['lab.graph.root' => $this->root.'/graph', 'lab.certify.candidates' => $this->root.'/candidates.json']);
        $this->state([]);
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_the_installer_recognises_the_adapter_as_a_retained_graph_fixture_candidate(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => GraphFixture::THREE_ADAPTER, 'repo' => 'fancy-3d-three'],
            (new CandidateInstaller($this->root))->resolve('fancy-3d-three'));
        $this->assertSame('fixture', GraphPackages::find('fancy-3d-three')['target']);
    }

    public function test_the_core_is_a_retained_graph_fixture_candidate(): void
    {
        $this->assertNotNull(GraphPackages::find('fancy-3d'));
        $this->assertSame('fixture', GraphPackages::find('fancy-3d')['target']);
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-3d', 'repo' => 'fancy-3d'],
            (new CandidateInstaller($this->root))->resolve('fancy-3d'));
    }

    #[DataProvider('coreSelections')]
    public function test_preflight_requires_a_selected_core_alone_or_with_an_adapter(bool $withAdapter): void
    {
        $state = ['fancy-graph' => $this->pack('fancy-graph', str_repeat('a', 40)),
            'fancy-3d' => $this->pack('fancy-3d', str_repeat('c', 40))];
        if ($withAdapter) {
            $state['fancy-3d-three'] = $this->pack('fancy-3d-three', str_repeat('b', 40));
        }
        $this->state($state);
        $assessment = (new BenchmarkCandidates)->assess(['id' => 999, 'lab' => 'sites', 'kind' => 'graph', 'slug' => 'graph-views-v1'], []);
        $this->assertTrue($assessment['determined']);
        $this->assertSame($withAdapter ? ['fancy-3d', 'fancy-3d-three', 'fancy-graph'] : ['fancy-3d', 'fancy-graph'],
            array_column($assessment['required'], 'repo'));
        $this->assertSame([], $assessment['missing']);
    }

    #[DataProvider('coreSelections')]
    public function test_the_fixture_key_tracks_the_selected_core_and_its_provenance(bool $withAdapter): void
    {
        $state = ['fancy-graph' => $this->pack('fancy-graph', str_repeat('a', 40))];
        if ($withAdapter) {
            $state['fancy-3d-three'] = $this->pack('fancy-3d-three', str_repeat('b', 40));
        }
        $this->state($state);
        $fixture = new GraphFixture;
        $withoutCore = $fixture->key();
        $state['fancy-3d'] = $this->pack('fancy-3d', str_repeat('c', 40));
        $this->state($state);
        $first = $fixture->key();
        $this->assertNotSame($withoutCore, $first, 'A selected core must not reuse a released-core fixture.');
        $state['fancy-3d']['commit'] = str_repeat('d', 40);
        $this->state($state);
        $this->assertNotSame($first, $fixture->key(), 'Byte-identical commits still have distinct provenance.');
        unset($state['fancy-3d']);
        $this->state($state);
        $this->assertSame($withoutCore, $fixture->key(), 'Removing a selection must recover the exact prior fixture key.');
    }

    public function test_a_corrupt_selected_core_is_refused_instead_of_using_the_published_core(): void
    {
        $core = $this->pack('fancy-3d', str_repeat('c', 40));
        $this->state(['fancy-graph' => $this->pack('fancy-graph', str_repeat('a', 40)), 'fancy-3d' => $core]);
        File::append($core['tarball'], 'changed bytes');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('selected graph core');
        (new GraphFixture)->key();
    }

    public function test_the_selected_core_is_mandatory_coverage_without_changing_the_unselected_fallback(): void
    {
        $this->assertSame(['fancy-graph'], GraphRunner::mustLoad(false));
        $this->assertSame(['fancy-graph', 'fancy-3d'], GraphRunner::mustLoad(false, true));
        $this->assertSame(['fancy-graph', 'fancy-3d-three', 'fancy-3d'], GraphRunner::mustLoad(true, true));
        $this->assertEqualsCanonicalizing(GraphRunner::mustLoad(true, true), BenchmarkCandidates::declared('graph'));
    }

    public static function coreSelections(): array
    {
        return ['core alone' => [false], 'core and adapter' => [true]];
    }

    public function test_preflight_requires_only_the_graph_until_an_adapter_is_selected_and_refuses_a_bad_selection(): void
    {
        $graph = $this->pack('fancy-graph', str_repeat('a', 40));
        $this->state(['fancy-graph' => $graph]);
        $test = ['id' => 999, 'lab' => 'sites', 'kind' => 'graph', 'slug' => 'graph-views-v1'];
        $assessment = (new BenchmarkCandidates)->assess($test, []);
        $this->assertTrue($assessment['determined']);
        $this->assertSame(['fancy-graph'], array_column($assessment['required'], 'repo'));
        $this->assertSame([], $assessment['missing']);

        $adapter = $this->pack('fancy-3d-three', str_repeat('b', 40));
        $this->state(['fancy-graph' => $graph, 'fancy-3d-three' => $adapter]);
        $assessment = (new BenchmarkCandidates)->assess($test, []);
        $this->assertTrue($assessment['determined']);
        $this->assertSame(['fancy-3d-three', 'fancy-graph'], array_column($assessment['required'], 'repo'));
        $this->assertSame([], $assessment['missing']);

        $adapter['integrity'] = 'sha512-not-the-selected-bytes';
        $this->state(['fancy-graph' => $graph, 'fancy-3d-three' => $adapter]);
        $assessment = (new BenchmarkCandidates)->assess($test, []);
        $this->assertFalse($assessment['determined']);
        $this->assertStringContainsString('selected graph adapter', $assessment['problem']);
    }

    public function test_the_declared_must_load_domain_includes_the_selected_adapter_without_changing_the_fallback(): void
    {
        $this->assertSame(['fancy-graph'], GraphRunner::mustLoad(false));
        $this->assertSame(['fancy-graph', 'fancy-3d-three'], GraphRunner::mustLoad(true));
        $this->assertEqualsCanonicalizing(GraphRunner::mustLoad(true, true), BenchmarkCandidates::declared('graph'));
    }

    public function test_the_fixture_key_includes_the_selected_adapter_commit_and_integrity(): void
    {
        $graph = $this->pack('fancy-graph', str_repeat('a', 40), ['devDependencies' => [GraphFixture::THREE_ADAPTER => '^0.3.0']]);
        $this->state(['fancy-graph' => $graph]);
        $fixture = new GraphFixture;
        $baseline = $fixture->key();
        $adapter = $this->pack('fancy-3d-three', str_repeat('b', 40));
        $this->state(['fancy-graph' => $graph, 'fancy-3d-three' => $adapter]);
        $selected = $fixture->key();
        $this->assertNotSame($baseline, $selected, 'A selected adapter cannot reuse the published-adapter fixture.');
        $adapter['commit'] = str_repeat('c', 40);
        $this->state(['fancy-graph' => $graph, 'fancy-3d-three' => $adapter]);
        $this->assertNotSame($selected, $fixture->key(), 'Even byte-identical commits have distinct provenance.');
    }

    public function test_a_selected_adapter_tarball_replaces_only_the_graph_tested_adapter_spec(): void
    {
        $graph = $this->pack('fancy-graph', str_repeat('a', 40), ['devDependencies' => [GraphFixture::THREE_ADAPTER => '^0.3.0']]);
        $adapter = $this->pack('fancy-3d-three', str_repeat('b', 40));
        $this->state(['fancy-graph' => $graph, 'fancy-3d-three' => $adapter]);
        $this->assertSame('file:'.str_replace('\\', '/', $adapter['tarball']), (new GraphFixture)->adapterSpec($graph));
    }

    public function test_a_corrupt_selected_adapter_is_refused_instead_of_using_the_published_adapter(): void
    {
        $graph = $this->pack('fancy-graph', str_repeat('a', 40), ['devDependencies' => [GraphFixture::THREE_ADAPTER => '^0.3.0']]);
        $adapter = $this->pack('fancy-3d-three', str_repeat('b', 40));
        $this->state(['fancy-graph' => $graph, 'fancy-3d-three' => $adapter]);
        File::append($adapter['tarball'], 'changed bytes');
        $this->expectException(RuntimeException::class);
        (new GraphFixture)->adapterSpec($graph);
    }

    public function test_without_an_adapter_selection_the_published_fallback_keeps_the_graph_tested_range(): void
    {
        $graph = $this->pack('fancy-graph', str_repeat('a', 40), ['devDependencies' => [GraphFixture::THREE_ADAPTER => '^0.3.0'],
            'peerDependencies' => [GraphFixture::THREE_ADAPTER => '>=0.3.0 <2.0']]);
        $this->state(['fancy-graph' => $graph]);
        $this->assertSame('^0.3.0', (new GraphFixture)->adapterSpec($graph));
    }

    public function test_the_adapter_cache_record_is_explicitly_classified_as_internal_metadata(): void
    {
        $this->assertArrayHasKey('.graph-adapter.json', CliSurfaces::NOT_ARTIFACTS);
        $this->assertStringContainsString('internal', CliSurfaces::NOT_ARTIFACTS['.graph-adapter.json']);
    }

    #[DataProvider('selectedPackages')]
    public function test_selected_installs_use_script_free_packing_and_restore_the_exact_prior_entry_and_tarball(string $repo): void
    {
        putenv('LAB328_CANARY=must-not-reach-candidate-build');
        $this->beforeApplicationDestroyed(static fn (): bool => putenv('LAB328_CANARY'));
        $previous = $this->pack($repo, str_repeat('b', 40));
        $previous['owner_metadata'] = ['weight' => 1.0, 'keep' => true];
        $next = $this->pack($repo, str_repeat('c', 40));
        $original = [$repo => $previous, 'unrelated' => ['keep' => true]];
        $this->state($original);
        $beforeState = file_get_contents($this->root.'/candidates.json');
        $beforeBytes = file_get_contents($previous['tarball']);
        File::ensureDirectoryExists($this->root.'/node_modules');
        File::put($this->root.'/node_modules/shared-canary', "unchanged\x00");
        $commands = [];
        $buildEnvironments = [];
        Process::fake(function (PendingProcess $process) use ($next, &$commands, &$buildEnvironments) {
            $command = (array) $process->command;
            $commands[] = $command;
            if (in_array('ci', $command, true) || in_array('build', $command, true) || in_array('pack', $command, true)) {
                $buildEnvironments[] = $process->environment;
            }
            if (($metadata = ScopedGitFixture::bootstrap($process)) !== null) {
                return $metadata;
            }
            if (in_array('--version', $command, true)) {
                return Process::result("11.19.1\n");
            }
            if (in_array('fetch', $command, true)) {
                File::put($process->path.'/package.json', json_encode(['name' => $next['name'], 'version' => $next['version']]));
                File::put($process->path.'/package-lock.json', '{"lockfileVersion":3}');
            }
            if (in_array('pack', $command, true)) {
                $destination = $command[array_search('--pack-destination', $command, true) + 1];
                File::copy($next['tarball'], $destination.'/packed.tgz');

                return Process::result(json_encode([['name' => $next['name'], 'version' => $next['version'],
                    'filename' => 'packed.tgz', 'integrity' => $next['integrity']]]));
            }

            return Process::result(in_array('rev-parse', $command, true) ? $next['commit'] : '');
        });
        $installer = new CandidateInstaller($this->root);
        $installer->install($repo, $next['commit']);
        $installed = $installer->state()[$repo];
        $this->assertSame('fixture-tarball', $installed['kind']);
        $this->assertNotSame($previous['tarball'], $installed['tarball']);
        $packs = array_values(array_filter($commands, static fn (array $c): bool => in_array('pack', $c, true)));
        $this->assertCount(1, $packs);
        $this->assertContains('--ignore-scripts', $packs[0]);
        $this->assertContains('--workspaces=false', $packs[0]);
        foreach ($commands as $command) {
            if (in_array('ci', $command, true) || in_array('build', $command, true)) {
                $this->assertContains('--ignore-scripts', $command, 'Only the explicit build may run; lifecycle hooks stay disabled.');
            }
        }
        foreach ($buildEnvironments as $environment) {
            $this->assertSame('sqlite', $environment['DB_CONNECTION'] ?? null);
            $this->assertSame(false, $environment['LAB328_CANARY'] ?? null, 'Ambient candidate-build environment must be scrubbed.');
        }
        $installer->restore($repo);
        $this->assertSame($original, $installer->state());
        $this->assertSame($beforeState, file_get_contents($this->root.'/candidates.json'));
        $this->assertSame($beforeBytes, file_get_contents($previous['tarball']));
        $this->assertSame(file_get_contents($next['tarball']), file_get_contents($installed['tarball']));
        $this->assertSame("unchanged\x00", file_get_contents($this->root.'/node_modules/shared-canary'));
    }

    public static function selectedPackages(): array
    {
        return ['adapter' => ['fancy-3d-three'], 'core' => ['fancy-3d']];
    }

    private function state(array $state): void
    {
        File::put($this->root.'/candidates.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");
    }

    private function pack(string $repo, string $commit, array $extra = []): array
    {
        $dir = $this->root.'/graph/candidates/'.$repo.'-'.substr($commit, 0, 8);
        File::ensureDirectoryExists($dir.'/source/package');
        File::put($dir.'/source/package/package.json', json_encode(['name' => '@particle-academy/'.$repo,
            'version' => '0.4.0', 'type' => 'module', 'exports' => './index.js'] + $extra, JSON_THROW_ON_ERROR));
        File::put($dir.'/source/package/index.js', 'export const identity = "'.$commit.'";');
        $tar = new PharData($dir.'/packed.tar');
        $tar->buildFromDirectory($dir.'/source');
        $tar->compress(Phar::GZ, '.tgz');
        unset($tar);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => '@particle-academy/'.$repo,
            'version' => '0.4.0', 'commit' => $commit, 'tarball' => $dir.'/packed.tgz',
            'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $dir.'/packed.tgz', true))];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/graph/candidates'))->snapshot($entry);

        return $entry;
    }
}
