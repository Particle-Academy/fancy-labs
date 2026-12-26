<?php

declare(strict_types=1);

use App\Lab\Graph\GraphBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OLD = '- Each preset lays the graph out in its own shape: the force network spreads its nodes, the 3D network uses depth, the radial view centres the selected node, the hierarchy puts each parent above its child, the clustered view and the cosmos make one cluster per type, and the layered view puts each type on one plane.';

    private const NEW = <<<'TXT'
- Each preset lays the graph out in its own shape: the force network spreads its nodes, the 3D network uses depth, the radial view centres the selected node, the hierarchy puts each parent above its child, the clustered view makes one cluster per type, and the layered view puts each type on one plane.
- In the default cosmos, galaxies are optional and disabled: no galaxy clusters. Every real or synthetic system centre resolves as a node with a finite position, and the input nodes remain present.
- With cosmos galaxies.by.field = type, one galaxy contains exactly the input members of each of the five types.
- Configured constellations expose Projects with exactly the project nodes, a visible text name and working selection. A recency comet lens on at, within 1d and fixed now twelve hours after n39, gives only n39 a positioned tail. Toggling each of the constellations and comets layers changes real canvas pixels; unchanged control frames remain identical.
TXT;

    public function up(): void
    {
        DB::transaction(function (): void {
            $tests = new LabTests;
            // Freeze the authored 0.4 amendment even after the current brief advances.
            $brief = (require database_path('data/graph_briefs_040.php'))[0];
            $current = $tests->findBySlug($brief['slug']);
            if ($current === null) {
                throw new RuntimeException('The graph test is missing; review the lab state before amending.');
            }
            $normalize = static fn (string $text): string => str_replace("\r\n", "\n", $text);
            foreach (['title', 'brief', 'semantic'] as $field) {
                if ($normalize($current[$field]) !== $normalize($brief[$field])) {
                    throw new RuntimeException('The graph test has different authored expectations; review them before amending.');
                }
            }
            if ($current['lab'] !== TestSpec::LAB_SITES || $current['kind'] !== 'graph') {
                throw new RuntimeException('The graph test has different authored expectations; review them before amending.');
            }
            if ($normalize($current['structural']) === $normalize($brief['structural'])
                || $normalize($current['structural']) === $normalize(GraphBriefs::find($brief['slug'])['structural'])) {
                return;
            }
            if (substr_count($brief['structural'], self::NEW) !== 1
                || $normalize($current['structural']) !== $normalize(str_replace(self::NEW, self::OLD, $brief['structural']))) {
                throw new RuntimeException('The graph test has different authored expectations; review them before amending.');
            }
            $old = LabTests::specOf($current);
            $spec = new TestSpec(lab: $old->lab, title: $old->title, brief: $old->brief,
                structural: $brief['structural'], semantic: $old->semantic, kind: $old->kind,
                mustUseKinds: $old->mustUseKinds, expectsPause: $old->expectsPause,
                referenceIds: $old->referenceIds, input: $old->input);
            $revised = $tests->amend($current['id'], $spec,
                'The owner-approved fancy-graph 0.4 cosmos makes galaxies optional; add explicit galaxy, constellation and recency-comet observations. Direction: the recorded maintainer review. Old runs and digests stay on their authored revision; approval is requested only.');
            $tests->requestApproval($revised['id']);
        });
    }

    public function down(): void
    {
        // Keep both authored revisions, old runs and the amendment audit.
    }
};
