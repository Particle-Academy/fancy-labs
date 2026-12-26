<?php

declare(strict_types=1);

use App\Jobs\RunLaneJob;
use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\InertiaServer\InertiaServerJsRunner;
use App\Lab\InertiaServer\InertiaServerPackages;
use App\Lab\InertiaServer\InertiaServerRunner;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Records\KitRunArtifacts;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const INERTIA_JS = 'fancy-inertia-server-js';
const INERTIA_JS_NAME = '@particle-academy/fancy-inertia-server';

beforeEach(function () {
    $this->root = str_replace('\\', '/', storage_path('framework/testing/inertia-js-'.bin2hex(random_bytes(8))));
    File::ensureDirectoryExists($this->root);
    config(['lab.certify.candidates' => $this->root.'/registry.json', 'lab.inertia_server.root' => $this->root, 'lab.kit_site.root' => $this->root.'/kit']);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

/** A retained npm candidate as the installer records it, holding a stand-in package. */
function inertiaJsCandidate(string $root, string $letter = 'a'): array
{
    $path = $root.'/candidates/install-'.$letter;
    $package = $path.'/runtime/node_modules/'.INERTIA_JS_NAME;
    File::ensureDirectoryExists($package.'/dist');
    File::put($package.'/package.json', json_encode(['name' => INERTIA_JS_NAME, 'version' => '1.2.3', 'type' => 'module',
        'exports' => ['.' => './dist/index.js', './vite' => './dist/vite.js'],
        'repository' => ['url' => 'git+https://github.com/Particle-Academy/fancy-inertia-server-js.git']]));
    File::put($package.'/dist/index.js', <<<'JS'
        const prop = (value) => ({ value });
        export const always = prop, deepMerge = prop, defer = prop, merge = prop, once = prop, optional = prop, scroll = prop;
        const answer = (component) => new Response(component);
        export function createInertia() {
          return { handle: (request, next) => next({ render: answer }) };
        }
        JS);
    File::put($package.'/dist/vite.js', 'export const rootTemplate = () => () => "";');
    File::put($path.'/runtime/package.json', '{"private":true,"type":"module"}');
    File::put($path.'/runtime/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.INERTIA_JS_NAME => ['version' => '1.2.3', 'integrity' => 'sha512-'.$letter]]]));
    File::put($path.'/package.tgz', $letter);
    $entry = ['ecosystem' => 'npm', 'name' => INERTIA_JS_NAME, 'kind' => 'isolated-npm', 'path' => $path, 'tarball' => $path.'/package.tgz',
        'integrity' => 'sha512-'.$letter, 'commit' => str_repeat($letter, 40), 'version' => '1.2.3', 'original' => ''];
    $history = new FixtureCandidateHistory($root.'/candidates');

    return $entry + ['artifact' => $history->snapshot($entry), 'restore' => $history->remember(null)];
}

function inertiaJsReport(array $entry): array
{
    $file = $entry['path'].'/runtime/node_modules/'.INERTIA_JS_NAME.'/dist/index.js';

    return ['schema' => InertiaServerJsRunner::SCHEMA, 'complete' => true, 'requests' => 3, 'environment' => $entry['path'].'/runtime',
        'files' => [['path' => $file, 'sha256' => hash_file('sha256', $file), 'functions' => [['name' => 'handle', 'calls' => 3]]]]];
}

function inertiaJsRegister(string $root, array $entry): void
{
    File::put($root.'/registry.json', json_encode([INERTIA_JS => $entry]));
}

/** @return array{0:int, 1:LabTest} */
function inertiaJsLane(string $policy = 'checks'): array
{
    Queue::fake();
    $test = (new LabTests)->findBySlug('fancy-inertia-server-js-v1');
    if ($test['status'] !== 'approved') {
        $test = (new LabTests)->approveAsAgent($test['id'], 'test', 'zero-paid fixture');
    }
    $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'inertia-server-js-v1']], reviewPolicy: 'checks');
    DB::table('lab_runs')->where('id', $run['id'])->update(['review_policy' => $policy]);

    return [$run['lanes'][0]['id'], LabTest::fromRow($test)];
}

/** The runner with a retained REAL good capture, and the given report of what ran. */
function inertiaJsReplay(?array $report, ?Closure $after = null): InertiaServerJsRunner
{
    return new class($report, $after) extends InertiaServerJsRunner
    {
        public int $captures = 0;

        public function __construct(private readonly ?array $report, private readonly ?Closure $after) {}

        public function capture(string $python, string $runDir): array
        {
            $this->captures++;
            File::ensureDirectoryExists($runDir);
            File::put($runDir.'/inertia-server-loaded.json', json_encode($this->report));
            ($this->after)?->__invoke();

            return json_decode(File::get(base_path('tests/Fixtures/inertia-server-js/run-good.json')), true);
        }
    };
}

// ---------------------------------------------------------------- definition

test('the migration drafts one zero-paid test, asks for approval, and is a no-op the second time', function () {
    $row = DB::table('lab_tests')->where('slug', 'fancy-inertia-server-js-v1')->sole();
    $lane = DB::table('lab_test_lanes')->where('test_id', $row->id)->sole();
    (require database_path('migrations/2026_12_23_000100_add_inertia_server_js_test.php'))->up();

    expect([$row->status, $row->kind, $row->lab])->toBe(['awaiting_approval', 'inertia-server', 'sites'])
        ->and([$lane->builder, $lane->reference])->toBe(['reference', 'inertia-server-js-v1'])
        ->and(LaneCatalog::REFERENCES['sites'])->toHaveKey('inertia-server-js-v1')
        ->and(LaneCatalog::ZERO_PAID_REFERENCES)->toContain('inertia-server-js-v1')
        ->and(DB::table('lab_tests')->where('slug', 'fancy-inertia-server-js-v1')->get()->all())->toEqual([$row]);
});

test('the brief says the framework shims are not covered', function () {
    expect(DB::table('lab_tests')->where('slug', 'fancy-inertia-server-js-v1')->value('brief'))->toContain('Not covered: the Express and Fastify shims');
});

test('the package installs as a retained npm environment beside the Python candidates', function () {
    expect(InertiaServerPackages::find(INERTIA_JS))->toBe(['ecosystem' => 'npm', 'name' => INERTIA_JS_NAME])
        ->and((new CandidateInstaller)->resolve(INERTIA_JS))->toBe(['ecosystem' => 'npm', 'name' => INERTIA_JS_NAME, 'repo' => INERTIA_JS])
        ->and((new SidecarCandidates)->root(INERTIA_JS))->toBe($this->root.'/candidates');
});

test('each test needs, and can load, its own package only', function () {
    $assess = static fn (string $package, string $slug, string $reference): bool => (new CoverageApplicability)->assess($package,
        ['lab' => 'sites', 'kind' => 'inertia-server', 'slug' => $slug], [['runtime' => 'php', 'builder' => 'reference', 'reference' => $reference]])['can_load'];

    expect($assess(INERTIA_JS, 'fancy-inertia-server-js-v1', 'inertia-server-js-v1'))->toBeTrue()
        ->and($assess('fancy-inertia-server', 'fancy-inertia-server-js-v1', 'inertia-server-js-v1'))->toBeFalse()
        ->and($assess(INERTIA_JS, 'fancy-inertia-server-v1', 'inertia-server-v1'))->toBeFalse()
        ->and($assess(INERTIA_JS, 'fancy-inertia-server-js-v1', 'inertia-server-v1'))->toBeFalse();

    foreach (['fancy-inertia-server-js-v1' => INERTIA_JS, 'fancy-inertia-server-v1' => 'fancy-inertia-server'] as $slug => $repo) {
        $assessment = (new BenchmarkCandidates)->assess((new LabTests)->findBySlug($slug));
        expect($assessment['determined'])->toBeTrue()->and($assessment['missing'])->toBe([$repo]);
    }
    inertiaJsRegister($this->root, inertiaJsCandidate($this->root));
    expect((new BenchmarkCandidates)->assess((new LabTests)->findBySlug('fancy-inertia-server-js-v1'))['missing'])->toBe([]);
});

// ---------------------------------------------------------------- refusals

test('no candidate, a model review and a mismatched lane refuse before anything starts', function () {
    $runner = inertiaJsReplay(null);
    [$id, $test] = inertiaJsLane();
    $refused = $runner->run($id, $test)->structural;
    expect($refused->outcome->value)->toBe('unknown')->and($refused->reasoning)->toContain('lab:install-candidate '.INERTIA_JS);

    inertiaJsRegister($this->root, inertiaJsCandidate($this->root));
    [$id, $test] = inertiaJsLane('model');
    expect($runner->run($id, $test)->structural->outcome->value)->toBe('unknown');

    [$id, $test] = inertiaJsLane();
    expect((new InertiaServerRunner)->run($id, $test)->structural->outcome->value)->toBe('unknown')
        ->and($runner->captures)->toBe(0);
});

// ---------------------------------------------------------------- provenance

test('a good run is credited at the candidate commit, and the job records it', function () {
    $entry = inertiaJsCandidate($this->root);
    inertiaJsRegister($this->root, $entry);
    [$id] = inertiaJsLane();
    app()->instance(InertiaServerJsRunner::class, inertiaJsReplay(inertiaJsReport($entry)));
    (new RunLaneJob($id))->handle();

    $lane = DB::table('lab_lanes')->find($id);
    expect($lane->status)->toBe('clean')->and(json_decode($lane->used, true))->toBe([['repo' => INERTIA_JS, 'name' => INERTIA_JS_NAME,
        'ecosystem' => 'npm', 'version' => '1.2.3', 'reference' => str_repeat('a', 40)]]);
});

test('a good capture still fails, uncredited, when what ran is not proven', function (Closure $break) {
    $entry = inertiaJsCandidate($this->root);
    $report = $break(inertiaJsReport($entry), $entry);
    inertiaJsRegister($this->root, $entry);
    [$id, $test] = inertiaJsLane();
    $result = inertiaJsReplay($report)->run($id, $test);

    expect($result->structural->outcome->value)->toBe('fail')
        ->and(array_column($result->detail['failures'], 'check'))->toBe(['provenance'])
        ->and($result->detail['used_packages'])->toBe([])
        ->and($result->detail['loaded_npm'])->toBe([]);
})->with([
    'no report' => [fn (array $r): ?array => null],
    'imported, never called' => [fn (array $r): array => array_replace_recursive($r, ['files' => [['functions' => [['calls' => 0]]]]])],
    'no request served' => [fn (array $r): array => ['requests' => 0] + $r],
    'other source bytes ran' => [fn (array $r): array => array_replace_recursive($r, ['files' => [['sha256' => str_repeat('0', 64)]]])],
    'other environment' => [fn (array $r): array => ['environment' => base_path()] + $r],
    'file outside the package' => [function (array $r): array {
        $r['files'][] = ['path' => base_path('composer.json'), 'sha256' => hash_file('sha256', base_path('composer.json')), 'functions' => []];

        return $r;
    }],
    'no files' => [fn (array $r): array => ['files' => []] + $r],
    'other schema' => [fn (array $r): array => ['schema' => 'x'] + $r],
]);

test('a candidate record that disagrees with the installation is not credited', function (array $change) {
    $entry = inertiaJsCandidate($this->root);

    InertiaServerJsRunner::measured(inertiaJsReport($entry), array_replace($entry, $change));
})->with([
    'integrity' => [['integrity' => 'sha512-other']], 'version' => [['version' => '9.9.9']], 'commit' => [['commit' => 'not-a-commit']], 'kind' => [['kind' => 'fixture-tarball']],
])->throws(RuntimeException::class);

test('bytes changed while the run was going lose the credit', function () {
    $entry = inertiaJsCandidate($this->root);
    inertiaJsRegister($this->root, $entry);
    [$id, $test] = inertiaJsLane();
    $runner = inertiaJsReplay(inertiaJsReport($entry), static fn () => File::append($entry['path'].'/runtime/node_modules/'.INERTIA_JS_NAME.'/package.json', ' '));
    $result = $runner->run($id, $test);

    expect(array_column($result->detail['failures'], 'check'))->toBe(['provenance'])->and($result->detail['used_packages'])->toBe([]);
});

test('the real host reports only functions that ran for a request, not import or setup', function (bool $request) {
    $entry = inertiaJsCandidate($this->root);
    $job = $this->root.'/job.json';
    File::put($job, json_encode(['client' => 'unused', 'loaded' => $this->root.'/loaded.json', 'state' => $this->root.'/state.json', 'errors' => $this->root.'/errors.log',
        'max_header_bytes' => 16384, 'max_body_bytes' => 1024, 'request_timeout' => 15]));
    $host = new Process([(string) config('lab.lanes.node'), base_path('lanes/node/fixture-entry.mjs'), $entry['path'].'/runtime', base_path('lanes/inertia-server/host.mjs'), $job, '--flabs-strict-npm'],
        base_path(), KitProcessEnv::make($this->root.'/unused.sqlite'), null, 60);
    $host->start();
    $host->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'listening'));
    preg_match('/"listening":(\d+)/', $host->getOutput(), $m);
    expect($m)->not->toBe([], $host->getErrorOutput());
    $url = 'http://127.0.0.1:'.$m[1];
    expect(Http::get($url.'/__lab/state')->json('version'))->toBe('build-one');
    if ($request) {
        expect(Http::get($url.'/')->body())->toBe('Home');
    }
    Http::withHeaders(['Connection' => 'close'])->post($url.'/__lab/stop');
    $host->wait();
    $report = json_decode(File::get($this->root.'/loaded.json'), true);
    $names = array_merge(...array_map(static fn (array $f): array => array_column($f['functions'], 'name'), $report['files']));

    expect($host->getExitCode())->toBe(0)->and($report['files'])->toHaveCount(2)
        ->and($names)->toBe($request ? ['answer', 'handle'] : []);
    if ($request) {
        expect(InertiaServerJsRunner::measured($report, $entry)[0]['reference'])->toBe(str_repeat('a', 40));
    } else {
        expect(fn () => InertiaServerJsRunner::measured(['requests' => 1] + $report, $entry))->toThrow(RuntimeException::class, 'none of its functions ran');
    }
})->with(['one request' => [true], 'none' => [false]]);

// ---------------------------------------------------------------- records

test('restore returns to the exact previous candidate', function () {
    $a = inertiaJsCandidate($this->root, 'a');
    $b = inertiaJsCandidate($this->root, 'b');
    $b['restore'] = (new FixtureCandidateHistory($this->root.'/candidates'))->remember($a);
    inertiaJsRegister($this->root, $b);

    expect((new CandidateInstaller)->restore(INERTIA_JS)['restored'])->toBe(str_repeat('a', 40))
        ->and((new CandidateInstaller)->state()[INERTIA_JS])->toBe($a);
});

test('the run page shows every step and names every file the lane writes', function () {
    $entry = inertiaJsCandidate($this->root);
    inertiaJsRegister($this->root, $entry);
    [$id, $test] = inertiaJsLane();
    $report = inertiaJsReplay(inertiaJsReport($entry))->run($id, $test);
    DB::table('lab_lanes')->where('id', $id)->update(['report' => json_encode($report->toArray())]);
    foreach ([...InertiaServerJsRunner::FILES, 'client/app.js'] as $file) {
        File::ensureDirectoryExists(dirname($path = $this->root.'/kit/runs/lane-'.$id.'/'.$file));
        File::put($path, '{}');
    }
    $data = KitRunArtifacts::forLane($id);

    expect($data['unclassified'])->toBe([])->and($data['files'])->toHaveCount(count(InertiaServerJsRunner::FILES) + 1)
        ->and(array_column($data['steps'], 'call'))->toContain('scroll', 'once', 'stale-default');
});
