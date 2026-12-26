<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\Graph\GraphBriefs;
use App\Lab\Graph\GraphChecks;
use App\Lab\Graph\GraphFixture;
use App\Lab\Graph\GraphPackages;
use App\Lab\Graph\GraphRunner;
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
 * `graph`: every built-in fancy-graph view (four 2D, three 3D on fancy-3d-three)
 * mounted in a real browser through the candidate's public API, as a consumer's
 * frontend installs it, on the graph in lanes/graph/app/data.json.
 *
 * The runs under tests/Fixtures/graph are REAL runs of the fixture build
 * (App\Lab\Graph\GraphFixture) and lanes/graph/driver.mjs:
 *
 * - `cosmos-050`: fancy-graph at 4bdc9b5 with published core 0.7.0 and three
 *   adapter 0.5.0: the passing control for grouped default galaxies;
 * - `cosmos-050-default-disabled`: the same candidate and dependency bytes,
 *   in a host that wrongly disables the default galaxies;
 * - `cosmos-050-before-step-fix`: d3002e3, which stepped to a synthetic core;
 * - `cosmos-040`: the superseded optional-galaxy definition's real control;
 * - `main`: the preserved historical run at d143e17;
 * - `before-type-colours`: fancy-graph at da912c9, one commit earlier, which
 *   hashed each node type into the palette on its own, so five types landed on
 *   three colours. The benchmark found that defect; this run is the proof the
 *   type-colours check discriminates. The historical run also predates the
 *   observed cosmos contract, so now fails preset-shape as well.
 *
 * The run itself is the benchmark (`lab:run graph-views-v1 --review-policy=checks`).
 */
final class GraphBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    // ------------------------------------------------------------- the checks

    public function test_the_real_main_run_passes_every_step(): void
    {
        $run = $this->real('cosmos-050');
        $this->assertSame('4bdc9b55a0b045fad8604d5ed28e2c2bab08b963', $run['provenance']['fancy-graph']['commit']);
        $out = GraphChecks::evaluate($run['driver']);

        $this->assertSame([], $out['failures']);
        $this->assertSame(GraphChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(GraphChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_superseded_040_control_is_retained_and_fails_only_the_new_cosmos_shape(): void
    {
        $run = $this->real('cosmos-040');
        $this->assertSame('de74f7da0968f71f82d7610d6789327e738ad374', $run['provenance']['fancy-graph']['commit']);
        $this->assertSame(['preset-shape'], $this->failed(GraphChecks::evaluate($run['driver'])));
    }

    public function test_a_real_host_that_disables_default_galaxies_fails_shape_with_the_same_package_bytes(): void
    {
        $run = $this->real('cosmos-050-default-disabled');
        $this->assertSame('4bdc9b55a0b045fad8604d5ed28e2c2bab08b963', $run['provenance']['fancy-graph']['commit']);
        $this->assertTrue($run['provenance']['compiled_package_bytes_unchanged']);
        $this->assertSame(['preset-shape'], $this->failed(GraphChecks::evaluate($run['driver'])));
    }

    public function test_run_1563_still_refuses_synthetic_cores_in_input_counts_and_n4_navigation(): void
    {
        $run = $this->real('before-synthetic-separation');
        $this->assertSame(1563, $run['provenance']['run_id']);
        $this->assertSame('1f318348ad82189135e523f9ae31c97227f74422', $run['provenance']['fancy-graph']['commit']);
        $out = GraphChecks::evaluate($run['driver']);
        $this->assertSame(['views-render', 'step-focus', 'neighbourhood', 'preset-shape'], $this->failed($out));
        $this->assertStringContainsString('40 nodes and 45 links', implode(' ', $this->step($out, 'views-render')['problems']));
        $this->assertStringContainsString('cosmos:galaxy:event', implode(' ', $this->step($out, 'step-focus')['problems']));
        $this->assertStringContainsString('cosmos:galaxy:event', implode(' ', $this->step($out, 'neighbourhood')['problems']));
    }

    public function test_the_real_050_control_before_the_focus_fix_remains_red_on_core_stepping(): void
    {
        $run = $this->real('cosmos-050-before-step-fix');
        $this->assertSame('d3002e37f7a029161d45896f67ba6d11958de33c', $run['provenance']['fancy-graph']['commit']);
        $this->assertSame('cosmos:galaxy:event', $run['driver']['observations']['views']['3d:cosmos']['step']['previous_back']);
        $out = GraphChecks::evaluate($run['driver']);
        $this->assertSame(['step-focus'], $this->failed($out));
        $this->assertStringContainsString('wraps to the last link, "n15"', implode(' ', $this->step($out, 'step-focus')['problems']));
    }

    public function test_the_historical_colour_twin_fails_colours_and_the_superseded_cosmos_contract_only(): void
    {
        $run = $this->real('before-type-colours');
        $this->assertSame('da912c945f0d4ae75b75c77265cccd4638dacb2e', $run['provenance']['fancy-graph']['commit']);
        $out = GraphChecks::evaluate($run['driver']);

        $this->assertSame(['type-colours', 'preset-shape'], $this->failed($out));
        $problems = implode(' ', $this->step($out, 'type-colours')['problems']);
        foreach (['2d:network', '2d:radial', '2d:hierarchy', '2d:clustered', '3d:network', '3d:cosmos', '3d:layered'] as $view) {
            $this->assertStringContainsString($view.': the ', $problems, "every view painted two types alike: {$view}");
        }
    }

    public function test_the_real_disconnected_lens_host_fails_shape_only_with_the_same_040_package(): void
    {
        $run = $this->real('cosmos-lenses-disconnected');
        $this->assertSame('de74f7da0968f71f82d7610d6789327e738ad374', $run['provenance']['fancy-graph']['commit']);
        $this->assertTrue($run['provenance']['compiled_assets_unchanged']);
        $out = GraphChecks::evaluate($run['driver']);
        $this->assertSame(['preset-shape'], $this->failed($out));
        $problems = implode(' ', $this->step($out, 'preset-shape')['problems']);
        foreach (['explicit galaxies', 'constellations', 'recency comets', 'canvas pixels'] as $part) {
            $this->assertStringContainsString($part, $problems);
        }
    }

    public function test_the_expectations_come_from_the_data_file(): void
    {
        $data = GraphChecks::data();
        $this->assertCount(40, $data['nodes']);
        $this->assertCount(45, $data['links']);
        // n4: its parent n1 first, its children n13, n14, n15 after (data.json's link order).
        $this->assertSame(['n1', 'n13', 'n14', 'n15'], GraphChecks::neighbours('n4', $data));
        $this->assertSame('<b>bold</b> & <i>tags</i> stay text', collect($data['nodes'])->firstWhere('id', 'n7')['label']);
    }

    /**
     * Each mutant breaks one fact the driver recorded; each must fail exactly
     * the check that guards it.
     *
     * @return array<string, array{0:string, 1:callable}>
     */
    public static function mutants(): array
    {
        return [
            'no version recorded' => ['candidate-loaded', static function (array &$r): void {
                $r['driver']['version'] = null;
            }],
            'a 3D preset missing' => ['presets-listed', static function (array &$r): void {
                $r['driver']['presets']['3d'] = ['network', 'cosmos'];
            }],
            'an extra 2D preset' => ['presets-listed', static function (array &$r): void {
                $r['driver']['presets']['2d'][] = 'sunburst';
            }],
            'a node dropped' => ['views-render', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:hierarchy']['mounted']['attrs']['nodes'] = '39';
            }],
            'the wrong preset on the root' => ['views-render', static function (array &$r): void {
                $r['driver']['observations']['views']['3d:layered']['mounted']['attrs']['preset'] = 'network';
            }],
            'the dark background in light' => ['views-render', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:radial']['mounted']['pixels']['corner'] = [11, 16, 32];
            }],
            'nothing drawn' => ['views-render', static function (array &$r): void {
                $r['driver']['observations']['views']['3d:cosmos']['mounted']['pixels']['drawn'] = 0;
            }],
            'two types alike' => ['type-colours', static function (array &$r): void {
                $c = &$r['driver']['observations']['views']['3d:cosmos']['colours'];
                $c['event']['rgb'] = $c['project']['rgb'];
            }],
            'a type never sampled' => ['type-colours', static function (array &$r): void {
                unset($r['driver']['observations']['views']['2d:network']['colours']['place']);
            }],
            'the click selected nothing' => ['pick-select', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:clustered']['pick']['selected'] = '';
            }],
            'the click reported as the agent' => ['pick-select', static function (array &$r): void {
                $r['driver']['observations']['views']['3d:network']['pick']['selections'] = [['id' => 'n4', 'source' => 'agent']];
            }],
            'a label became markup' => ['labels-text', static function (array &$r): void {
                $r['driver']['observations']['views']['3d:network']['labels']['markup_elements'] = 2;
            }],
            'a label lost its tags' => ['labels-text', static function (array &$r): void {
                foreach ($r['driver']['observations']['views']['2d:network']['labels']['shown'] as &$l) {
                    if ($l['id'] === 'n7') {
                        $l['text'] = 'bold & tags stay text';
                    }
                }
            }],
            'a step out of link order' => ['step-focus', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:hierarchy']['step']['next'] = 'n13';
            }],
            'neighbours reordered' => ['step-focus', static function (array &$r): void {
                $r['driver']['observations']['views']['3d:layered']['step']['neighbors'] = ['n13', 'n1', 'n14', 'n15'];
            }],
            'the focus attribute lagging' => ['step-focus', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:radial']['step']['focused_attr'] = 'n4';
            }],
            'a stranger labelled' => ['neighbourhood', static function (array &$r): void {
                $r['driver']['observations']['views']['3d:cosmos']['neighbourhood']['labels'][] = 'n30';
            }],
            'the focus unlabelled' => ['neighbourhood', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:network']['neighbourhood']['labels'] = ['n1', 'n13'];
            }],
            '2D zoom ignored' => ['camera', static function (array &$r): void {
                $c = &$r['driver']['observations']['views']['2d:network']['camera'];
                $c['after_zoom']['zoom'] = $c['after_orbit']['zoom'];
            }],
            '2D orbit claimed' => ['camera', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:clustered']['camera']['orbit_returned'] = true;
            }],
            '3D orbit ignored' => ['camera', static function (array &$r): void {
                $c = &$r['driver']['observations']['views']['3d:cosmos']['camera'];
                $c['after_orbit']['yaw'] = $c['before']['yaw'];
            }],
            '3D zoom the wrong way' => ['camera', static function (array &$r): void {
                $c = &$r['driver']['observations']['views']['3d:layered']['camera'];
                $c['after_zoom']['distance'] = $c['after_orbit']['distance'] * 2;
            }],
            'radial off centre' => ['preset-shape', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:radial']['shape']['centred_on_selection'] = [12, 0, 0];
            }],
            'hierarchy upside down' => ['preset-shape', static function (array &$r): void {
                $p = &$r['driver']['observations']['views']['2d:hierarchy']['shape']['positions'];
                [$p['n0'][1], $p['n13'][1]] = [$p['n13'][1], $p['n0'][1]];
            }],
            'a cluster missing' => ['preset-shape', static function (array &$r): void {
                array_pop($r['driver']['observations']['views']['2d:clustered']['shape']['clusters']);
            }],
            'a layer bent' => ['preset-shape', static function (array &$r): void {
                $r['driver']['observations']['views']['3d:layered']['shape']['positions']['n0'][1] += 5;
            }],
            'a flat 3D network' => ['preset-shape', static function (array &$r): void {
                foreach ($r['driver']['observations']['views']['3d:network']['shape']['positions'] as &$p) {
                    $p[2] = 0;
                }
            }],
            'the second theme not painted' => ['theme', static function (array &$r): void {
                $r['driver']['observations']['views']['3d:network']['theme']['second_pixels']['corner'] = [11, 16, 32];
            }],
            'the second theme not on the root' => ['theme', static function (array &$r): void {
                $r['driver']['observations']['views']['2d:hierarchy']['theme']['second_attrs']['theme'] = 'light';
            }],
            'a console error' => ['no-errors', static function (array &$r): void {
                $r['driver']['console_errors'][] = 'THREE.WebGLRenderer: Context Lost.';
            }],
        ];
    }

    #[DataProvider('mutants')]
    public function test_each_mutant_fails_exactly_its_own_check(string $check, callable $mutate): void
    {
        $run = $this->real('cosmos-050');
        $mutate($run);

        $this->assertSame([$check], $this->failed(GraphChecks::evaluate($run['driver'])));
    }

    public function test_a_view_never_observed_or_not_driven_fails_and_a_driver_error_fails(): void
    {
        $run = $this->real('cosmos-050');
        unset($run['driver']['observations']['views']['3d:layered']);
        $out = GraphChecks::evaluate($run['driver']);
        $this->assertStringContainsString('3d:layered: never observed', implode(' ', $this->step($out, 'views-render')['problems']));

        $run = $this->real('cosmos-050');
        $run['driver']['observations']['views']['2d:radial'] = ['error' => 'page.evaluate: Target closed'];
        $this->assertContains('pick-select', $this->failed(GraphChecks::evaluate($run['driver'])));

        $run = $this->real('cosmos-050');
        $run['driver']['errors'] = ['Error: boom'];
        $this->assertSame([['check' => 'driver', 'step' => null, 'detail' => 'Error: boom']], GraphChecks::evaluate($run['driver'])['failures']);
    }

    public function test_an_empty_run_passes_nothing(): void
    {
        $out = GraphChecks::evaluate([]);

        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    public function test_hue_reads_the_colour_wheel(): void
    {
        $this->assertEqualsWithDelta(0.0, GraphChecks::hue([255, 0, 0]), 0.01);
        $this->assertEqualsWithDelta(120.0, GraphChecks::hue([0, 255, 0]), 0.01);
        $this->assertEqualsWithDelta(240.0, GraphChecks::hue([0, 0, 255]), 0.01);
        $this->assertEqualsWithDelta(330.0, GraphChecks::hue([255, 0, 127.5]), 0.01);
        // Shading keeps the hue: a darker red is still red.
        $this->assertEqualsWithDelta(GraphChecks::hue([200, 40, 40]), GraphChecks::hue([100, 20, 20]), 0.01);
    }

    // ---------------------------------------------------------- the fixture

    public function test_the_lab_knows_where_the_package_goes(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-graph', 'repo' => 'fancy-graph'],
            (new CandidateInstaller)->resolve('fancy-graph'));
        $this->assertSame('fixture', GraphPackages::find('fancy-graph')['target']);
        $this->assertSame(['fancy-graph'], GraphRunner::MUST_LOAD);
        $this->assertSame(storage_path('app/graph'), config('lab.graph.root'));
    }

    public function test_the_fixture_refuses_without_the_candidate_and_keys_on_its_integrity(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);

        try {
            (new GraphFixture($root))->ensure();
            $this->fail('built a fixture with no candidate');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lab:install-candidate fancy-graph', $e->getMessage());
        }

        $state = ['fancy-graph' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-graph', 'kind' => 'fixture-tarball',
            'tarball' => $root.'/a.tgz', 'integrity' => 'sha512-a', 'commit' => str_repeat('a', 40), 'version' => '0.1.0']];
        File::put($root.'/lab-candidates.json', json_encode($state));
        $first = (new GraphFixture($root))->key();
        $state['fancy-graph']['integrity'] = 'sha512-b';
        File::put($root.'/lab-candidates.json', json_encode($state));
        $this->assertNotSame($first, (new GraphFixture($root))->key(), 'another tarball is another fixture');
    }

    public function test_the_fixture_installs_fancy_3d_three_at_the_version_the_candidate_pins(): void
    {
        $root = $this->tempDir();
        $fixture = new GraphFixture($root);
        $pack = static function (string $name, array $manifest) use ($root): string {
            File::ensureDirectoryExists($root.'/src-'.$name.'/package');
            File::put($root.'/src-'.$name.'/package/package.json', json_encode($manifest));
            $tar = new PharData($root.'/'.$name.'.tar');
            $tar->buildFromDirectory($root.'/src-'.$name);
            $tar->compress(\Phar::GZ, '.tgz');
            unset($tar);

            return $root.'/'.$name.'.tgz';
        };

        $dev = $pack('dev', ['devDependencies' => [GraphFixture::THREE_ADAPTER => '^0.3.0'], 'peerDependencies' => [GraphFixture::THREE_ADAPTER => '>=0.3.0 <2.0']]);
        $this->assertSame('^0.3.0', $fixture->adapterSpec(['tarball' => $dev]));
        $peer = $pack('peer', ['peerDependencies' => [GraphFixture::THREE_ADAPTER => '>=0.3.0 <2.0']]);
        $this->assertSame('>=0.3.0 <2.0', $fixture->adapterSpec(['tarball' => $peer]));

        $none = $pack('none', ['name' => '@particle-academy/fancy-graph']);
        $this->expectExceptionMessage('names no @particle-academy/fancy-3d-three');
        $fixture->adapterSpec(['tarball' => $none]);
    }

    public function test_the_runner_refuses_without_the_candidate(): void
    {
        $root = $this->tempDir();
        config(['lab.certify.candidates' => $root.'/lab-candidates.json']);
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => GraphRunner::REFERENCE], 'checks');

        $report = (new GraphRunner(new GraphFixture($root)))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('lab:install-candidate fancy-graph', $report->structural->reasoning);
    }

    // ------------------------------------------------------------------ wiring

    public function test_the_brief_is_a_graph_test_with_only_the_zero_paid_lane_and_an_agent_may_approve_it(): void
    {
        $this->assertContains('graph', TestSpec::SITE_KINDS);
        $this->assertArrayHasKey(GraphRunner::REFERENCE, LaneCatalog::REFERENCES[TestSpec::LAB_SITES]);
        $this->assertContains(GraphRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);

        $brief = GraphBriefs::find('graph-views-v1');
        $test = (new LabTests)->findBySlug($brief['slug']);
        $this->assertNotNull($test);
        $this->assertSame([TestSpec::LAB_SITES, 'graph', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, GraphRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);

        // The structural text names every step's subject, so the brief and the checks stay in step.
        foreach (['four 2D presets', 'three 3D presets', 'own colour', 'real mouse click', 'as text', 'stepFocus', 'neighbourhood mode', 'orbit', 'own shape', '#f8fafc', 'No page error'] as $claim) {
            $this->assertStringContainsString($claim, $brief['structural']);
        }

        $approved = (new LabTests)->approveAsAgent($test['id'], 'claude fancy', 'releases fancy-graph 0.1.0');
        $this->assertSame('approved', $approved['status']);
    }

    public function test_a_model_lane_and_the_model_review_policy_are_refused_before_anything_starts(): void
    {
        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => GraphRunner::REFERENCE], 'model');
        $report = (new GraphRunner($this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertStringContainsString('--review-policy=checks', $report->structural->reasoning);
        $this->assertSame('graph', $report->toArray()['kind']);

        [$laneId, $test] = $this->lane(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'], 'model');
        $report = (new GraphRunner($this->fixtureThatMustNotBuild()))->run($laneId, $test);
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('zero-paid', $report->structural->reasoning);
    }

    public function test_a_graph_lane_is_not_credited_with_the_prism_browser(): void
    {
        $used = UsedPackages::forLane('sites', 'php', 'reference', 'checks', ['instrument' => 'graph']);

        $this->assertNotContains('prism-browser', array_column($used, 'repo'));
    }

    public function test_the_run_page_shows_a_graph_lane_and_every_file_it_writes_is_classified(): void
    {
        [$laneId] = $this->lane(['runtime' => 'php', 'builder' => 'reference', 'reference' => GraphRunner::REFERENCE], 'checks');
        $report = new KitSiteReport(LabTest::fromRow((new LabTests)->findBySlug('graph-views-v1')), Verdict::pass('ok'),
            ['steps' => [['index' => 0, 'call' => 'views-render', 'by' => 'browser', 'pass' => true, 'problems' => [], 'text' => 'ok']]], [], 'graph');
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report->toArray())]);

        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($root);
        $files = [...GraphRunner::FILES, 'screenshots/2d-network.png', 'screenshots/3d-cosmos-neighbourhood.png',
            'screenshots/3d-cosmos-galaxies.png', 'screenshots/3d-cosmos-no-galaxies.png', 'screenshots/3d-cosmos-lenses.png'];
        foreach ($files as $file) {
            File::ensureDirectoryExists(dirname($root.'/'.$file));
            File::put($root.'/'.$file, '{}');
        }

        try {
            $listing = KitRunArtifacts::dir($laneId)->listing();
            $this->assertSame([], $listing['unclassified']);
            $this->assertCount(count($files), $listing['files']);
            foreach (['3d-cosmos-galaxies.png', '3d-cosmos-lenses.png'] as $name) {
                $this->assertTrue(CliSurfaces::recognisesName($name), 'A written cosmos screenshot must have a declared surface');
                $this->assertSame('screenshot', CliSurfaces::classify('kit-run', 'screenshots/'.$name)['type']);
            }

            $data = KitRunArtifacts::forLane($laneId);
            $this->assertSame('graph', $data['kind']);
            $this->assertSame('views-render', $data['steps'][0]['call']);
        } finally {
            File::deleteDirectory($root);
        }

        $this->assertContains('app/Lab/Graph', CliSurfaces::WRITERS);
        $this->assertContains('lanes/graph', CliSurfaces::WRITERS);
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array{driver: array<string,mixed>, provenance: array<string,mixed>} */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/graph/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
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

    /** @return array{0:int, 1:LabTest} */
    private function lane(array $config, string $policy): array
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('graph-views-v1');
        if ($row['status'] !== 'approved') {
            (new LabTests)->approveAsAgent($row['id'], 'test', 'lane helper');
            $row = (new LabTests)->findBySlug('graph-views-v1');
        }
        $run = (new LabRuns)->adhoc($row['id'], [$config], reviewPolicy: $policy);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row)];
    }

    private function fixtureThatMustNotBuild(): GraphFixture
    {
        return new class extends GraphFixture
        {
            public function ensure(?callable $say = null): array
            {
                throw new RuntimeException('The fixture must not be prepared for a refused lane.');
            }
        };
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework/testing/graph-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($dir);
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($dir));

        return $dir;
    }
}
