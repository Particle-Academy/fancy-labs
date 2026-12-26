<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Graph\GraphBriefs;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class GraphDefaultGalaxiesAmendmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_successor_requests_approval_and_preserves_the_040_run_lane_and_digest(): void
    {
        $tests = new LabTests;
        $old = $this->oldApproved();
        Queue::fake();
        $run = (new LabRuns)->adhoc($old['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'graph-v1']], reviewPolicy: 'checks');
        $before = DB::table('lab_runs')->where('id', $run['id'])->first();
        $lanes = $this->lanes($old['id']);
        $migration = require database_path('migrations/2026_11_28_000300_amend_graph_default_galaxies.php');
        $migration->up();
        $new = $tests->findBySlug('graph-views-v1');
        $this->assertSame('awaiting_approval', $new['status']);
        $this->assertSame($old['id'], $new['supersedes_id']);
        $this->assertSame($old['revision'] + 1, $new['revision']);
        $this->assertSame(GraphBriefs::find('graph-views-v1')['structural'], $new['structural']);
        $this->assertSame('superseded', $tests->find($old['id'])['status']);
        $this->assertSame($old['structural'], $tests->find($old['id'])['structural']);
        $this->assertSame($lanes, $this->lanes($new['id']));
        $this->assertEquals($before, DB::table('lab_runs')->where('id', $run['id'])->first());
        $this->assertDatabaseHas('lab_test_amendments', ['from_test_id' => $old['id'], 'to_test_id' => $new['id']]);
        $counts = [DB::table('lab_tests')->count(), DB::table('lab_test_amendments')->count()];
        $migration->up();
        $this->assertSame($counts, [DB::table('lab_tests')->count(), DB::table('lab_test_amendments')->count()]);
    }

    public static function authoredFields(): array
    {
        return [['title'], ['brief'], ['structural'], ['semantic']];
    }

    #[DataProvider('authoredFields')]
    public function test_unknown_authored_changes_are_refused_without_writes(string $field): void
    {
        $this->oldApproved($field);
        $before = [DB::table('lab_tests')->get()->toJson(), DB::table('lab_test_amendments')->get()->toJson()];
        $migration = require database_path('migrations/2026_11_28_000300_amend_graph_default_galaxies.php');
        try {
            $migration->up();
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('different authored expectations', $error->getMessage());
            $this->assertSame($before, [DB::table('lab_tests')->get()->toJson(), DB::table('lab_test_amendments')->get()->toJson()]);

            return;
        }
        $this->fail('Unreviewed authored changes must not be replaced');
    }

    public function test_a_fresh_database_already_has_the_latest_definition_and_neither_migration_runs_backwards(): void
    {
        $before = [DB::table('lab_tests')->get()->toJson(), DB::table('lab_test_amendments')->get()->toJson()];
        (require database_path('migrations/2026_11_28_000200_amend_graph_cosmos_lenses.php'))->up();
        (require database_path('migrations/2026_11_28_000300_amend_graph_default_galaxies.php'))->up();
        $this->assertSame($before, [DB::table('lab_tests')->get()->toJson(), DB::table('lab_test_amendments')->get()->toJson()]);
        $this->assertSame(GraphBriefs::find('graph-views-v1')['structural'], (new LabTests)->findBySlug('graph-views-v1')['structural']);
    }

    private function lanes(int $id): array
    {
        return DB::table('lab_test_lanes')->where('test_id', $id)->get()->map(fn ($row): array => array_diff_key((array) $row, array_flip(['id', 'test_id', 'created_at', 'updated_at'])))->all();
    }

    private function oldApproved(?string $changed = null): array
    {
        $tests = new LabTests;
        $current = $tests->findBySlug('graph-views-v1');
        $brief = (require database_path('data/graph_briefs_040.php'))[0];
        if ($changed !== null) {
            $brief[$changed] .= ' Unreviewed';
        }
        $old = $tests->revise($current['id'], new TestSpec(lab: TestSpec::LAB_SITES,
            title: $brief['title'], brief: $brief['brief'], structural: $brief['structural'], semantic: $brief['semantic'], kind: 'graph'));
        DB::table('lab_tests')->where('id', $current['id'])->update(['slug' => null]);
        DB::table('lab_tests')->where('id', $old['id'])->update(['slug' => 'graph-views-v1']);
        $tests->requestApproval($old['id']);
        $tests->approveAsAgent($old['id'], 'test', 'Historical approved Graph 0.4 definition fixture');

        return $tests->find($old['id']);
    }
}
