<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\Template\TemplateBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class TemplateCandidateBriefMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'written by the released fine-print';

    private const NEW = 'written by the fine-print candidate when installed, otherwise its released version';

    public function test_both_approved_briefs_are_preserved_and_new_revisions_only_request_approval(): void
    {
        $old = $this->legacy();
        $tests = new LabTests;
        $before = DB::table('lab_test_amendments')->count();
        $lanes = array_map(fn (array $row): array => $this->lanes($row['id']), $old);
        $migration = $this->migration();
        $migration->up();
        foreach ($old as $slug => $original) {
            $current = $tests->findBySlug($slug);
            $retired = $tests->find($original['id']);
            $this->assertNotSame($original['id'], $current['id']);
            $this->assertSame($original['revision'] + 1, $current['revision']);
            $this->assertSame($original['structural'], $retired['structural']);
            $this->assertSame($original['digest'], $retired['digest']);
            $this->assertSame('superseded', $retired['status']);
            $this->assertSame('awaiting_approval', $current['status']);
            $this->assertNull($current['approved_by_agent']);
            $this->assertSame(0, DB::table('lab_test_approvals')->where('test_id', $current['id'])->count());
            $this->assertSame(str_replace(self::OLD, self::NEW, $original['structural']), $current['structural']);
            $this->assertTrue($tests->isZeroPaid($current['id']));
            $this->assertSame($lanes[$slug], $this->lanes($current['id']));
            $this->assertSame([$current['id']], (new Benchmarks)->find('unit-'.$slug)['tests']);
            $audit = DB::table('lab_test_amendments')->where('from_test_id', $original['id'])->sole();
            $this->assertSame($current['id'], $audit->to_test_id);
            $this->assertSame(
                'Template hosts must load the fine-print candidate when installed. Wording approved by fancy in the recorded maintainer review. Rendering checks unchanged.',
                $audit->reason,
            );
        }
        $this->assertSame($before + 2, DB::table('lab_test_amendments')->count());
        $migration->up();
        $migration->down();
        $this->assertSame($before + 2, DB::table('lab_test_amendments')->count());
    }

    public function test_an_unexpected_second_brief_rolls_back_the_whole_amendment(): void
    {
        $this->legacy(true);
        $before = DB::table('lab_tests')->orderBy('id')->get()->all();
        $amendments = DB::table('lab_test_amendments')->count();
        try {
            $this->migration()->up();
            $this->fail('Unexpected authored words must not be rewritten.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('different authored expectations', $error->getMessage());
        }
        $this->assertEquals($before, DB::table('lab_tests')->orderBy('id')->get()->all());
        $this->assertSame($amendments, DB::table('lab_test_amendments')->count());
    }

    public function test_fresh_briefs_need_no_duplicate_revision(): void
    {
        $before = DB::table('lab_tests')->orderBy('id')->get()->all();
        $this->migration()->up();
        $this->assertEquals($before, DB::table('lab_tests')->orderBy('id')->get()->all());
    }

    private function legacy(bool $unexpected = false): array
    {
        $tests = new LabTests;
        $out = [];
        foreach (TemplateBriefs::all() as $i => $brief) {
            $current = $tests->findBySlug($brief['slug']);
            $old = LabTests::specOf($current);
            $structural = str_replace(self::NEW, self::OLD, $brief['structural']).($unexpected && $i === 1 ? "\nAnother owner requirement." : '');
            $spec = new TestSpec(lab: $old->lab, title: $old->title, brief: $old->brief, structural: $structural, semantic: $old->semantic,
                kind: $old->kind, mustUseKinds: $old->mustUseKinds, expectsPause: $old->expectsPause, referenceIds: $old->referenceIds, input: $old->input);
            // Simulate legacy approved words only in this test's owned SQLite.
            DB::table('lab_tests')->where('id', $current['id'])->update(['structural' => $structural, 'digest' => $spec->digest()]);
            if ($current['status'] !== 'approved') {
                $tests->approveAsAgent($current['id'], 'unit-test', 'legacy writer contract');
            }
            (new Benchmarks)->save('unit-'.$brief['slug'], 'Unit fixture', [$current['id']]);
            $out[$brief['slug']] = $tests->find($current['id']);
        }

        return $out;
    }

    private function lanes(int $test): array
    {
        return DB::table('lab_test_lanes')->where('test_id', $test)->orderBy('position')->get(['runtime', 'builder', 'model', 'reference'])->map(static fn ($row): array => (array) $row)->all();
    }

    private function migration(): object
    {
        return require base_path('database/migrations/2026_11_20_000200_amend_template_candidate_writer.php');
    }
}
