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

final class CodeEditorGutterAmendmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_fresh_databases_keep_every_old_requirement_and_add_the_gutter_cases(): void
    {
        $test = (new LabTests)->findBySlug(CodeEditorRunner::REFERENCE);
        $this->assertStringContainsString('200,000', $test['brief']);
        $this->assertStringContainsString('669.5', $test['brief']);
        $this->assertStringContainsString('20,000', $test['brief']);
        $this->assertStringContainsString('height 0', $test['structural']);
        $this->assertSame('awaiting_approval', $test['status']);
    }

    public function test_the_approved_revision_and_approval_remain_unchanged_in_an_audited_amendment(): void
    {
        $this->assertTrue(method_exists(CodeEditorBrief::class, 'legacy'));
        $tests = new LabTests;
        $tests->delete($tests->findBySlug(CodeEditorRunner::REFERENCE)['id']);
        $old = CodeEditorBrief::legacy();
        $row = $tests->draft(new TestSpec(lab: TestSpec::LAB_SITES, title: $old['title'], brief: $old['brief'], structural: $old['structural'], semantic: $old['semantic'], kind: CodeEditorRunner::KIND), 'test');
        DB::table('lab_tests')->where('id', $row['id'])->update(['slug' => CodeEditorRunner::REFERENCE]);
        (new TestLanes)->replace($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CodeEditorRunner::REFERENCE]]);
        $tests->requestApproval($row['id']);
        $previous = $tests->approveAsAgent($row['id'], 'test', 'Previous zero-paid editor words');
        $this->assertSame('1bd8275eb7f98df92637f0ce37b2957b98dc4a735afea1a53371cf223ca67496', $previous['digest']);
        $approval = DB::table('lab_test_approvals')->where('test_id', $previous['id'])->get()->toArray();
        $path = database_path('migrations/2026_12_29_005000_amend_editor_gutter_reference.php');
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
        $this->assertSame('awaiting_approval', $current['status']);
        $this->assertSame($previous['id'], $current['supersedes_id']);
        $this->assertSame(CodeEditorBrief::get()['brief'], $current['brief']);
        $this->assertSame(CodeEditorBrief::get()['structural'], $current['structural']);
        $this->assertSame(CodeEditorBrief::get()['semantic'], $current['semantic']);
        $this->assertSame(1, DB::table('lab_test_amendments')->where('slug', CodeEditorRunner::REFERENCE)->count());
        $this->assertSame($previous['digest'], DB::table('lab_test_amendments')->where('to_test_id', $current['id'])->value('from_digest'));
        $migration->up();
        $this->assertSame($current['id'], $tests->findBySlug(CodeEditorRunner::REFERENCE)['id']);
    }
}
