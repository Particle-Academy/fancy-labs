<?php

declare(strict_types=1);

use App\Lab\Attention\OwnerAttention;
use App\Lab\Gc\DiskSpace;
use App\Lab\Gc\LabGc;
use App\Lab\Gc\SafePaths;
use App\Lab\Gc\StorageAttention;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/*
 * The lab's garbage collection (owner, 2026-11-15, after the C: drive filled
 * to 0 bytes): `lab:gc`, scheduled daily, with a dry run, a disk guard and a
 * page (Records > Storage).
 *
 * Kept, never deleted: a run a lab certificate cites, a run still queued or
 * running, a run a calibration or the judging record holds, and the latest N
 * runs of every test. Build caches go when unused for X days and they are not
 * the current one; temp goes after a day; old runs go through RunDeletion.
 * Nothing outside the lab's own storage is touched, and no link is followed.
 *
 * Every test here runs against its OWN storage root. LabGc refuses to sweep the
 * real lab storage under the test environment, which is what makes that safe.
 */

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    $root = str_replace('\\', '/', sys_get_temp_dir()).'/flabs-gc-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($root.'/app');
    $this->root = $root;
    $this->outside = str_replace('\\', '/', sys_get_temp_dir()).'/flabs-gc-outside-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->outside);
    File::put($this->outside.'/precious.txt', 'not the lab\'s');
    $this->app->useStoragePath($root);
    config([
        'filesystems.disks.local.root' => $root.'/app/private',
        'lab.kit_site.root' => $root.'/app/kit-site',
        'lab.sidecar.root' => $root.'/app/sidecar',
        'lab.passkeys.root' => $root.'/app/passkeys',
        'lab.cowork.root' => $root.'/app/cowork',
        'lab.agent_chat.root' => $root.'/app/agent-chat',
        'lab.cli.root' => $root.'/app/cli',
        'lab.fun_lab.root' => $root.'/app/fun-lab',
        'lab.sign.root' => $root.'/app/sign',
        'lab.template.root' => $root.'/app/template',
        'lab.pixel.root' => $root.'/app/pixel',
        'lab.map.root' => $root.'/app/map',
        'lab.http_guard.root' => $root.'/app/http-guard',
        'lab.git_adapter.root' => $root.'/app/git-adapter',
        'lab.laravel_jobs.root' => $root.'/app/laravel-jobs',
        'lab.connector_forward.root' => $root.'/app/connector-forward',
        'lab.language_twins.root' => $root.'/app/language-twins',
        'lab.lanes.python_venv' => $root.'/app/lanes/python-venv',
        'lab.cowork.sockets.commit' => str_repeat('c', 40),
        'lab.certify.path' => $root.'/lab-certificates',
        'lab.certify.candidates' => $root.'/app/lab-candidates.json',
        'judging.artifacts_root' => $root.'/app/judging',
        'lab.gc.keep_latest_runs' => 2,
        'lab.gc.run_retention_days' => 30,
        'lab.gc.cache_idle_days' => 7,
        'lab.gc.temp_age_hours' => 24,
        'lab.gc.guard_free_gb' => 20,
    ]);
    Storage::forgetDisk('local');
});

afterEach(function (): void {
    // Through SafePaths, which removes a junction without following it
    // (File::deleteDirectory cannot remove one on Windows).
    (new SafePaths(dirname($this->root)))->delete($this->root);
    File::deleteDirectory($this->outside);
});

/** Write a file of $bytes and age it (and its parents up to the storage root) by $days. */
function gcFile(string $path, int $bytes = 10, float $days = 0): string
{
    File::ensureDirectoryExists(dirname($path));
    File::put($path, str_repeat('x', $bytes));
    gcAge($path, $days);
    // Its directories too, as they would be had the file been written then.
    $t = time() - (int) round($days * 86400);
    $root = str_replace('\\', '/', storage_path());
    for ($dir = str_replace('\\', '/', dirname($path)); strlen($dir) > strlen($root) && str_starts_with($dir, $root); $dir = dirname($dir)) {
        touch($dir, $t);
    }

    return $path;
}

/** Age a file or directory (recursively) by $days. */
function gcAge(string $path, float $days): void
{
    $t = time() - (int) round($days * 86400);
    if (is_dir($path)) {
        foreach (File::allFiles($path, true) as $f) {
            touch($f->getPathname(), $t);
        }
        foreach (File::directories($path) as $d) {
            gcAge($d, $days);
        }
    }
    touch($path, $t);
}

/** A finished run of $testId created $days ago, with one lane and a kit run directory. */
function gcRun(int $testId, float $days, string $state = 'done'): array
{
    $at = now()->subSeconds((int) round($days * 86400));
    $run = DB::table('lab_runs')->insertGetId(['test_id' => $testId, 'lab' => 'documents', 'digest' => str_repeat('a', 64), 'lane_order' => '[]',
        'state' => $state, 'mode' => 'queue', 'started_at' => $at, 'finished_at' => $state === 'running' ? null : $at, 'created_at' => $at, 'updated_at' => $at]);
    $lane = DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'position' => 0, 'runtime' => 'php', 'status' => $state === 'running' ? 'running' : 'clean',
        'created_at' => $at, 'updated_at' => $at]);
    $dir = config('lab.kit_site.root').'/runs/lane-'.$lane;
    gcFile($dir.'/site.json', 100, $days);

    return ['run' => $run, 'lane' => $lane, 'dir' => $dir];
}

function gcTestIds(int $n): array
{
    return DB::table('lab_tests')->orderBy('id')->limit($n)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
}

/** Make a directory link at $link pointing at $target: a symlink, or a junction where symlinks need privileges. */
function gcLink(string $target, string $link): bool
{
    File::ensureDirectoryExists(dirname($link));
    if (@symlink($target, $link)) {
        return true;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        exec('cmd /c mklink /J "'.str_replace('/', '\\', $link).'" "'.str_replace('/', '\\', $target).'"', $out, $code);

        return $code === 0 && is_dir($link);
    }

    return false;
}

function gcFake(float $freeGb): void
{
    app()->instance(DiskSpace::class, new class($freeGb) extends DiskSpace
    {
        public function __construct(private float $gb) {}

        public function free(string $path): ?float
        {
            return $this->gb * 1024 ** 3;
        }

        public function total(string $path): ?float
        {
            return 1000.0 * 1024 ** 3;
        }
    });
}

it('refuses to sweep the real lab storage from a test', function (): void {
    $this->app->useStoragePath(base_path('storage'));

    expect(fn () => app(LabGc::class)->plan())->toThrow(RuntimeException::class, 'real lab storage');
});

it('reports what a sweep would free with --dry-run, and removes nothing', function (): void {
    $sockets = config('lab.cowork.root').'/sockets';
    $old = gcFile($sockets.'/'.str_repeat('a', 40).'/node_modules/x/index.js', 1000, 10);
    $tmp = gcFile(storage_path('app/lanes/tmp/abc.out'), 50, 3);

    $this->artisan('lab:gc', ['--dry-run' => true])
        ->expectsOutputToContain('would free')
        ->assertExitCode(0);

    expect(is_file($old))->toBeTrue()->and(is_file($tmp))->toBeTrue();
    $report = DB::table('lab_gc_sweeps')->latest('id')->first();
    expect($report->mode)->toBe('dry-run')
        ->and((int) $report->freed_bytes)->toBe(0);
    $plan = json_decode((string) $report->report, true);
    expect(array_sum(array_column($plan['remove'], 'bytes')))->toBe(1050);
});

it('removes idle build caches and keeps the current, the recent and the installed ones', function (): void {
    $sockets = config('lab.cowork.root').'/sockets';
    $idle = $sockets.'/'.str_repeat('a', 40);
    gcFile($idle.'/dist/cli.js', 500, 10);
    $recent = $sockets.'/'.str_repeat('b', 40);
    gcFile($recent.'/dist/cli.js', 500, 2);
    $current = $sockets.'/'.str_repeat('c', 40);
    gcFile($current.'/dist/cli.js', 500, 60);

    $kit = config('lab.kit_site.root');
    $installed = gcFile($kit.'/candidates/particle-academy-react-fancy-6.25.0.tgz', 300, 30);
    $stale = gcFile($kit.'/candidates/particle-academy-react-fancy-6.22.0.tgz', 300, 30);
    $kept = gcFile($kit.'/candidates/composer/fancy-cms-aaaaaaaaaaaa/composer.json', 30, 30);
    $gone = gcFile($kit.'/candidates/composer/fancy-cms-bbbbbbbbbbbb/composer.json', 30, 30);
    File::put($kit.'/candidates.json', json_encode([
        'react-fancy' => ['name' => '@particle-academy/react-fancy', 'tarball' => $installed],
    ]));
    // The lab lanes' candidates (lab-candidates.json) name the composer tree.
    File::put(config('lab.certify.candidates'), json_encode(['fancy-cms' => ['path' => str_replace('/', '\\', dirname($kept))]]));

    // Two goldens: the newer is the one being served, the older idle.
    gcFile($kit.'/golden/aaaaaaaaaaaa/.kit-host.json', 40, 20);
    gcFile($kit.'/golden/bbbbbbbbbbbb/.kit-host.json', 40, 9);

    $this->artisan('lab:gc')->assertExitCode(0);

    expect(is_dir($idle))->toBeFalse()
        ->and(is_dir($recent))->toBeTrue()
        ->and(is_dir($current))->toBeTrue()
        ->and(is_file($installed))->toBeTrue()
        ->and(is_file($stale))->toBeFalse()
        ->and(is_file($kept))->toBeTrue()
        ->and(is_dir(dirname($gone)))->toBeFalse()
        ->and(is_dir($kit.'/golden/aaaaaaaaaaaa'))->toBeFalse()
        ->and(is_dir($kit.'/golden/bbbbbbbbbbbb'))->toBeTrue();
});

it('keeps every candidate when a candidate record cannot be read, and says so', function (): void {
    $kit = config('lab.kit_site.root');
    $tgz = gcFile($kit.'/candidates/particle-academy-react-fancy-6.22.0.tgz', 300, 30);
    File::put($kit.'/candidates.json', '{not json');

    $this->artisan('lab:gc')->expectsOutputToContain('candidates.json')->assertExitCode(1);

    expect(is_file($tgz))->toBeTrue();
});

it('collects idle job-board peer fixtures while retaining the newest build', function (): void {
    $root = config('lab.laravel_jobs.root').'/fixture';
    $old = gcFile($root.'/old/runtime/node_modules/example/index.js', 50, 30);
    $current = gcFile($root.'/current/runtime/node_modules/example/index.js', 60, 0);
    $this->artisan('lab:gc')->assertExitCode(0);
    expect(is_file($old))->toBeFalse()->and(is_file($current))->toBeTrue();
});

it('keeps the previous candidate artifacts referenced by nested restore history', function (): void {
    $root = config('lab.passkeys.root').'/candidates';
    $previous = gcFile($root.'/install-old/composer/old/source.php', 70, 30);
    $current = gcFile($root.'/install-current/current.tgz', 90, 30);
    File::put(config('lab.certify.candidates'), json_encode(['fixture' => [
        'tarball' => $current, 'restore' => ['version' => 1, 'previous' => ['path' => dirname($previous)]],
    ]]));

    $this->artisan('lab:gc')->assertExitCode(0);
    expect(is_file($previous))->toBeTrue()->and(is_file($current))->toBeTrue();
});

dataset('fixture candidate roots', ['sidecar', 'passkeys', 'cowork', 'agent_chat', 'cli', 'fun_lab', 'sign', 'template', 'pixel', 'map', 'http_guard', 'git_adapter', 'connector_forward']);

it('collects old document Python environments but preserves complete nested predecessors and fresh installs', function (): void {
    $root = config('lab.lanes.python_venv').'-candidates';
    $orphan = gcFile($root.'/install-orphan/venv/Lib/site-packages/workbook.py', 51, 30);
    $fresh = gcFile($root.'/install-fresh/venv/pyvenv.cfg', 52, 0);
    $current = gcFile($root.'/install-current/venv/Lib/site-packages/workbook.py', 53, 30);
    $previous = gcFile($root.'/install-previous/venv/Lib/site-packages/workbook.py', 54, 30);
    $dependency = gcFile($root.'/install-previous/venv/Lib/site-packages/framework.pyc', 55, 30);
    File::put(config('lab.certify.candidates'), json_encode(['holy-sheet-py' => [
        'path' => $root.'/install-current', 'restore' => [
            'previous' => ['path' => dirname($previous)],
            'shared_python' => ['path' => config('lab.lanes.python_venv'), 'sha256' => str_repeat('a', 64)],
        ],
    ]]));

    $this->artisan('lab:gc')->assertExitCode(0);
    expect(is_file($orphan))->toBeFalse()
        ->and(is_file($fresh))->toBeTrue()
        ->and(file_get_contents($current))->toBe(str_repeat('x', 53))
        ->and(file_get_contents($previous))->toBe(str_repeat('x', 54))
        ->and(file_get_contents($dependency))->toBe(str_repeat('x', 55));
});

it('collects old unreferenced environments in every fixture candidate root but keeps fresh stages', function (string $key): void {
    $root = config('lab.'.$key.'.root').'/candidates';
    $old = gcFile($root.'/install-old/venv/Lib/site-packages/fixture.py', 51, 30);
    $fresh = gcFile($root.'/install-fresh/runtime/node_modules/fixture/index.js', 52, 0);

    $this->artisan('lab:gc')->assertExitCode(0);

    expect(is_file($old))->toBeFalse($key.' orphan should be collected')
        ->and(is_file($fresh))->toBeTrue('a fresh installation is not idle');
})->with('fixture candidate roots');

it('retains complete live and deeply nested restore environments in every fixture candidate root', function (string $key): void {
    $root = config('lab.'.$key.'.root').'/candidates';
    $current = gcFile($root.'/install-current/runtime/node_modules/fixture/index.js', 61, 30);
    $previous = gcFile($root.'/install-previous/venv/Lib/site-packages/fixture.py', 62, 30);
    $deep = gcFile($root.'/install-deep/previous.tgz', 63, 30);
    $sibling = gcFile($root.'/install-previous/venv/Lib/site-packages/dependency.py', 64, 30);
    $orphan = gcFile($root.'/install-orphan/runtime/node_modules/fixture/index.js', 65, 30);
    File::put(config('lab.certify.candidates'), json_encode(['fixture' => [
        'path' => $root.'/install-current', 'kind' => 'isolated-npm', 'restore' => ['version' => 1, 'previous' => [
            'path' => str_replace('/', '\\', dirname($previous)), 'kind' => 'isolated-python', 'restore' => ['version' => 1, 'previous' => ['tarball' => $deep]],
        ]],
    ]]));

    $this->artisan('lab:gc')->assertExitCode(0);

    expect(is_file($orphan))->toBeFalse($key.' orphan should be collected')
        ->and(file_get_contents($current))->toBe(str_repeat('x', 61))
        ->and(file_get_contents($previous))->toBe(str_repeat('x', 62))
        ->and(file_get_contents($sibling))->toBe(str_repeat('x', 64), 'retain the entire environment, including dependencies')
        ->and(file_get_contents($deep))->toBe(str_repeat('x', 63));
})->with('fixture candidate roots');

it('keeps candidates in every fixture root when the global candidate ledger is unreadable', function (): void {
    $files = [];
    foreach (['cli', 'fun_lab', 'http_guard', 'sign', 'template', 'pixel', 'git_adapter', 'connector_forward'] as $key) {
        $files[] = gcFile(config('lab.'.$key.'.root').'/candidates/install-old/source.bin', 71, 30);
    }
    File::put(config('lab.certify.candidates'), '{broken');

    $this->artisan('lab:gc')->assertExitCode(1);

    foreach ($files as $file) {
        expect(is_file($file))->toBeTrue();
    }
});

it('refuses an expanded fixture candidate root outside owned storage', function (): void {
    config(['lab.cli.root' => $this->outside.'/cli']);
    $file = gcFile($this->outside.'/cli/candidates/install-old/source.bin', 81, 30);

    $plan = app(LabGc::class)->plan(false, false);
    $kept = array_values(array_filter($plan['keep'], static fn (array $item): bool => $item['path'] === dirname($file)));
    expect($kept)->toHaveCount(1)
        ->and($kept[0]['why'])->toContain('Refused:')->toContain('outside');
    $this->artisan('lab:gc')->assertExitCode(0);

    expect(file_get_contents($file))->toBe(str_repeat('x', 81));
});

it('reports CLI and template candidate bytes as build caches', function (): void {
    gcFile(config('lab.cli.root').'/candidates/stage/cli.tgz', 91, 30);
    gcFile(config('lab.template.root').'/candidates/stage/template.tgz', 92, 30);

    $plan = app(LabGc::class)->plan();
    $bytes = array_column($plan['usage'], 'bytes', 'category');

    expect($bytes['Build caches'])->toBe(183);
});

it('removes orphaned temp older than a day, and keeps fresh temp and a build in progress', function (): void {
    $kit = config('lab.kit_site.root');
    $orphan = $kit.'/golden/aaaaaaaaaaaa.building';
    gcFile($orphan.'/package.json', 200, 3);
    $fresh = $kit.'/golden/bbbbbbbbbbbb.building';
    gcFile($fresh.'/package.json', 200, 0.1);
    $hostOrphan = config('lab.sidecar.root').'/hosts/cccccccccccc.building';
    gcFile($hostOrphan.'/composer.json', 200, 3);

    $oldTmp = gcFile(storage_path('app/lanes/tmp/old.err'), 20, 2);
    $newTmp = gcFile(storage_path('app/lanes/tmp/new.err'), 20, 0.1);
    $testScratch = storage_path('framework/testing/lab-0a1b2c3d');
    gcFile($testScratch.'/report.json', 20, 2);
    $named = storage_path('framework/testing/lab-menu');
    gcFile($named.'/shot.png', 20, 9);

    $oldGit = config('lab.language_twins.root').'/workspace/abc';
    chmod(gcFile($oldGit.'/repo/.git/objects/aa/bb', 20, 2), 0444); // as git writes it
    $newGit = config('lab.language_twins.root').'/workspace/def';
    gcFile($newGit.'/repo/README.md', 20, 0.1);

    // A build holds the sidecar root's lock: its .building is never touched.
    $busy = config('lab.passkeys.root').'/hosts/dddddddddddd.building';
    gcFile($busy.'/composer.json', 200, 3);
    $lock = fopen(config('lab.passkeys.root').'/build.lock', 'c');
    flock($lock, LOCK_EX);

    try {
        $this->artisan('lab:gc')->assertExitCode(0);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    expect(is_dir($orphan))->toBeFalse()
        ->and(is_dir($fresh))->toBeTrue()
        ->and(is_dir($hostOrphan))->toBeFalse()
        ->and(is_dir($busy))->toBeTrue()
        ->and(is_file($oldTmp))->toBeFalse()
        ->and(is_file($newTmp))->toBeTrue()
        ->and(is_dir($oldGit))->toBeFalse()
        ->and(is_dir($newGit))->toBeTrue()
        ->and(is_dir($testScratch))->toBeFalse()
        ->and(is_dir($named))->toBeTrue();
});

it('removes old runs through RunDeletion and keeps cited, running, calibrated and the latest N', function (): void {
    [$a, $b] = gcTestIds(2);
    // Test A: five old runs. The newest two are the latest N and stay.
    $runs = [];
    foreach ([90, 80, 70, 60, 50] as $days) {
        $runs[] = gcRun($a, $days);
    }
    // Test B: one running, one cited, one calibrated, one recent, one plain old.
    $running = gcRun($b, 100, 'running');
    $cited = gcRun($b, 100);
    $calibrated = gcRun($b, 100);
    $plain = gcRun($b, 100);
    $recentB = [gcRun($b, 3), gcRun($b, 2)];

    $cert = config('lab.certify.path').'/fancy-cms';
    File::ensureDirectoryExists($cert);
    File::put($cert.'/0.9.0.json', json_encode(['package' => 'fancy-cms', 'version' => '0.9.0', 'tests' => [['run_id' => $cited['run']]]]));
    $point = DB::table('judging_points')->insertGetId(['subject_kind' => 'lane', 'lane_id' => $calibrated['lane'], 'round' => 0, 'brief_slug' => 'x',
        'artifact_dir' => $this->root.'/app/judging/points/x/p', 'artifact_hashes' => '{}', 'gates' => '{}', 'items' => '[]', 'measures' => '{}', 'site_digest' => str_repeat('a', 64)]);
    DB::table('judging_calibrations')->insert(['judges' => '[]', 'reference_panel' => '[]', 'variants' => '[]', 'repeats' => 1,
        'point_ids' => json_encode([$point]), 'gateway' => 'fake', 'thresholds' => '{}']);

    $this->artisan('lab:gc')->assertExitCode(0);

    $left = DB::table('lab_runs')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    // A: the three oldest go, the latest two stay.
    foreach (array_slice($runs, 0, 3) as $r) {
        expect(in_array($r['run'], $left, true))->toBeFalse()->and(is_dir($r['dir']))->toBeFalse();
    }
    foreach (array_slice($runs, 3) as $r) {
        expect(in_array($r['run'], $left, true))->toBeTrue()->and(is_dir($r['dir']))->toBeTrue();
    }
    // B: only the plain old run goes.
    foreach ([$running, $cited, $calibrated, ...$recentB] as $r) {
        expect(in_array($r['run'], $left, true))->toBeTrue('run '.$r['run'].' should be kept')->and(is_dir($r['dir']))->toBeTrue();
    }
    expect(in_array($plain['run'], $left, true))->toBeFalse();

    // Every run removal has RunDeletion's own audit line, via the sweep.
    expect(DB::table('lab_run_deletions')->where('via', 'gc')->count())->toBe(4);
    $sweep = json_decode((string) DB::table('lab_gc_sweeps')->where('mode', '!=', 'dry-run')->latest('id')->value('report'), true);
    $why = implode("\n", array_column(array_filter($sweep['keep'], static fn (array $k): bool => $k['category'] === 'run'), 'why'));
    expect($why)->toContain('still running')->toContain('fancy-cms 0.9.0')->toContain('calibration')->toContain('latest 2');
});

it('never follows a link out of the lab storage, and refuses a target that resolves outside it', function (): void {
    $sockets = config('lab.cowork.root').'/sockets';
    $idle = $sockets.'/'.str_repeat('a', 40);
    gcFile($idle.'/dist/cli.js', 500, 10);
    if (! gcLink($this->outside, $idle.'/node_modules/escape')) {
        $this->markTestSkipped('This machine can make neither a symlink nor a junction.');
    }
    // A whole cache entry that IS a link to outside.
    $linked = $sockets.'/'.str_repeat('d', 40);
    gcLink($this->outside, $linked);
    gcAge($idle, 10);

    $this->artisan('lab:gc');

    expect(is_file($this->outside.'/precious.txt'))->toBeTrue()
        ->and(is_dir($idle))->toBeFalse();
    $report = json_decode((string) DB::table('lab_gc_sweeps')->latest('id')->value('report'), true);
    $refused = array_values(array_filter($report['keep'], static fn (array $k): bool => str_contains((string) ($k['path'] ?? ''), str_repeat('d', 40))));
    expect($refused)->not->toBe([])->and($refused[0]['why'])->toContain('outside');
});

it('refuses a path that climbs out of its root', function (): void {
    $safe = new SafePaths(storage_path());
    gcFile(storage_path('app/x/file.txt'));

    expect($safe->contained(storage_path('app/x/../../../'.basename($this->outside))))->toBeNull()
        ->and($safe->contained($this->outside))->toBeNull()
        ->and($safe->contained(storage_path()))->toBeNull()
        ->and($safe->contained(storage_path('app/x')))->not->toBeNull();
    expect($safe->delete($this->outside)['ok'])->toBeFalse()
        ->and(is_file($this->outside.'/precious.txt'))->toBeTrue();
});

it('audits every sweep with its counts and bytes freed, and prints them', function (): void {
    gcFile(storage_path('app/lanes/tmp/old.out'), 1234, 2);

    $this->artisan('lab:gc')->expectsOutputToContain('freed 1234 bytes')->assertExitCode(0);

    $sweep = DB::table('lab_gc_sweeps')->latest('id')->first();
    $report = json_decode((string) $sweep->report, true);
    expect($sweep->status)->toBe('ok')
        ->and((int) $sweep->freed_bytes)->toBe(1234)
        ->and($report['counts']['temp']['removed'])->toBe(1)
        ->and($report['done'][0]['path'])->toContain('old.out')
        ->and($report['done'][0]['result'])->toBe('removed');
});

it('runs an urgent sweep when free space falls below the guard, and the banner says so', function (): void {
    gcFake(5);
    $cache = config('lab.cowork.root').'/sockets/'.str_repeat('a', 40);
    // Idle for 2 days: kept by the daily sweep (7), removed by the urgent one (1).
    gcFile($cache.'/dist/cli.js', 400, 2);

    $this->artisan('lab:gc', ['--guard' => true])->expectsOutputToContain('urgent')->assertExitCode(1);

    expect(is_dir($cache))->toBeFalse()
        ->and(DB::table('lab_gc_sweeps')->where('mode', 'urgent')->count())->toBe(1);
    expect(app(StorageAttention::class)->items()[0]['text'])->toContain('5.0 GB free')->toContain('urgent sweep');
});

it('reaches the "Needs you?" banner when the drive is low', function (): void {
    gcFake(5);

    $needs = app(OwnerAttention::class)->present();

    expect($needs['state'])->toBe('needs')
        ->and(collect($needs['items'])->firstWhere('kind', 'storage')['href'])->toBe('/records/storage');
});

it('does nothing on the guard when there is room', function (): void {
    gcFake(200);
    $cache = config('lab.cowork.root').'/sockets/'.str_repeat('a', 40);
    gcFile($cache.'/dist/cli.js', 400, 2);

    $this->artisan('lab:gc', ['--guard' => true])->assertExitCode(0);

    expect(is_dir($cache))->toBeTrue()
        ->and(DB::table('lab_gc_sweeps')->count())->toBe(0)
        ->and(app(StorageAttention::class)->items())->toBe([]);
});

it('puts a failed deletion on the banner rather than failing quietly', function (): void {
    DB::table('lab_gc_sweeps')->insert(['mode' => 'daily', 'status' => 'partial', 'started_at' => now(), 'finished_at' => now(),
        'freed_bytes' => 0, 'report' => json_encode(['counts' => [], 'remove' => [], 'keep' => [], 'done' => [], 'errors' => ['could not remove x']])]);

    expect(app(StorageAttention::class)->items()[0]['text'])->toContain('1 problem');
});

it('says when the drive cannot be read, rather than that there is room', function (): void {
    app()->instance(DiskSpace::class, new class extends DiskSpace
    {
        public function free(string $path): ?float
        {
            return null;
        }
    });

    expect(fn () => app(StorageAttention::class)->items())->toThrow(RuntimeException::class, 'Could not read');
    $this->artisan('lab:gc', ['--guard' => true])->expectsOutputToContain('Could not read')->assertExitCode(1);
});

it('shows usage, the next sweep and past sweeps on Records > Storage, from the menu', function (): void {
    $this->withoutVite();
    gcFile(storage_path('app/lanes/tmp/old.out'), 77, 2);
    $this->artisan('lab:gc', ['--dry-run' => true])->assertExitCode(0);

    $this->get('/records/storage')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Records/Storage')
        ->where('report.mode', 'dry-run')
        ->where('report.remove.0.bytes', 77)
        ->has('report.usage')
        ->has('disk.free')
        ->where('settings.keep_latest_runs', 2)
        ->where('labMenu.sections', fn ($sections): bool => collect($sections)->contains(fn ($s): bool => $s['key'] === 'storage' && $s['active'] === true)));
});

it('measures a tree without following a junction in it', function (): void {
    $tree = storage_path('app/lanes/tmp/measured');
    gcFile($tree.'/a.txt', 10, 1);
    gcFile($tree.'/deep/b.txt', 5, 1);
    if (! gcLink($this->outside, $tree.'/deep/escape')) {
        $this->markTestSkipped('This machine can make neither a symlink nor a junction.');
    }

    expect(SafePaths::measure($tree))->toBe([2, 15]);
});

it('runs the dry run every six hours, not every hour', function (): void {
    $dry = collect(app(Schedule::class)->events())->filter(fn ($e): bool => str_contains((string) $e->command, 'lab:gc --dry-run'));

    expect($dry->map->expression->values()->all())->toBe(['17 */6 * * *']);
});
