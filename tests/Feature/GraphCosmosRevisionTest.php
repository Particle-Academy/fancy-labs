<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Graph\GraphBriefs;
use App\Lab\Graph\GraphChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class GraphCosmosRevisionTest extends TestCase
{
    public function test_the_authored_brief_matches_the_grouped_default_and_explicit_off_contract(): void
    {
        $structural = GraphBriefs::find('graph-views-v1')['structural'];
        $this->assertStringContainsString('grouped data forms galaxies by default', $structural);
        $this->assertStringContainsString('galaxies: false', $structural);
        $this->assertStringContainsString('synthetic', $structural);
        $this->assertStringContainsString('galaxies.by.field = type', $structural);
        $this->assertStringContainsString('constellations', $structural);
        $this->assertStringContainsString('recency', $structural);
        $this->assertStringNotContainsString('clustered view and the cosmos make one cluster per type', $structural);
    }

    public function test_the_grouped_default_has_one_galaxy_per_type_and_separate_core_nodes(): void
    {
        $this->assertSame([], $this->shapeProblems($this->observations()));
    }

    public function test_the_superseded_unconfigured_no_galaxy_default_is_refused(): void
    {
        $driver = $this->observations();
        $driver['observations']['views']['3d:cosmos']['shape']['clusters'] = [];
        $driver['observations']['views']['3d:cosmos']['shape']['cosmos']['default']['clusters'] = [];
        $this->assertNotEmpty($this->shapeProblems($driver));
    }

    public function test_the_neighbors_api_keeps_real_input_order_then_a_marked_core_but_stepping_stays_real_only(): void
    {
        $driver = $this->observations();
        $step = &$driver['observations']['views']['3d:cosmos']['step'];
        $step['neighbors'][] = 'cosmos:galaxy:event';
        $step['neighbor_links'][] = ['id' => 'cosmos:galaxy:event', 'synthetic' => true];
        $steps = array_column(GraphChecks::evaluate($driver)['steps'], null, 'call');
        $this->assertTrue($steps['step-focus']['pass'], implode(' ', $steps['step-focus']['problems']));
        foreach (['unmarked', 'first', 'step-to-core'] as $broken) {
            $copy = $driver;
            $observed = &$copy['observations']['views']['3d:cosmos']['step'];
            match ($broken) {
                'unmarked' => $observed['neighbor_links'][4]['synthetic'] = false,
                'first' => $observed['neighbor_links'] = [$observed['neighbor_links'][4], ...array_slice($observed['neighbor_links'], 0, 4)],
                'step-to-core' => $observed['previous_back'] = 'cosmos:galaxy:event',
            };
            if ($broken === 'first') {
                $observed['neighbors'] = array_column($observed['neighbor_links'], 'id');
            }
            $steps = array_column(GraphChecks::evaluate($copy)['steps'], null, 'call');
            $this->assertFalse($steps['step-focus']['pass']);
        }
    }

    public function test_raw_prepared_links_may_prepend_marked_gravity_while_retaining_input_link_order(): void
    {
        $driver = $this->observations();
        $default = &$driver['observations']['views']['3d:cosmos']['shape']['cosmos']['default'];
        $default['links'] = [...array_slice($default['links'], 45), ...array_slice($default['links'], 0, 45)];
        $default['gravity'] = [...array_fill(0, 40, 2), ...array_fill(0, 45, 0)];
        $default['gravity'][40] = 1; // A real input edge may be used as system gravity.
        $this->assertSame([], $this->shapeProblems($driver));
    }

    public static function brokenDefaults(): array
    {
        return array_map(static fn (string $part): array => [$part], [
            'missing-core', 'unmarked-core', 'nonfinite-core', 'wrong-core-group',
            'unknown-node', 'wrong-input-count', 'wrong-synthetic-count', 'wrong-root-synthetic-count', 'gravity-first',
            'unmarked-gravity', 'unmarked-link', 'core-in-search', 'off-with-clusters', 'off-not-observed',
            'default-wrong-members',
        ]);
    }

    #[DataProvider('brokenDefaults')]
    public function test_default_core_separation_and_the_explicit_off_case_fail_closed(string $part): void
    {
        $driver = $this->observations();
        $cosmos = &$driver['observations']['views']['3d:cosmos']['shape']['cosmos'];
        match ($part) {
            'missing-core' => $cosmos['default']['cores'] = [],
            'unmarked-core' => $cosmos['default']['cores'][0]['synthetic'] = false,
            'nonfinite-core' => $cosmos['default']['cores'][0]['position'] = null,
            'wrong-core-group' => $cosmos['default']['cores'][0]['galaxy'] = 'unknown',
            'unknown-node' => $cosmos['default']['node_ids'][] = 'unexplained',
            'wrong-input-count' => $cosmos['default']['counts']['nodes'] = 45,
            'wrong-synthetic-count' => $cosmos['default']['counts']['synthetic_links'] = 0,
            'wrong-root-synthetic-count' => $cosmos['default']['root_counts']['synthetic_nodes'] = 0,
            'gravity-first' => $cosmos['default']['gravity'] = [...array_fill(0, 40, 2), ...array_fill(0, 45, 0)],
            'unmarked-gravity' => $cosmos['default']['gravity'][45] = 0,
            'unmarked-link' => $cosmos['default']['links'][45]['synthetic'] = false,
            'core-in-search' => $cosmos['default']['search_matches']['event'][] = 'cosmos:galaxy:event',
            'off-with-clusters' => $cosmos['disabled']['clusters'] = $cosmos['default']['clusters'],
            'off-not-observed' => $cosmos['disabled'] = null,
            'default-wrong-members' => $cosmos['default']['clusters'][0]['members'][] = 'n39',
        };
        $this->assertNotEmpty($this->shapeProblems($driver));
    }

    public function test_synthetic_cores_do_not_weaken_the_root_counts_or_n4_interactions(): void
    {
        foreach (['views-render', 'step-focus', 'neighbourhood'] as $call) {
            $driver = $this->observations();
            $view = &$driver['observations']['views']['3d:cosmos'];
            match ($call) {
                'views-render' => $view['mounted']['attrs']['nodes'] = '45',
                'step-focus' => $view['step']['neighbors'][] = 'cosmos:galaxy:event',
                'neighbourhood' => $view['neighbourhood']['labels'][] = 'cosmos:galaxy:event',
            };
            $steps = array_column(GraphChecks::evaluate($driver)['steps'], null, 'call');
            $this->assertFalse($steps[$call]['pass']);
        }
    }

    public function test_a_system_centre_must_resolve_as_a_node_with_a_finite_position(): void
    {
        $driver = $this->observations();
        $driver['observations']['views']['3d:cosmos']['shape']['cosmos']['default']['systems'][0]['position'] = null;
        $this->assertStringContainsString('system', implode(' ', $this->shapeProblems($driver)));
    }

    public function test_explicit_galaxies_keep_the_types_and_exact_input_membership(): void
    {
        $driver = $this->observations();
        $driver['observations']['views']['3d:cosmos']['shape']['cosmos']['galaxies']['clusters'][0]['members'][] = 'n39';
        $this->assertStringContainsString('members', implode(' ', $this->shapeProblems($driver)));
    }

    public function test_configured_constellations_and_recency_comets_cannot_disappear(): void
    {
        foreach (['constellations', 'comets'] as $part) {
            $driver = $this->observations();
            $driver['observations']['views']['3d:cosmos']['shape']['cosmos']['configured'][$part] = [];
            $this->assertStringContainsString($part, implode(' ', $this->shapeProblems($driver)));
        }
    }

    public function test_missing_configuration_observations_fail_closed(): void
    {
        $driver = $this->observations();
        unset($driver['observations']['views']['3d:cosmos']['shape']['cosmos']);
        $this->assertStringContainsString('observ', implode(' ', $this->shapeProblems($driver)));
    }

    public function test_lens_metadata_does_not_substitute_for_drawing_the_layers(): void
    {
        foreach (['comets', 'constellations'] as $layer) {
            $driver = $this->observations();
            $driver['observations']['views']['3d:cosmos']['shape']['cosmos']['configured']['paint'][$layer] = 0;
            $this->assertStringContainsString($layer, implode(' ', $this->shapeProblems($driver)));
        }
    }

    public function test_the_constellation_name_is_visible_text(): void
    {
        $driver = $this->observations();
        $driver['observations']['views']['3d:cosmos']['shape']['cosmos']['configured']['labels'] = [];
        $this->assertStringContainsString('constellations', implode(' ', $this->shapeProblems($driver)));
    }

    public function test_an_unstable_canvas_cannot_pass_as_a_lens_drawing(): void
    {
        $driver = $this->observations();
        $driver['observations']['views']['3d:cosmos']['shape']['cosmos']['configured']['paint_stable']['comets'] = 10;
        $this->assertStringContainsString('comets', implode(' ', $this->shapeProblems($driver)));
    }

    public static function malformed(): array
    {
        return [
            'nested node id' => ['node_ids'],
            'non-array systems' => ['systems'],
            'nested galaxy id' => ['cluster_id'],
            'nested galaxy member' => ['cluster_members'],
            'constellation map instead of list' => ['constellation_map'],
            'comet map instead of list' => ['comet_map'],
        ];
    }

    #[DataProvider('malformed')]
    public function test_malformed_candidate_observations_fail_as_checks_without_warnings(string $part): void
    {
        $driver = $this->observations();
        $cosmos = &$driver['observations']['views']['3d:cosmos']['shape']['cosmos'];
        match ($part) {
            'node_ids' => $cosmos['default']['node_ids'] = [['not-an-id']],
            'systems' => $cosmos['default']['systems'] = 'not-a-list',
            'cluster_id' => $cosmos['galaxies']['clusters'][0]['id'] = ['not-an-id'],
            'cluster_members' => $cosmos['galaxies']['clusters'][0]['members'] = [['not-an-id']],
            'constellation_map' => $cosmos['configured']['constellations'] = ['projects' => ['id' => 'projects']],
            'comet_map' => $cosmos['configured']['comets'] = ['n39' => ['id' => 'n39']],
        };
        $this->assertNotEmpty($this->shapeProblems($driver));
    }

    /** Contract data, deliberately synthetic; real browser captures are tested separately. */
    private function observations(): array
    {
        $driver = json_decode((string) file_get_contents(base_path('tests/Fixtures/graph/run-main.json')), true, flags: JSON_THROW_ON_ERROR)['driver'];
        foreach ($driver['observations']['views'] as &$view) {
            $view['step']['neighbor_links'] = array_map(static fn (string $id): array => ['id' => $id, 'synthetic' => false], $view['step']['neighbors']);
        }
        unset($view);
        $nodes = GraphChecks::data()['nodes'];
        $groups = [];
        foreach ($nodes as $node) {
            $groups[$node['group']][] = $node['id'];
        }
        ksort($groups);
        $shape = &$driver['observations']['views']['3d:cosmos']['shape'];
        $clusters = array_map(
            static fn (string $type, array $ids): array => ['id' => $type, 'members' => ['cosmos:galaxy:'.$type, ...$ids]],
            array_keys($groups), array_values($groups),
        );
        $cores = array_map(static fn (string $type): array => [
            'id' => 'cosmos:galaxy:'.$type, 'galaxy' => $type, 'synthetic' => true, 'position' => [1, 2, 3],
        ], array_keys($groups));
        $shape['clusters'] = array_map(static fn (array $c): array => ['id' => $c['id'], 'members' => count($c['members'])], $clusters);
        $shape['cosmos'] = [
            'default' => [
                'node_ids' => [...array_column($cores, 'id'), ...array_column($nodes, 'id')],
                'counts' => ['nodes' => 40, 'links' => 45, 'synthetic_nodes' => 5, 'synthetic_links' => 40],
                'root_counts' => ['nodes' => 40, 'links' => 45, 'synthetic_nodes' => 5, 'synthetic_links' => 40],
                'cores' => $cores, 'clusters' => $clusters,
                'gravity' => [...array_fill(0, 45, 0), ...array_fill(0, 40, 2)],
                'links' => [...GraphChecks::data()['links'], ...array_merge(...array_map(
                    static fn (string $type, array $ids): array => array_map(static fn (string $id): array => [
                        'source' => $id, 'target' => 'cosmos:galaxy:'.$type, 'kind' => 'cosmos:galaxy', 'synthetic' => true,
                    ], $ids), array_keys($groups), array_values($groups),
                ))],
                'search_matches' => [...array_fill_keys(array_keys($groups), []), 'n4' => ['n4']],
                'systems' => [['id' => 'n0', 'synthetic' => false, 'position' => [0, 0, 0]]],
            ],
            'galaxies' => ['clusters' => $clusters],
            'disabled' => ['clusters' => []],
            'configured' => [
                'constellations' => [['id' => 'projects', 'label' => 'Projects', 'members' => $groups['project']]],
                'constellation_selected' => true,
                'comets' => [['id' => 'n39', 'tail' => 1, 'position' => [1, 2, 3]]],
                'paint' => ['comets' => 10, 'constellations' => 10],
                'paint_stable' => ['comets' => 0, 'constellations' => 0],
                'labels' => ['Projects'],
            ],
        ];

        return $driver;
    }

    private function shapeProblems(array $driver): array
    {
        foreach (GraphChecks::evaluate($driver)['steps'] as $step) {
            if ($step['call'] === 'preset-shape') {
                return $step['problems'];
            }
        }
        $this->fail('No preset-shape judgement');
    }
}
