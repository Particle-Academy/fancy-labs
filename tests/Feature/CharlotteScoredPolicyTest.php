<?php

declare(strict_types=1);

use App\Lab\Certify\CoverageReport;
use App\Lab\Certify\JudgingPolicy;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * The owner's ruling (ForceTheQuestion q_f70eadc9-26a2-4fb1-850d-8a03812e4093,
 * recorded owner answer, 2026-11-15): charlotte's RELEASE bar is "finished and
 * scored". The professional bar (85 overall, 80 visual, 80 responsive) stays the
 * lab's quality target and no longer gates a certificate.
 *
 * - A charlotte MODEL lane passes when it finished, its structural checks
 *   passed, and the judge scored it (a semantic verdict, pass or fail).
 *   Whatever the score was, it is recorded on the lane, never gating.
 * - `claude-sonnet-5` lanes are excluded: the briefs that only have one are
 *   certified on their reference lanes (structurally), and one with no other
 *   lane is not in charlotte's plan at all.
 * - Reference lanes and specimens are judged structurally, as for fancy-cms.
 */

uses(TestCase::class, RefreshDatabase::class);

const CS_COMMIT = 'c1c2c3d4e5f60718293a4b5c6d7e8f9012345678';
const CS_RULING = 'q_f70eadc9-26a2-4fb1-850d-8a03812e4093';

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
 * An approved one-page site brief with these model lanes and reference lanes.
 *
 * @param  list<string>  $models
 * @param  list<string>  $references
 */
function csSite(string $title, array $models, array $references = []): array
{
    $tests = new LabTests;
    $test = $tests->draft(new TestSpec(lab: 'sites', title: $title, brief: 'b', structural: 's', semantic: 'm', kind: 'page'), 'operator');
    $lanes = [];
    foreach ($models as $model) {
        $lanes[] = ['runtime' => 'php', 'builder' => 'model', 'model' => $model];
    }
    foreach ($references as $reference) {
        $lanes[] = ['runtime' => 'php', 'builder' => 'reference', 'reference' => $reference];
    }
    (new TestLanes)->replace($test['id'], $lanes);
    $tests->requestApproval($test['id']);

    return $tests->approve($test['id']);
}

/**
 * One finished run. Each lane: [builder, model-or-reference, status, structural, semantic].
 *
 * @param  list<array{0:string,1:string,2:string,3:?string,4:?string}>  $lanes
 */
function csRun(array $test, array $lanes): int
{
    $runId = DB::table('lab_runs')->insertGetId([
        'test_id' => $test['id'], 'lab' => $test['lab'], 'mode' => 'queue',
        'digest' => $test['digest'], 'lane_order' => '[]', 'state' => 'done',
        'review_policy' => 'model', 'started_at' => now(), 'finished_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ($lanes as $i => [$builder, $which, $status, $structural, $semantic]) {
        $model = $builder === 'model';
        $stack = ['runtime' => 'php', 'writer' => ['name' => 'particle-academy/fancy-cms', 'version' => 'v0.9.0', 'reference' => CS_COMMIT]];
        $stack['builder'] = $model
            ? ['name' => 'particle-academy/charlotte', 'version' => 'v0.4.0', 'reference' => CS_COMMIT]
            : 'reference';

        DB::table('lab_lanes')->insert([
            'run_id' => $runId,
            'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])
                ->where('builder', $builder)->where($model ? 'model' : 'reference', $which)->value('id'),
            'position' => $i + 1, 'runtime' => 'php', 'builder' => $builder,
            'model' => $model ? $which : null, 'reference' => $model ? null : $which,
            'status' => $status, 'structural_outcome' => $structural, 'semantic_outcome' => $semantic,
            'used' => null, 'stack' => json_encode($stack),
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $runId;
}

function csBenchmark(string $slug, array $tests): void
{
    $id = DB::table('lab_benchmarks')->insertGetId(['slug' => $slug, 'title' => $slug, 'packages' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    foreach ($tests as $test) {
        DB::table('lab_benchmark_tests')->insert(['benchmark_id' => $id, 'test_id' => $test['id'], 'created_at' => now(), 'updated_at' => now()]);
    }
}

// ------------------------------------------------------------------ the policy

test('charlotte is judged finished-and-scored, citing the ruling, with claude-sonnet-5 lanes excluded', function () {
    expect(JudgingPolicy::for('charlotte'))->toMatchArray([
        'judged' => JudgingPolicy::SCORED,
        'model_lanes' => JudgingPolicy::COUNTED,
        'excluded_models' => ['claude-sonnet-5'],
        'ruling' => CS_RULING,
        'rulings' => [CS_RULING],
        'decided' => '2026-11-15',
    ])
        ->and(JudgingPolicy::counts('charlotte', ['builder' => 'model', 'model' => 'claude-opus-5-5']))->toBeTrue()
        ->and(JudgingPolicy::counts('charlotte', ['builder' => 'model', 'model' => 'claude-sonnet-5']))->toBeFalse()
        // An exact model id, not a prefix: Sonnet 5.5 still counts.
        ->and(JudgingPolicy::counts('charlotte', ['builder' => 'model', 'model' => 'claude-sonnet-5-5']))->toBeTrue()
        ->and(JudgingPolicy::counts('charlotte', ['builder' => 'reference', 'model' => null]))->toBeTrue()
        // fancy-cms is untouched.
        ->and(JudgingPolicy::for('fancy-cms'))->toMatchArray(['judged' => JudgingPolicy::STRUCTURAL, 'model_lanes' => JudgingPolicy::EXCLUDED, 'excluded_models' => []]);
});

// --------------------------------------------------------------- certification

test('a finished, structurally passing, scored page certifies charlotte whatever its score', function () {
    $test = csSite('Bakery', ['claude-opus-5-5']);
    // semantic fail: the page was scored below the professional bar.
    $runId = csRun($test, [['model', 'claude-opus-5-5', 'failed', 'pass', 'fail']]);

    $result = app(LabCertification::class)->evaluate('charlotte', '0.4.0', CS_COMMIT);

    expect($result['refusals'])->toBe([])
        ->and($result['certificate']['tests'])->toBe([['id' => $test['key'], 'run_id' => $runId, 'result' => 'pass']])
        ->and($result['certificate']['paid_runs'])->toBe(1)
        ->and($result['certificate']['judged'])->toBe('scored')
        ->and($result['certificate']['judged_ruling'])->toBe(CS_RULING)
        ->and($result['certificate']['judged_rulings'])->toBe([CS_RULING])
        ->and($result['certificate']['excluded_models'])->toBe(['claude-sonnet-5']);
});

test('a page that failed its structural checks is refused', function () {
    $test = csSite('Bakery', ['claude-opus-5-5']);
    csRun($test, [['model', 'claude-opus-5-5', 'failed', 'fail', 'fail']]);

    $result = app(LabCertification::class)->evaluate('charlotte', '0.4.0', CS_COMMIT);

    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain("test {$test['key']} failed on ".CS_COMMIT)
        ->and(implode("\n", $result['refusals']))->toContain('structural fail');
});

test('a page the judge never scored is refused', function () {
    $test = csSite('Bakery', ['claude-opus-5-5']);
    csRun($test, [['model', 'claude-opus-5-5', 'unjudged', 'pass', 'unknown']]);

    $result = app(LabCertification::class)->evaluate('charlotte', '0.4.0', CS_COMMIT);

    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain('semantic unknown');
});

test('a page with no semantic verdict recorded is refused', function () {
    $test = csSite('Bakery', ['claude-opus-5-5']);
    csRun($test, [['model', 'claude-opus-5-5', 'failed', 'pass', null]]);

    expect(app(LabCertification::class)->evaluate('charlotte', '0.4.0', CS_COMMIT)['certificate'])->toBeNull();
});

test('a cancelled lane does not count, even with both verdicts recorded mid-run', function () {
    $test = csSite('Bakery', ['claude-opus-5-5']);
    csRun($test, [['model', 'claude-opus-5-5', 'cancelled', 'pass', 'fail']]);

    expect(app(LabCertification::class)->evaluate('charlotte', '0.4.0', CS_COMMIT)['certificate'])->toBeNull();
});

test('a later structural failure is not outvoted by an earlier scored pass', function () {
    $test = csSite('Bakery', ['claude-opus-5-5']);
    csRun($test, [['model', 'claude-opus-5-5', 'failed', 'pass', 'fail']]);
    csRun($test, [['model', 'claude-opus-5-5', 'failed', 'fail', 'fail']]);

    expect(app(LabCertification::class)->evaluate('charlotte', '0.4.0', CS_COMMIT)['certificate'])->toBeNull();
});

test('claude-sonnet-5-only briefs leave the plan; one with references is certified on them', function () {
    $opus = csSite('Bakery', ['claude-sonnet-5', 'claude-opus-5-5']);
    $sonnetOnly = csSite('Law firm', ['claude-sonnet-5']);
    $withReferences = csSite('SaaS', ['claude-sonnet-5'], ['premium-v3']);
    csBenchmark('charlotte-website', [$opus, $sonnetOnly, $withReferences]);

    $opusRun = csRun($opus, [['model', 'claude-opus-5-5', 'failed', 'pass', 'fail']]);
    // Sonnet 5 lanes settle however they like; they are not charlotte's to pass.
    csRun($sonnetOnly, [['model', 'claude-sonnet-5', 'failed', 'fail', 'fail']]);
    $referenceRun = csRun($withReferences, [
        ['model', 'claude-sonnet-5', 'failed', 'fail', 'fail'],
        ['reference', 'premium-v3', 'unjudged', 'pass', 'unknown'],
    ]);

    $certification = app(LabCertification::class);
    $plan = array_map(static fn (array $i): string => $i['test']['key'], $certification->plan('charlotte')['tests']);
    expect($plan)->toBe([$opus['key'], $withReferences['key']]);

    $result = $certification->evaluate('charlotte', '0.4.0', CS_COMMIT);
    expect($result['refusals'])->toBe([])
        ->and($result['certificate']['tests'])->toBe([
            ['id' => $opus['key'], 'run_id' => $opusRun, 'result' => 'pass'],
            ['id' => $withReferences['key'], 'run_id' => $referenceRun, 'result' => 'pass'],
        ])
        // Only the Opus run was paid.
        ->and($result['certificate']['paid_runs'])->toBe(1);
});

test('a reference lane that failed structurally still refuses charlotte', function () {
    $opus = csSite('Bakery', ['claude-opus-5-5']);
    $withReferences = csSite('SaaS', ['claude-sonnet-5'], ['premium-v3']);
    csBenchmark('charlotte-website', [$opus, $withReferences]);
    csRun($opus, [['model', 'claude-opus-5-5', 'failed', 'pass', 'fail']]);
    csRun($withReferences, [['reference', 'premium-v3', 'failed', 'fail', 'unknown']]);

    $result = app(LabCertification::class)->evaluate('charlotte', '0.4.0', CS_COMMIT);
    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain("test {$withReferences['key']} (benchmark charlotte-website) failed");
});

test('a Sonnet 5 lane never stands in for the Opus lane of a brief that has both', function () {
    $test = csSite('Bakery', ['claude-sonnet-5', 'claude-opus-5-5']);
    csRun($test, [['model', 'claude-sonnet-5', 'clean', 'pass', 'pass']]);

    $result = app(LabCertification::class)->evaluate('charlotte', '0.4.0', CS_COMMIT);
    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain("test {$test['key']} never run on ".CS_COMMIT);
});

// ------------------------------------------------------------ CLI and UI parity

test('coverage, the CLI table and the certificates page show the scored bar and the excluded model', function () {
    $test = csSite('Bakery', ['claude-opus-5-5']);
    csRun($test, [['model', 'claude-opus-5-5', 'failed', 'pass', 'fail']]);

    $rows = collect((new CoverageReport(app(LabCertification::class)))->rows([]))->keyBy('package');
    expect($rows['charlotte']['judged'])->toBe('scored ('.CS_RULING.')')
        ->and($rows['charlotte']['model_lanes'])->toBe('counted (excludes claude-sonnet-5)')
        ->and($rows['fancy-cms']['model_lanes'])->toBe('excluded');

    expect(Artisan::call('lab:certify', ['--coverage' => true]))->toBe(0);
    expect(Artisan::output())->toMatch('/\|\s*charlotte\s*\|.*\|\s*scored \('.preg_quote(CS_RULING, '/').'\)\s*\|\s*counted \(excludes claude-sonnet-5\)\s*\|/');

    $props = $this->get('/records/certificates')->assertOk()->viewData('page')['props'];
    expect(collect($props['coverage'])->keyBy('package')['charlotte']['judged'])->toBe('scored ('.CS_RULING.')');
});
