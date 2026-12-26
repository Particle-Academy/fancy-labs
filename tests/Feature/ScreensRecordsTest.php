<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Screens\ScreensBriefs;
use App\Lab\Screens\ScreensChecks;
use App\Lab\Screens\ScreensRunner;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ScreensRecordsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_check_has_a_stable_run_page_row_identity_and_name(): void
    {
        $steps = ScreensChecks::evaluate(ScreensBenchmarkTest::observed())['steps'];
        $this->assertSame(range(0, 25), array_column($steps, 'index'));
        $this->assertSame(ScreensChecks::STEPS, array_column($steps, 'call'));
        $this->assertSame(['lab'], array_values(array_unique(array_column($steps, 'by'))));
    }

    public function test_all_nested_screens_outputs_have_declared_read_only_artifact_types(): void
    {
        foreach (['screens-job.json', 'screens-result.json', 'driver.log', 'screens.png'] as $name) {
            $type = CliSurfaces::classify('kit-run', 'screens-0123456789ab/'.$name);
            $this->assertNotNull($type, $name);
            $this->assertSame($name === 'screens.png' ? 'screenshot' : 'screens', $type['type']);
        }
        $this->assertContains('app/Lab/Screens', CliSurfaces::WRITERS);
        $this->assertContains('lanes/screens', CliSurfaces::WRITERS);
    }

    public function test_the_run_artifact_endpoint_keeps_screens_checks_and_files_visible(): void
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug(ScreensBriefs::SLUG);
        (new LabTests)->approveAsAgent($row['id'], 'agent:unit-records', 'Private SQLite fixture only.');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference',
            'reference' => ScreensRunner::REFERENCE]], reviewPolicy: 'checks');
        $laneId = $run['lanes'][0]['id'];
        $steps = ScreensChecks::evaluate(ScreensBenchmarkTest::observed())['steps'];
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode(['kind' => 'screens', 'steps' => $steps])]);
        $root = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::ensureDirectoryExists($root.'/screens-unit');
        File::put($root.'/screens-unit/screens-result.json', '{}');
        try {
            $this->getJson('/lab/lanes/'.$laneId.'/artifacts')->assertOk()
                ->assertJsonPath('kind', 'screens')->assertJsonCount(26, 'steps')
                ->assertJsonPath('steps.2.call', 'mount-store')
                ->assertJsonPath('files.0.path', 'screens-unit/screens-result.json');
            $this->assertSame([], KitRunArtifacts::dir($laneId)->listing()['unclassified']);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
