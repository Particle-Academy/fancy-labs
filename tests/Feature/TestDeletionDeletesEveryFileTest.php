<?php

declare(strict_types=1);

use App\Lab\Lanes\LabRuns;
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
 * Deleting a test deletes every run it produced THROUGH RunDeletion (owner's
 * rule, 2026-11-13: deleting removes every file created), so a test's site
 * captures, kit run directories and saved sites go too, not only the documents
 * its documents lanes wrote. And it keeps a certificate's evidence: if any run
 * of the test (or of a revision it superseded) would be refused, the whole
 * test deletion is refused, nothing is removed, and the UI and
 * `lab:test-delete` both list why.
 */

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    $root = sys_get_temp_dir().'/flabs-test-deletion-'.bin2hex(random_bytes(4));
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

/** A settled website run of $testId with a capture, a kit run directory and a saved site. */
function settledSiteRun(int $testId): array
{
    $run = (new LabRuns)->adhoc($testId, [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
    $lane = $run['lanes'][0]['id'];
    $sessions = new SiteSessions;
    $state = $sessions->initialize($lane, ReferencePages::premium());
    $sessions->finish($lane, $state['revision']);
    app(SiteConfigs::class)->capture($lane);
    DB::table('lab_runs')->where('id', $run['id'])->update(['state' => 'done', 'finished_at' => now()]);
    DB::table('lab_lanes')->where('id', $lane)->update(['status' => 'clean', 'finished_at' => now()]);
    Storage::disk('local')->put('site-captures/lane-'.$lane.'/375.png', 'png');
    $kit = config('lab.kit_site.root').'/runs/lane-'.$lane;
    File::ensureDirectoryExists($kit);
    File::put($kit.'/inspect.log', 'log');

    return ['run' => $run['id'], 'lane' => $lane, 'paths' => [Storage::disk('local')->path('site-captures/lane-'.$lane), $kit]];
}

function certify(int $runId): void
{
    $dir = config('lab.certify.path').'/fancy-cms';
    File::ensureDirectoryExists($dir);
    File::put($dir.'/0.9.0.json', json_encode(['package' => 'fancy-cms', 'version' => '0.9.0', 'tests' => [['id' => 'x', 'run_id' => $runId, 'result' => 'pass']]]));
}

it('deletes every file the test\'s runs wrote, and audits each run', function (): void {
    $test = (new LabTests)->findBySlug('saas-landing-site');
    $a = settledSiteRun($test['id']);
    $b = settledSiteRun($test['id']);

    $this->artisan('lab:test-delete', ['id' => $test['id']])->assertExitCode(0);

    expect(DB::table('lab_tests')->find($test['id']))->toBeNull()
        ->and(DB::table('lab_runs')->whereIn('id', [$a['run'], $b['run']])->count())->toBe(0)
        ->and(DB::table('lab_site_configs')->whereIn('lane_id', [$a['lane'], $b['lane']])->count())->toBe(0)
        ->and(DB::table('site_pages')->whereIn('lane_id', [$a['lane'], $b['lane']])->count())->toBe(0);
    foreach ([...$a['paths'], ...$b['paths']] as $path) {
        expect(file_exists($path))->toBeFalse($path);
    }
    $audit = DB::table('lab_run_deletions')->orderBy('run_id')->get();
    expect($audit->pluck('run_id')->map('intval')->all())->toBe([$a['run'], $b['run']])
        ->and($audit->pluck('via')->unique()->values()->all())->toBe(['cli'])
        ->and(json_decode((string) $audit[0]->summary, true)['label'])->toContain('test #'.$test['id']);
});

it('refuses the whole test deletion when one run is certified, removes nothing, and says why in the UI and the CLI', function (): void {
    $test = (new LabTests)->findBySlug('saas-landing-site');
    $kept = settledSiteRun($test['id']);
    $certified = settledSiteRun($test['id']);
    certify($certified['run']);

    $this->artisan('lab:test-delete', ['id' => $test['id']])
        ->expectsOutputToContain('fancy-cms 0.9.0')
        ->assertExitCode(1);
    $ui = $this->deleteJson('/lab/tests/'.$test['id'])->assertStatus(409);

    expect($ui->json('refusals.0'))->toContain('Run '.$certified['run'])
        ->and($ui->json('refusals.0'))->toContain('fancy-cms 0.9.0')
        ->and(DB::table('lab_tests')->find($test['id']))->not->toBeNull()
        ->and(DB::table('lab_runs')->whereIn('id', [$kept['run'], $certified['run']])->count())->toBe(2)
        ->and(DB::table('lab_test_lanes')->where('test_id', $test['id'])->count())->toBeGreaterThan(0)
        ->and(DB::table('lab_run_deletions')->count())->toBe(0);
    foreach ([...$kept['paths'], ...$certified['paths']] as $path) {
        expect(is_dir($path))->toBeTrue($path);
    }
});

it('refuses a test with a run still running', function (): void {
    $test = (new LabTests)->findBySlug('saas-landing-site');
    $run = settledSiteRun($test['id']);
    DB::table('lab_runs')->where('id', $run['run'])->update(['state' => 'running']);

    $this->artisan('lab:test-delete', ['id' => $test['id']])->expectsOutputToContain('still running')->assertExitCode(1);
    expect($this->deleteJson('/lab/tests/'.$test['id'])->assertStatus(409)->json('refusals.0'))->toContain('still running')
        ->and(DB::table('lab_tests')->find($test['id']))->not->toBeNull();
});

it('lists a test deletion with --dry-run and removes nothing', function (): void {
    $test = (new LabTests)->findBySlug('saas-landing-site');
    $run = settledSiteRun($test['id']);

    $this->artisan('lab:test-delete', ['id' => $test['id'], '--dry-run' => true])
        ->expectsOutputToContain('run #'.$run['run'])
        ->assertExitCode(0);

    expect(DB::table('lab_tests')->find($test['id']))->not->toBeNull()
        ->and(DB::table('lab_runs')->find($run['run']))->not->toBeNull();
    foreach ($run['paths'] as $path) {
        expect(is_dir($path))->toBeTrue($path);
    }
});
