<?php

declare(strict_types=1);

use App\Lab\Graph\GraphBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $tests = new LabTests;
            $brief = GraphBriefs::find('graph-views-v1');
            $oldBrief = (require database_path('data/graph_briefs_040.php'))[0];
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
            if ($normalize($current['structural']) === $normalize($brief['structural'])) {
                return;
            }
            if ($normalize($current['structural']) !== $normalize($oldBrief['structural'])) {
                throw new RuntimeException('The graph test has different authored expectations; review them before amending.');
            }
            $old = LabTests::specOf($current);
            $revised = $tests->amend($current['id'], new TestSpec(lab: $old->lab,
                title: $old->title, brief: $old->brief, structural: $brief['structural'], semantic: $old->semantic,
                kind: $old->kind, mustUseKinds: $old->mustUseKinds, expectsPause: $old->expectsPause,
                referenceIds: $old->referenceIds, input: $old->input),
                'Graph 0.5 groups this input into galaxies by default; galaxies: false disables them. Preserve 40/45 input counts and n4 navigation, with marked synthetic cores and gravity separately observed. Direction: the recorded maintainer review; run 1563 is red evidence. Old runs, digests and lanes remain on their authored revision; request approval only.');
            $tests->requestApproval($revised['id']);
        });
    }

    public function down(): void
    {
        // Preserve both authored revisions and their runs and approval audit.
    }
};
