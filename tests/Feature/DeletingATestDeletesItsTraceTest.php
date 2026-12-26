<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Docs\Stack;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Deleting a test removes its lanes, its runs AND the documents they wrote.
 *
 * ## Why the files are the part worth testing
 *
 * Deleting rows is easy to get right and easy to verify by eye. Deleting the
 * ARTIFACTS is neither: nothing on any page shows them, so an implementation
 * that removed only the history would look completely correct while leaving
 * .xlsx and .pptx files on disk that nothing references and nothing will ever
 * clean up. That failure is invisible until a disk fills.
 */
final class DeletingATestDeletesItsTraceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deletes_the_lanes_the_runs_the_files_and_the_superseded_revisions(): void
    {
        Queue::fake();
        $store = new LabTests;

        $first = $store->draft(new TestSpec('documents', 'First wording', 'brief', 'structural', 'semantic', kind: 'workbook'), 'overseer');
        // A revision, so the chain has something to walk back through.
        $second = $store->revise($first['id'], new TestSpec('documents', 'Second wording', 'brief', 'structural', 'semantic', kind: 'workbook'));
        $store->requestApproval($second['id']);
        $store->approve($second['id']);

        // A real control lane, run for real: it writes a real workbook to disk.
        $lanes = (new TestLanes)->replace($second['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $run = (new LabRuns)->runLane($lanes[0]['id']);
        (new RunLaneJob($run['lanes'][0]['id']))->handle();

        $report = (new LabRuns)->find($run['id'])['lanes'][0]['report'];
        $file = storage_path('app/lab-artifacts').DIRECTORY_SEPARATOR.$report['artifact_run'].DIRECTORY_SEPARATOR.$report['artifact'];
        $this->assertFileExists($file);

        $removed = $store->delete($second['id']);

        $this->assertSame(1, $removed['runs'], 'The run was not deleted.');
        $this->assertSame(1, $removed['files'], 'The document on disk was not deleted.');
        $this->assertSame(2, $removed['revisions'], 'The superseded revision was left behind.');

        $this->assertFileDoesNotExist($file, 'The test is gone but the document it produced is still on disk, referenced by nothing.');
        $this->assertSame(0, DB::table('lab_runs')->where('test_id', $second['id'])->count());
        $this->assertSame(0, DB::table('lab_lanes')->where('run_id', $run['id'])->count());
        $this->assertSame(0, DB::table('lab_lane_activities')->whereIn('lane_id', array_column($run['lanes'], 'id'))->count());
        $this->assertSame(0, DB::table('lab_test_lanes')->whereIn('test_id', [$first['id'], $second['id']])->count());
        $this->assertNull(DB::table('lab_tests')->find($first['id']), 'The superseded revision survived.');
        $this->assertNull(DB::table('lab_tests')->find($second['id']));
    }

    /**
     * A lane records what was installed when it ran.
     *
     * If this ever comes back empty, every historical verdict becomes
     * unattributable -- which is the one thing the history exists to prevent.
     */
    public function test_a_lane_records_the_versions_it_ran_against(): void
    {
        Queue::fake();
        $store = new LabTests;
        $test = $store->findBySlug('quarterly-revenue-workbook');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);

        $run = (new LabRuns)->runLane($lanes[0]['id']);
        (new RunLaneJob($run['lanes'][0]['id']))->handle();

        $stack = (new LabRuns)->find($run['id'])['lanes'][0]['stack'];

        $this->assertNotNull($stack, 'No stack was captured, so this verdict names no versions.');
        $this->assertSame('particle-academy/holy-sheet', $stack['writer']['name']);
        $this->assertNotNull($stack['writer']['version'], 'A lane that cannot name the package it tested.');
        $this->assertSame('reference', $stack['builder']);
    }

    /** The captured stack names the reader/viewer too, not only the writer. */
    public function test_the_stack_covers_the_whole_chain(): void
    {
        $stack = Stack::capture('workbook');

        // The lab has already produced a finding that belongs to the VIEWER --
        // the artifact carried "$"#,##0.00 while the viewer rendered
        // 1250000.5 -- so recording only the writer would misfile it.
        $this->assertArrayHasKey('viewer', $stack);
        $this->assertArrayHasKey('harness', $stack);
        $this->assertArrayHasKey('model', $stack);
        $this->assertSame('@particle-academy/fancy-sheets', $stack['viewer']['name']);
    }
}
