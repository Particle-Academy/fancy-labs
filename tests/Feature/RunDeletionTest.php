<?php

declare(strict_types=1);

use App\Lab\Certify\PythonCoverageCorrections;
use App\Lab\Gc\LabGc;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\RunDeletion;
use App\Lab\Lanes\RunNotDeletable;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteConfigs;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
 * Deleting a lab run (owner, 2026-11-13): `lab:run-delete <id>...` and the run
 * room's "Delete run" do the same thing through App\Lab\Lanes\RunDeletion. The
 * run's rows go, and every file THAT run wrote goes with them: site captures,
 * the kit/sidecar/passkeys run directory, a documents lane's artifact
 * directory, judging point artifacts, the saved site configuration. Nothing
 * another run still points at is touched. A running run, and a run a signed lab
 * certificate cites, are refused, in words, by both. Every delete is audited.
 */

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    $root = sys_get_temp_dir().'/flabs-run-deletion-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($root);
    $this->root = $root;
    $this->app->useStoragePath($root);
    config([
        'filesystems.disks.local.root' => $root.'/app/private',
        'lab.kit_site.root' => $root.'/app/kit-site',
        'judging.artifacts_root' => $root.'/app/judging',
        'lab.certify.path' => $root.'/certificates',
    ]);
    Storage::forgetDisk('local');
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

/**
 * A settled sites run with one finished lane and a file of every kind a run
 * can write, all under the test's own storage root.
 *
 * @return array{run:int, lane:int, files:list<string>}
 */
function deletableRun(string $artifact = ''): array
{
    $test = (new LabTests)->findBySlug('saas-landing-site');
    $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
    $runId = $run['id'];
    $lane = $run['lanes'][0]['id'];

    $sessions = new SiteSessions;
    $state = $sessions->initialize($lane, ReferencePages::premium());
    $sessions->finish($lane, $state['revision']);
    app(SiteConfigs::class)->capture($lane);

    $artifact = $artifact !== '' ? $artifact : 'lane-'.$lane.'-'.bin2hex(random_bytes(3));
    DB::table('lab_runs')->where('id', $runId)->update(['state' => 'done', 'finished_at' => now()]);
    DB::table('lab_lanes')->where('id', $lane)->update(['status' => 'clean', 'finished_at' => now(),
        'report' => json_encode(['artifact_run' => $artifact, 'captures' => []])]);

    Storage::disk('local')->put('site-captures/lane-'.$lane.'/375.png', 'png-bytes');
    Storage::disk('local')->put('site-captures/lane-'.$lane.'/1280.png', 'png-bytes');
    $kit = config('lab.kit_site.root').'/runs/lane-'.$lane;
    File::ensureDirectoryExists($kit.'/screenshots');
    File::put($kit.'/screenshots/home-375.png', 'png');
    File::put($kit.'/inspect.log', 'log');
    File::put($kit.'/site.json', '{}');
    $docs = storage_path('app/lab-artifacts/'.$artifact);
    File::ensureDirectoryExists($docs.'/rendered');
    File::put($docs.'/workbook-0.xlsx', 'xlsx');
    File::put($docs.'/rendered/workbook-0.pdf', 'pdf');
    $point = config('judging.artifacts_root').'/points/saas/lane-'.$lane.'-r0-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($point.'/captures');
    File::put($point.'/gates.json', '{}');
    File::put($point.'/captures/axe.json', '{}');
    $pointId = DB::table('judging_points')->insertGetId([
        'subject_kind' => 'lane', 'lane_id' => $lane, 'round' => 0, 'brief_slug' => 'saas', 'artifact_dir' => $point,
        'artifact_hashes' => '{}', 'gates' => '{}', 'items' => '[]', 'measures' => '{}', 'site_digest' => str_repeat('a', 64),
    ]);
    $passId = DB::table('judging_passes')->insertGetId(['point_id' => $pointId, 'purpose' => 'score', 'gateway' => 'fake',
        'judges' => '[]', 'variants' => '[]', 'repeats' => 1, 'checklist_digest' => str_repeat('b', 64)]);
    DB::table('judging_results')->insert(['pass_id' => $passId, 'point_id' => $pointId, 'target_round' => 0, 'criteria' => '{}',
        'items' => '[]', 'gates_pass' => true, 'verdict' => 'DONE', 'params' => '{}']);

    DB::table('charlotte_sessions')->insert(['id' => $sid = strtoupper(substr(bin2hex(random_bytes(13)), 0, 26)), 'tenant_key' => 'flabs',
        'page_key' => 'lane-'.$lane, 'participant_type' => 'user', 'participant_id' => '1', 'autonomy' => 'full', 'provider' => 'anthropic',
        'model' => 'claude-sonnet-5-5', 'brief_json' => '{}', 'guide_hash' => 'x', 'guide_json' => '{}', 'status' => 'idle',
        'created_at' => now(), 'updated_at' => now()]);
    DB::table('charlotte_events')->insert(['session_id' => $sid, 'seq' => 1, 'event_id' => substr(bin2hex(random_bytes(13)), 0, 26),
        'type' => 'run.started', 'actor_kind' => 'agent', 'actor_id' => 'charlotte', 'data_json' => '{}', 'at' => now()->toIso8601String()]);
    DB::table('site_pages')->where('lane_id', $lane)->update(['charlotte_session_id' => $sid]);
    $thread = DB::table('harness_threads')->insertGetId(['scope' => 'charlotte:'.$sid, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('harness_threads')->insert(['scope' => 'charlotte:'.$sid.'::sub::critic', 'parent_thread_id' => $thread, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('spend_ledger')->insert(['session' => 'sites-run:'.$runId, 'purpose' => 'site_build', 'model' => 'claude-sonnet-5-5',
        'subject' => 'lane-'.$lane, 'usage' => '{}', 'cost_usd' => 0.125]);

    return ['run' => $runId, 'lane' => $lane, 'sid' => $sid, 'artifact' => $artifact, 'files' => [
        Storage::disk('local')->path('site-captures/lane-'.$lane), $kit, $docs, $point,
    ]];
}

function runRows(int $runId, int $laneId, string $sid): array
{
    return [
        'lab_runs' => DB::table('lab_runs')->where('id', $runId)->count(),
        'lab_lanes' => DB::table('lab_lanes')->where('run_id', $runId)->count(),
        'lab_lane_activities' => DB::table('lab_lane_activities')->where('lane_id', $laneId)->count(),
        'site_pages' => DB::table('site_pages')->where('lane_id', $laneId)->count(),
        'site_page_events' => DB::table('site_page_events')->where('lane_id', $laneId)->count(),
        'lab_site_configs' => DB::table('lab_site_configs')->where('run_id', $runId)->count(),
        'judging_points' => DB::table('judging_points')->where('lane_id', $laneId)->count(),
        'judging_results' => DB::table('judging_results')->whereIn('point_id', DB::table('judging_points')->where('lane_id', $laneId)->pluck('id'))->count(),
        'charlotte_sessions' => DB::table('charlotte_sessions')->where('id', $sid)->count(),
        'charlotte_events' => DB::table('charlotte_events')->where('session_id', $sid)->count(),
        'harness_threads' => DB::table('harness_threads')->where('scope', 'like', 'charlotte:'.$sid.'%')->count(),
        'spend_ledger' => DB::table('spend_ledger')->where('session', 'sites-run:'.$runId)->count(),
    ];
}

it('deletes the run, its rows and every file it wrote, and leaves another run alone', function (): void {
    $doomed = deletableRun();
    $kept = deletableRun();
    $before = runRows($kept['run'], $kept['lane'], $kept['sid']);

    $this->artisan('lab:run-delete', ['runs' => [$doomed['run']]])->assertExitCode(0);

    expect(array_filter(runRows($doomed['run'], $doomed['lane'], $doomed['sid'])))->toBe([]);
    foreach ($doomed['files'] as $path) {
        expect(file_exists($path))->toBeFalse($path);
    }
    expect(runRows($kept['run'], $kept['lane'], $kept['sid']))->toBe($before);
    foreach ($kept['files'] as $path) {
        expect(is_dir($path))->toBeTrue($path);
    }
    // The shared roots stay.
    expect(is_dir(config('lab.kit_site.root').'/runs'))->toBeTrue()
        ->and(is_dir(storage_path('app/lab-artifacts')))->toBeTrue();

    $audit = DB::table('lab_run_deletions')->where('run_id', $doomed['run'])->first();
    $summary = json_decode((string) $audit->summary, true);
    expect($audit->via)->toBe('cli')
        ->and($summary['rows']['lab_lanes'])->toBe(1)
        ->and($summary['rows']['lab_site_configs'])->toBe(1)
        ->and($summary['files'])->toBeGreaterThanOrEqual(9)
        ->and($summary['spend_usd'])->toBe(0.125);
});

it('lists what it would remove with --dry-run and removes nothing', function (): void {
    $run = deletableRun();
    $before = runRows($run['run'], $run['lane'], $run['sid']);

    $this->artisan('lab:run-delete', ['runs' => [$run['run']], '--dry-run' => true])
        // Each line is matched once, by the first expectation it contains.
        ->expectsOutputToContain($run['artifact'])
        ->expectsOutputToContain('site-captures')
        ->expectsOutputToContain('kit, sidecar or passkeys run directory')
        ->expectsOutputToContain('judging point artifacts')
        ->assertExitCode(0);

    expect(runRows($run['run'], $run['lane'], $run['sid']))->toBe($before)
        ->and(DB::table('lab_run_deletions')->count())->toBe(0);
    foreach ($run['files'] as $path) {
        expect(is_dir($path))->toBeTrue($path);
    }
});

it('keeps an artifact directory another run still points at', function (): void {
    $a = deletableRun();
    $b = deletableRun($a['artifact']);

    $plan = app(RunDeletion::class)->plan($a['run']);
    expect(collect($plan['shared'])->pluck('path')->implode(' '))->toContain($a['artifact']);

    $this->artisan('lab:run-delete', ['runs' => [$a['run']]])->assertExitCode(0);

    expect(is_dir(storage_path('app/lab-artifacts/'.$a['artifact'])))->toBeTrue();
});

it('refuses a running run, in the CLI and the run room alike, and changes nothing', function (): void {
    $run = deletableRun();
    DB::table('lab_runs')->where('id', $run['run'])->update(['state' => 'running']);
    DB::table('lab_lanes')->where('id', $run['lane'])->update(['status' => 'running']);
    $before = runRows($run['run'], $run['lane'], $run['sid']);

    $this->artisan('lab:run-delete', ['runs' => [$run['run']]])->expectsOutputToContain('still running')->assertExitCode(1);
    $ui = $this->deleteJson('/lab/runs/'.$run['run'])->assertStatus(409);

    expect($ui->json('refusals.0'))->toContain('still running')
        ->and($this->getJson('/lab/runs/'.$run['run'].'/deletion')->assertOk()->json('refusals.0'))->toContain('still running')
        ->and(runRows($run['run'], $run['lane'], $run['sid']))->toBe($before)
        ->and(DB::table('lab_run_deletions')->count())->toBe(0);
    foreach ($run['files'] as $path) {
        expect(is_dir($path))->toBeTrue($path);
    }
});

it('refuses a run a signed lab certificate cites, naming the certificate, and keeps its evidence', function (): void {
    $run = deletableRun();
    $dir = config('lab.certify.path').'/fancy-cms';
    File::ensureDirectoryExists($dir);
    File::put($dir.'/0.9.0.json', json_encode(['v' => 1, 'package' => 'fancy-cms', 'version' => '0.9.0',
        'tests' => [['id' => 'saas-landing-site', 'run_id' => $run['run'], 'result' => 'pass']], 'signature' => 'sig']));
    $before = runRows($run['run'], $run['lane'], $run['sid']);

    $this->artisan('lab:run-delete', ['runs' => [$run['run']]])->expectsOutputToContain('fancy-cms 0.9.0')->assertExitCode(1);
    $ui = $this->deleteJson('/lab/runs/'.$run['run'])->assertStatus(409);

    expect($ui->json('refusals.0'))->toContain('fancy-cms 0.9.0')
        ->and(runRows($run['run'], $run['lane'], $run['sid']))->toBe($before);
    foreach ($run['files'] as $path) {
        expect(is_dir($path))->toBeTrue($path);
    }
});

it('keeps a run that a reviewed coverage correction names, in a delete and in the storage sweep', function (): void {
    ['run' => $run, 'files' => $files] = deletableRun();
    config([
        'local_deployment.data.python_coverage.records' => [
            ['id' => 'python-setup-fixture', 'run_id' => $run, 'digest' => DB::table('lab_runs')->where('id', $run)->value('digest')],
        ],
        'lab.gc.keep_latest_runs' => 0,
        'lab.gc.run_retention_days' => 30,
    ]);
    DB::table('lab_runs')->where('id', $run)->update(['finished_at' => now()->subDays(60), 'created_at' => now()->subDays(60)]);

    $refusals = (new RunDeletion)->plan($run)['refusals'];
    expect($refusals)->toHaveCount(1)->and($refusals[0])->toContain('python-setup-fixture');

    $plan = app(LabGc::class)->plan(usage: false);
    expect(array_column($plan['remove'], 'run_id'))->not->toContain($run)
        ->and(array_column($plan['keep'], 'run_id'))->toContain($run);

    expect(fn () => (new RunDeletion)->delete($run, 'gc'))->toThrow(RunNotDeletable::class)
        ->and(DB::table('lab_runs')->where('id', $run)->exists())->toBeTrue();
    foreach ($files as $file) {
        expect(file_exists($file))->toBeTrue();
    }
});

it('names the runs of the public correction packet, and only for the run that was reviewed', function (): void {
    config(['local_deployment.data.python_coverage.records' => []]);
    $item = json_decode((string) file_get_contents(base_path('docs/coverage/python-setup-2026-11-20.json')), true)['items'][2];

    expect(PythonCoverageCorrections::citing((object) ['id' => $item['run_id'], 'digest' => $item['digest']]))->toBe([$item['id']])
        ->and(PythonCoverageCorrections::citing((object) ['id' => $item['run_id'], 'digest' => 'another']))->toBe([]);
});

it('refuses a run whose scoring point a judging calibration cites', function (): void {
    $run = deletableRun();
    $point = DB::table('judging_points')->where('lane_id', $run['lane'])->value('id');
    DB::table('judging_calibrations')->insert(['judges' => '[]', 'reference_panel' => '[]', 'variants' => '[]', 'repeats' => 1,
        'point_ids' => json_encode([$point]), 'gateway' => 'fake', 'thresholds' => '{}']);

    expect(app(RunDeletion::class)->plan($run['run'])['refusals'][0])->toContain('calibration');
    $this->artisan('lab:run-delete', ['runs' => [$run['run']]])->assertExitCode(1);
});

it('refuses a judged run: the judging record is append-only', function (): void {
    $run = deletableRun();
    DB::table('judging_change_requests')->insert(['lane_id' => $run['lane'], 'round' => 1, 'tester_kind' => 'human', 'tester' => 'owner',
        'text' => 'Bigger hero.', 'text_sha256' => hash('sha256', 'Bigger hero.'), 'items' => '[]']);
    $before = runRows($run['run'], $run['lane'], $run['sid']);

    $this->artisan('lab:run-delete', ['runs' => [$run['run']]])->expectsOutputToContain('append-only')->assertExitCode(1);
    expect($this->deleteJson('/lab/runs/'.$run['run'])->assertStatus(409)->json('refusals.0'))->toContain('1 tester change request')
        ->and(runRows($run['run'], $run['lane'], $run['sid']))->toBe($before);
});

it('does the same from the run room, audited as the UI', function (): void {
    $cli = deletableRun();
    $ui = deletableRun();

    $planned = $this->getJson('/lab/runs/'.$ui['run'].'/deletion')->assertOk();
    expect($planned->json('refusals'))->toBe([])
        ->and(collect($planned->json('paths'))->pluck('path')->implode(' '))->toContain('lane-'.$ui['lane']);

    $this->artisan('lab:run-delete', ['runs' => [$cli['run']]])->assertExitCode(0);
    $answer = $this->deleteJson('/lab/runs/'.$ui['run'])->assertOk();

    expect($answer->json('deleted.run_id'))->toBe($ui['run'])
        ->and($answer->json('redirect'))->toStartWith('/tests/')
        ->and(array_filter(runRows($ui['run'], $ui['lane'], $ui['sid'])))->toBe([]);
    foreach ($ui['files'] as $path) {
        expect(file_exists($path))->toBeFalse($path);
    }
    $audits = DB::table('lab_run_deletions')->orderBy('id')->get();
    expect($audits->pluck('via')->all())->toBe(['cli', 'ui']);
    $cliSummary = json_decode((string) $audits[0]->summary, true);
    $uiSummary = json_decode((string) $audits[1]->summary, true);
    expect(array_keys($uiSummary['rows']))->toBe(array_keys($cliSummary['rows']))
        ->and($uiSummary['rows'])->toBe($cliSummary['rows'])
        ->and($uiSummary['files'])->toBe($cliSummary['files']);

    $this->get('/records/deletions')->assertOk()->assertSee('run #'.$ui['run'], false);
});

it('answers an unknown run with 404 and a failing exit code', function (): void {
    $this->artisan('lab:run-delete', ['runs' => [999999]])->assertExitCode(1);
    $this->deleteJson('/lab/runs/999999')->assertNotFound();
});
