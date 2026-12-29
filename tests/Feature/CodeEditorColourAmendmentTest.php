<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CodeEditor\CodeEditorBrief;
use App\Lab\CodeEditor\CodeEditorRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CodeEditorColourAmendmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_fresh_definitions_require_coloured_text_and_highlights_without_dropping_gutters(): void
    {
        $row = (new LabTests)->findBySlug(CodeEditorRunner::REFERENCE);
        $this->assertStringContainsString('JavaScript', $row['brief']);
        $this->assertStringContainsString('highlight', $row['brief']);
        $this->assertStringContainsString('200,000', $row['brief']);
        $this->assertStringContainsString('height 0', $row['structural']);
        $this->assertSame('awaiting_approval', $row['status']);
    }

    public function test_an_amendment_keeps_the_gutter_approval_and_completed_run_byte_for_byte(): void
    {
        $this->assertTrue(method_exists(CodeEditorBrief::class, 'gutter'));
        $tests = new LabTests;
        $tests->delete($tests->findBySlug(CodeEditorRunner::REFERENCE)['id']);
        $old = CodeEditorBrief::gutter();
        $draft = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $old['title'], brief: $old['brief'], structural: $old['structural'], semantic: $old['semantic'], kind: CodeEditorRunner::KIND), 'test');
        DB::table('lab_tests')->where('id', $draft['id'])->update(['slug' => CodeEditorRunner::REFERENCE]);
        (new TestLanes)->replace($draft['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CodeEditorRunner::REFERENCE]]);
        $tests->requestApproval($draft['id']);
        $previous = $tests->approveAsAgent($draft['id'], 'test', 'Previous measured gutter revision');
        $this->assertSame('283915cce9a66966c2b6ef2807a3cb05db8d6c62d19e7e89dfef42abcb9c1b54', $previous['digest']);
        $approval = DB::table('lab_test_approvals')->where('test_id', $previous['id'])->get()->toArray();
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $previous['id'], 'lab' => TestSpec::LAB_SITES,
            'digest' => $previous['digest'], 'lane_order' => '[]', 'state' => 'done', 'review_policy' => 'checks']);
        $runBefore = (array) DB::table('lab_runs')->find($run);
        $path = database_path('migrations/2026_12_29_006000_amend_editor_coloured_rows.php');
        $this->assertFileExists($path);
        $migration = require $path;
        $migration->up();
        $current = $tests->findBySlug(CodeEditorRunner::REFERENCE);
        $this->assertNotSame($previous['id'], $current['id']);
        $this->assertSame('superseded', $tests->find($previous['id'])['status']);
        foreach (['brief', 'structural', 'semantic', 'digest'] as $key) {
            $this->assertSame($previous[$key], $tests->find($previous['id'])[$key]);
        }
        $this->assertEquals($approval, DB::table('lab_test_approvals')->where('test_id', $previous['id'])->get()->toArray());
        $this->assertSame($runBefore, (array) DB::table('lab_runs')->find($run));
        $this->assertSame('awaiting_approval', $current['status']);
        $this->assertSame($previous['id'], $current['supersedes_id']);
        $this->assertSame(CodeEditorBrief::get()['brief'], $current['brief']);
        $this->assertSame($previous['digest'], DB::table('lab_test_amendments')->where('to_test_id', $current['id'])->value('from_digest'));
        $migration->up();
        $this->assertSame($current['id'], $tests->findBySlug(CodeEditorRunner::REFERENCE)['id']);
    }
}
