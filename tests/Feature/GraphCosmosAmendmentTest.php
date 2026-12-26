<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class GraphCosmosAmendmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_amendment_requests_approval_and_keeps_old_runs_and_lanes(): void
    {
        $tests = new LabTests;
        $old = $this->oldApproved();
        Queue::fake();
        $run = (new LabRuns)->adhoc($old['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'graph-v1']], reviewPolicy: 'checks');
        $lanes = DB::table('lab_test_lanes')->where('test_id', $old['id'])->get()->map(fn ($row): array => array_diff_key((array) $row, array_flip(['id', 'test_id', 'created_at', 'updated_at'])))->all();
        $migration = require database_path('migrations/2026_11_28_000200_amend_graph_cosmos_lenses.php');
        $migration->up();
        $current = $tests->findBySlug('graph-views-v1');

        $this->assertSame('awaiting_approval', $current['status']);
        $this->assertSame($old['id'], $current['supersedes_id']);
        $this->assertSame($old['revision'] + 1, $current['revision']);
        $this->assertSame((require database_path('data/graph_briefs_040.php'))[0]['structural'], $current['structural']);
        $this->assertSame('superseded', $tests->find($old['id'])['status']);
        $this->assertSame($old['id'], (int) DB::table('lab_runs')->where('id', $run['id'])->value('test_id'));
        $this->assertSame($lanes, DB::table('lab_test_lanes')->where('test_id', $current['id'])->get()->map(fn ($row): array => array_diff_key((array) $row, array_flip(['id', 'test_id', 'created_at', 'updated_at'])))->all());
        $this->assertDatabaseHas('lab_test_amendments', ['from_test_id' => $old['id'], 'to_test_id' => $current['id']]);
        $counts = [DB::table('lab_tests')->count(), DB::table('lab_test_amendments')->count()];
        $migration->up();
        $this->assertSame($counts, [DB::table('lab_tests')->count(), DB::table('lab_test_amendments')->count()]);
    }

    public function test_an_unrecognized_authored_change_is_refused_without_writes(): void
    {
        $this->oldApproved(extra: "\n- An unrelated authored requirement.");
        $counts = [DB::table('lab_tests')->count(), DB::table('lab_test_amendments')->count()];
        $migration = require database_path('migrations/2026_11_28_000200_amend_graph_cosmos_lenses.php');
        try {
            $migration->up();
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('different authored expectations', $error->getMessage());
            $this->assertSame($counts, [DB::table('lab_tests')->count(), DB::table('lab_test_amendments')->count()]);

            return;
        }
        $this->fail('An unknown authored requirement must not be overwritten');
    }

    public static function unreviewedFields(): array
    {
        return [['title'], ['brief'], ['semantic']];
    }

    #[DataProvider('unreviewedFields')]
    public function test_title_brief_and_semantic_changes_cannot_bypass_the_wording_review(string $field): void
    {
        $this->oldApproved(changedField: $field);
        $migration = require database_path('migrations/2026_11_28_000200_amend_graph_cosmos_lenses.php');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('different authored expectations');
        $migration->up();
    }

    private function oldApproved(string $extra = '', ?string $changedField = null): array
    {
        $tests = new LabTests;
        $current = $tests->findBySlug('graph-views-v1');
        $structural = preg_replace('/^- (?:In the default cosmos|With cosmos galaxies|Configured constellations).*\R?/m', '', (require database_path('data/graph_briefs_040.php'))[0]['structural']);
        $structural = str_replace('the clustered view makes one cluster per type', 'the clustered view and the cosmos make one cluster per type', $structural).$extra;
        $spec = LabTests::specOf($current);
        $old = $tests->revise($current['id'], new TestSpec(lab: $spec->lab,
            title: $spec->title.($changedField === 'title' ? ' Unreviewed' : ''),
            brief: $spec->brief.($changedField === 'brief' ? ' Unreviewed' : ''),
            structural: $structural, semantic: $spec->semantic.($changedField === 'semantic' ? ' Unreviewed' : ''), kind: $spec->kind));
        DB::table('lab_tests')->where('id', $current['id'])->update(['slug' => null]);
        DB::table('lab_tests')->where('id', $old['id'])->update(['slug' => 'graph-views-v1']);
        $tests->requestApproval($old['id']);
        $tests->approveAsAgent($old['id'], 'test', 'Historical approved graph contract setup');

        return $tests->find($old['id']);
    }
}
