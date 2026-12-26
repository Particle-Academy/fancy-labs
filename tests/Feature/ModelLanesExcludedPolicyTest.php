<?php

declare(strict_types=1);

use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\CoverageReport;
use App\Lab\Certify\JudgingPolicy;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\TestLanes;
use App\Lab\Records\CertificateLedger;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\LabCertificateRemote;
use Tests\TestCase;

/*
 * The owner's ruling (ForceTheQuestion q_67be4e16-25d4-475f-bf7e-b661e505714a,
 * 2026-11-13), extending q_37123c1a: fancy-cms is certified on the zero-paid kit
 * tests plus the REFERENCE lanes of the one-page site briefs only. Paid model
 * lanes (charlotte building a page) judge charlotte alone and never count
 * toward fancy-cms, neither as coverage nor as a requirement.
 *
 * charlotte still counts model lanes (bar claude-sonnet-5), judged finished
 * and scored since q_f70eadc9 (CharlotteScoredPolicyTest).
 */

uses(TestCase::class, RefreshDatabase::class);

const ML_COMMIT = 'b1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
const ML_STRUCTURAL = 'q_37123c1a-e908-4139-b4ee-a2e3ef432db5';
const ML_MODEL_LANES = 'q_67be4e16-25d4-475f-bf7e-b661e505714a';

beforeEach(function () {
    DB::table('lab_lane_activities')->delete();
    DB::table('lab_lanes')->delete();
    DB::table('lab_runs')->delete();
    DB::table('lab_test_lanes')->delete();
    DB::table('lab_tests')->delete();
    DB::table('lab_benchmark_tests')->delete();
    DB::table('lab_benchmarks')->delete();
});

/**
 * An approved one-page site brief.
 *
 * @param  list<string>  $references  reference lanes, beside one model lane when $model
 */
function mlSite(string $title, bool $model, array $references): array
{
    $tests = new LabTests;
    $test = $tests->draft(new TestSpec(lab: 'sites', title: $title, brief: 'b', structural: 's', semantic: 'm', kind: 'page'), 'operator');
    $lanes = $model ? [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']] : [];
    foreach ($references as $reference) {
        $lanes[] = ['runtime' => 'php', 'builder' => 'reference', 'reference' => $reference];
    }
    (new TestLanes)->replace($test['id'], $lanes);
    $tests->requestApproval($test['id']);

    return $tests->approve($test['id']);
}

/**
 * One finished run. Each lane: [builder, model-or-reference, status, structural].
 *
 * @param  list<array{0:string,1:string,2:string,3:?string}>  $lanes
 */
function mlRun(array $test, array $lanes): int
{
    $runId = DB::table('lab_runs')->insertGetId([
        'test_id' => $test['id'], 'lab' => $test['lab'], 'mode' => 'queue',
        'digest' => $test['digest'], 'lane_order' => '[]', 'state' => 'done',
        'review_policy' => 'model', 'started_at' => now(), 'finished_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ($lanes as $i => [$builder, $which, $status, $structural]) {
        $model = $builder === 'model';
        $stack = ['runtime' => 'php', 'writer' => ['name' => 'particle-academy/fancy-cms', 'version' => 'v0.9.0', 'reference' => ML_COMMIT]];
        $stack['builder'] = $model
            ? ['name' => 'particle-academy/charlotte', 'version' => 'v0.4.0', 'reference' => ML_COMMIT]
            : 'reference';

        DB::table('lab_lanes')->insert([
            'run_id' => $runId,
            'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])
                ->where('builder', $builder)->where($model ? 'model' : 'reference', $which)->value('id'),
            'position' => $i + 1, 'runtime' => 'php', 'builder' => $builder,
            'model' => $model ? $which : null, 'reference' => $model ? null : $which,
            'status' => $status, 'structural_outcome' => $structural, 'semantic_outcome' => $status === 'clean' ? 'pass' : 'fail',
            'used' => null, 'stack' => json_encode($stack),
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $runId;
}

function mlBenchmark(string $slug, array $tests): void
{
    $id = DB::table('lab_benchmarks')->insertGetId(['slug' => $slug, 'title' => $slug, 'packages' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    foreach ($tests as $test) {
        DB::table('lab_benchmark_tests')->insert(['benchmark_id' => $id, 'test_id' => $test['id'], 'created_at' => now(), 'updated_at' => now()]);
    }
}

// ------------------------------------------------------------------ the policy

test('fancy-cms excludes model lanes, citing both rulings; charlotte counts every lane', function () {
    expect(JudgingPolicy::for('fancy-cms'))->toMatchArray([
        'judged' => JudgingPolicy::STRUCTURAL,
        'model_lanes' => JudgingPolicy::EXCLUDED,
        'rulings' => [ML_STRUCTURAL, ML_MODEL_LANES],
    ])
        ->and(JudgingPolicy::for('charlotte'))->toMatchArray(['judged' => JudgingPolicy::SCORED, 'model_lanes' => JudgingPolicy::COUNTED, 'rulings' => ['q_f70eadc9-26a2-4fb1-850d-8a03812e4093']])
        ->and(JudgingPolicy::counts('fancy-cms', ['builder' => 'model']))->toBeFalse()
        ->and(JudgingPolicy::counts('fancy-cms', ['builder' => 'reference']))->toBeTrue()
        ->and(JudgingPolicy::counts('charlotte', ['builder' => 'model']))->toBeTrue();
});

// --------------------------------------------------------------- certification

test('a brief with only a model lane does not cover fancy-cms', function () {
    $test = mlSite('Bakery', true, []);
    mlRun($test, [['model', 'claude-sonnet-5-5', 'clean', 'pass']]);

    $certification = app(LabCertification::class);
    expect($certification->plan('fancy-cms')['tests'])->toBe([])
        ->and($certification->evaluate('fancy-cms', '0.9.0', ML_COMMIT)['refusals'][0])->toContain('no lab suite')
        // charlotte is covered by exactly that lane.
        ->and($certification->evaluate('charlotte', '0.4.0', ML_COMMIT)['refusals'])->toBe([]);
});

test('fancy-cms certifies on the reference lanes while the model lane failed; charlotte does not', function () {
    $test = mlSite('SaaS', true, ['premium-v3', 'plain-v3']);
    $runId = mlRun($test, [
        ['model', 'claude-sonnet-5-5', 'failed', 'fail'],
        ['reference', 'premium-v3', 'clean', 'pass'],
        ['reference', 'plain-v3', 'failed', 'pass'],
    ]);

    $cms = app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', ML_COMMIT);
    expect($cms['refusals'])->toBe([])
        ->and($cms['certificate']['tests'])->toBe([['id' => $test['key'], 'run_id' => $runId, 'result' => 'pass']])
        ->and($cms['certificate']['paid_runs'])->toBe(0)
        ->and($cms['certificate']['judged'])->toBe('structural')
        ->and($cms['certificate']['judged_ruling'])->toBe(ML_STRUCTURAL)
        ->and($cms['certificate']['judged_rulings'])->toBe([ML_STRUCTURAL, ML_MODEL_LANES])
        ->and($cms['certificate']['model_lanes'])->toBe('excluded');

    $charlotte = app(LabCertification::class)->evaluate('charlotte', '0.4.0', ML_COMMIT);
    expect($charlotte['certificate'])->toBeNull()
        ->and(implode("\n", $charlotte['refusals']))->toContain("test {$test['key']} failed on ".ML_COMMIT);
});

test('a reference lane that failed structurally still refuses fancy-cms', function () {
    $test = mlSite('SaaS', true, ['premium-v3']);
    mlRun($test, [
        ['model', 'claude-sonnet-5-5', 'clean', 'pass'],
        ['reference', 'premium-v3', 'failed', 'fail'],
    ]);

    $result = app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', ML_COMMIT);
    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain("test {$test['key']} failed on ".ML_COMMIT);
});

test('a later model-only rerun neither satisfies nor hides the reference lanes', function () {
    $test = mlSite('SaaS', true, ['premium-v3']);
    $reference = mlRun($test, [
        ['model', 'claude-sonnet-5-5', 'failed', 'fail'],
        ['reference', 'premium-v3', 'clean', 'pass'],
    ]);
    mlRun($test, [['model', 'claude-sonnet-5-5', 'failed', 'fail']]);

    $cms = app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', ML_COMMIT);
    expect($cms['refusals'])->toBe([])
        ->and($cms['certificate']['tests'][0]['run_id'])->toBe($reference);
});

test('model-only briefs in a covering benchmark are not required of fancy-cms', function () {
    $mixed = mlSite('SaaS', true, ['premium-v3']);
    $paidOnly = mlSite('Bakery', true, []);
    $neverRun = mlSite('Law firm', true, []);
    mlBenchmark('charlotte-website', [$mixed, $paidOnly, $neverRun]);

    mlRun($mixed, [['model', 'claude-sonnet-5-5', 'failed', 'fail'], ['reference', 'premium-v3', 'clean', 'pass']]);
    mlRun($paidOnly, [['model', 'claude-sonnet-5-5', 'failed', 'fail']]);

    $certification = app(LabCertification::class);
    expect(array_map(static fn (array $i): string => $i['test']['key'], $certification->plan('fancy-cms')['tests']))->toBe([$mixed['key']]);

    $cms = $certification->evaluate('fancy-cms', '0.9.0', ML_COMMIT);
    expect($cms['refusals'])->toBe([])
        ->and(array_column($cms['certificate']['tests'], 'id'))->toBe([$mixed['key']]);

    // charlotte is held to all three (their model lanes failed structurally).
    $refusals = implode("\n", $certification->evaluate('charlotte', '0.4.0', ML_COMMIT)['refusals']);
    expect($refusals)->toContain("test {$mixed['key']} (benchmark charlotte-website) failed")
        ->and($refusals)->toContain("test {$paidOnly['key']} (benchmark charlotte-website) failed")
        ->and($refusals)->toContain("test {$neverRun['key']} (benchmark charlotte-website) never run");
});

// ------------------------------------------------------------ CLI and UI parity

test('coverage, the CLI table and the certificates page show the model-lane exclusion and both rulings', function () {
    $test = mlSite('SaaS', true, ['premium-v3']);
    mlRun($test, [['model', 'claude-sonnet-5-5', 'failed', 'fail'], ['reference', 'premium-v3', 'clean', 'pass']]);

    $rows = collect((new CoverageReport(app(LabCertification::class)))->rows([]))->keyBy('package');
    expect($rows['fancy-cms']['model_lanes'])->toBe('excluded')
        ->and($rows['fancy-cms']['judged'])->toBe('structural ('.ML_STRUCTURAL.', '.ML_MODEL_LANES.')')
        ->and($rows['charlotte']['model_lanes'])->toBe('counted (excludes claude-sonnet-5)')
        ->and($rows['charlotte']['judged'])->toBe('scored (q_f70eadc9-26a2-4fb1-850d-8a03812e4093)');

    $remote = new LabCertificateRemote(storage_path('framework/testing/ml-certs-'.bin2hex(random_bytes(4))));
    $dir = $remote->clone;

    try {
        expect(Artisan::call('lab:certify', ['--coverage' => true]))->toBe(0);
        $cli = Artisan::output();
        expect($cli)->toContain('model lanes')
            ->and($cli)->toMatch('/\|\s*fancy-cms\s*\|.*\|\s*structural \('.preg_quote(ML_STRUCTURAL, '/').', '.preg_quote(ML_MODEL_LANES, '/').'\)\s*\|\s*excluded\s*\|/')
            ->and($cli)->toMatch('/\|\s*charlotte\s*\|.*\|\s*scored \(q_f70eadc9-26a2-4fb1-850d-8a03812e4093\)\s*\|\s*counted \(excludes claude-sonnet-5\)\s*\|/');

        $pair = sodium_crypto_sign_keypair();
        $signer = CertificateSigner::fromSecretKey(sodium_crypto_sign_secretkey($pair));
        $base = ['v' => 1, 'ecosystem' => 'packagist', 'commit' => ML_COMMIT, 'lab_commit' => ML_COMMIT, 'benchmarks' => [], 'tests' => [], 'known_red' => [], 'paid_runs' => 0, 'issued_at' => '2026-11-13T00:00:00Z'];
        File::ensureDirectoryExists($dir.'/fancy-cms');
        File::put($dir.'/fancy-cms/0.9.0.json', json_encode($signer->sign($base + ['package' => 'fancy-cms', 'version' => '0.9.0',
            'judged' => 'structural', 'judged_ruling' => ML_STRUCTURAL, 'judged_rulings' => [ML_STRUCTURAL, ML_MODEL_LANES], 'model_lanes' => 'excluded'])));
        File::put($dir.'/fancy-cms/0.8.0.json', json_encode($signer->sign($base + ['package' => 'fancy-cms', 'version' => '0.8.0',
            'judged' => 'structural', 'judged_ruling' => ML_STRUCTURAL])));

        $certs = collect((new CertificateLedger)->present()['certificates'])->keyBy('version');
        expect($certs['0.9.0']['judged_rulings'])->toBe([ML_STRUCTURAL, ML_MODEL_LANES])
            ->and($certs['0.9.0']['model_lanes'])->toBe('excluded')
            // Before this ruling the one structural ruling is all there was, and model lanes counted.
            ->and($certs['0.8.0']['judged_rulings'])->toBe([ML_STRUCTURAL])
            ->and($certs['0.8.0']['model_lanes'])->toBe('counted');

        $props = $this->get('/records/certificates')->assertOk()->viewData('page')['props'];
        expect(collect($props['coverage'])->keyBy('package')['fancy-cms']['model_lanes'])->toBe('excluded')
            ->and(collect($props['certificates'])->keyBy('version')['0.9.0']['judged_rulings'])->toBe([ML_STRUCTURAL, ML_MODEL_LANES]);
    } finally {
        $remote->remove();
    }
});
