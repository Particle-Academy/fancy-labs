<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Docs\Artifacts;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Tests\TestCase;

/**
 * A documents lane's writer tools and its checker read ONE directory.
 *
 * The job binds its own `Artifacts` into the container before the build. Once,
 * the binding was the worker's scoped directory, so the tools wrote somewhere
 * the checker never looked and every build read as "no document was written".
 *
 * Asserted as the disagreement it was -- two resolutions of one directory --
 * from INSIDE a real lane run, rather than as a billable end-to-end build that
 * would pass for the wrong reason on any day the agent happened to write twice.
 */
final class DocumentRunSharesOneArtifactDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_tools_and_checker_resolve_the_same_artifact_directory(): void
    {
        Prism::fake([TextResponseFake::make()->withText('I did not write anything.')]);
        Queue::fake();

        $test = (new LabTests)->findBySlug('quarterly-revenue-workbook');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5']]);
        $run = (new LabRuns)->runLane($lanes[0]['id']);
        $laneId = $run['lanes'][0]['id'];

        // What the container hands the WRITER TOOLS, captured mid-run.
        $seenByTools = null;
        app()->resolving(Artifacts::class, function (Artifacts $a) use (&$seenByTools): void {
            $seenByTools = $a->directory();
        });

        (new RunLaneJob($laneId))->handle();

        $directory = app(Artifacts::class)->directory();

        $this->assertStringStartsWith("lane-{$laneId}-", basename($directory), 'The lane did not bind its own artifact directory.');

        if ($seenByTools !== null) {
            $this->assertSame($directory, $seenByTools, 'The writer tools resolved a directory the checker never reads.');
        }
    }
}
