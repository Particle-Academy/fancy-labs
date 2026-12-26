<?php

declare(strict_types=1);

use App\Lab\Certify\JudgingPolicy;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\Specimens;
use App\Lab\Lanes\TestLanes;
use App\Lab\Sites\ImageReferencePagesV3;
use App\Lab\Sites\ReferencePages;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * A specimen is a reference page with a defect PLANTED in it (ReferencePages::
 * specimens), there to prove a check catches that defect. So a specimen lane
 * PASSES when exactly its planted defect is caught and nothing else is:
 *
 * - it fails if any other structural check fires (the page broke elsewhere);
 * - it fails if its planted check did NOT fire (the check missed it);
 * - a specimen whose plant is semantic-only (an invented or a missing fact)
 *   counts on its structural verdict under the structural policy, and under
 *   the full policy also needs the reviewer to have caught its gate.
 *
 * This is how a specimen is scored for EVERY package. A positive reference
 * (premium, plain) and every other lane are judged as before.
 */

uses(TestCase::class, RefreshDatabase::class);

const SP_COMMIT = 'c1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

beforeEach(function () {
    DB::table('lab_lane_activities')->delete();
    DB::table('lab_lanes')->delete();
    DB::table('lab_runs')->delete();
    DB::table('lab_test_lanes')->delete();
    DB::table('lab_tests')->delete();
    DB::table('lab_benchmark_tests')->delete();
    DB::table('lab_benchmarks')->delete();
});

/** @param list<string> $references */
function spSite(array $references): array
{
    $tests = new LabTests;
    $test = $tests->draft(new TestSpec(lab: 'sites', title: 'SaaS', brief: 'b', structural: 's', semantic: 'm', kind: 'page'), 'operator');
    (new TestLanes)->replace($test['id'], array_map(static fn (string $r): array => ['runtime' => 'php', 'builder' => 'reference', 'reference' => $r], $references));
    $tests->requestApproval($test['id']);

    return $tests->approve($test['id']);
}

function spError(string $code): array
{
    return ['code' => $code, 'severity' => 'error', 'message' => "{$code} fired"];
}

/**
 * One finished run of reference lanes. reference => [status, structural, error codes, semantic, gates hit].
 *
 * @param  array<string, array{0:string,1:?string,2?:list<string>,3?:?string,4?:list<string>}>  $lanes
 */
function spRun(array $test, array $lanes): int
{
    $runId = DB::table('lab_runs')->insertGetId([
        'test_id' => $test['id'], 'lab' => $test['lab'], 'mode' => 'queue',
        'digest' => $test['digest'], 'lane_order' => '[]', 'state' => 'done',
        'review_policy' => 'checks', 'started_at' => now(), 'finished_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $position = 0;
    foreach ($lanes as $reference => $lane) {
        [$status, $structural] = $lane;
        $checks = array_map('spError', $lane[2] ?? []);
        // A semantic-only plant is a warning, never a structural failure.
        $checks[] = ['code' => 'unsupported_claim', 'severity' => 'warning', 'message' => 'a warning'];
        DB::table('lab_lanes')->insert([
            'run_id' => $runId,
            'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->where('reference', $reference)->value('id'),
            'position' => ++$position, 'runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $reference,
            'status' => $status, 'structural_outcome' => $structural, 'semantic_outcome' => $lane[3] ?? 'unknown',
            'used' => null,
            'stack' => json_encode(['runtime' => 'php', 'builder' => 'reference',
                'writer' => ['name' => 'particle-academy/fancy-cms', 'version' => 'v0.9.0', 'reference' => SP_COMMIT]]),
            'report' => json_encode(['checks' => $checks, 'site' => ['gates_hit' => $lane[4] ?? []]]),
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $runId;
}

/** Every v3 reference lane caught exactly what it should: the run 421 shape. */
function spGreen(): array
{
    return [
        'premium-v3' => ['unjudged', 'pass'],
        'plain-v3' => ['unjudged', 'pass'],
        'mobile-overflow-v3' => ['failed', 'fail', ['mobile_overflow']],
        'low-contrast-v3' => ['failed', 'fail', ['contrast', 'contrast']],
        'invented-fact-v3' => ['failed', 'fail', ['unsupported_claim']],
        'missing-fact-v3' => ['unjudged', 'pass'],
        'broken-hierarchy-v3' => ['failed', 'fail', ['h1_count', 'heading_skip']],
        'missing-alt-v3' => ['failed', 'fail', ['image_alt']],
    ];
}

function spEvaluate(array $lanes): array
{
    $test = spSite(array_keys($lanes));
    spRun($test, $lanes);

    return app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', SP_COMMIT) + ['test' => $test];
}

// ---------------------------------------------------------- what is planted

test('every specimen records the structural checks its plant trips', function () {
    $expected = [
        'mobile-overflow' => ['mobile_overflow'], 'low-contrast' => ['contrast'],
        // invented-fact is structural since run 573 (Charlotte's unsupported_claim).
        'invented-fact' => ['unsupported_claim'], 'missing-fact' => [],
        'broken-hierarchy' => ['h1_count', 'heading_skip'], 'missing-alt' => ['image_alt'],
    ];
    foreach (ReferencePages::specimens(true) as $name => $specimen) {
        expect($specimen['trips'])->toBe($expected[$name]);
    }
    expect(array_keys(ImageReferencePagesV3::specimens()))->toBe(array_keys($expected));
});

test('a specimen lane is recognised in every version; a positive reference or a kit lane is not one', function () {
    expect(Specimens::planted('sites', 'reference', 'low-contrast-v3'))->toMatchArray(['name' => 'low-contrast', 'trips' => ['contrast']])
        ->and(Specimens::planted('sites', 'reference', 'missing-alt-v2'))->toMatchArray(['name' => 'missing-alt', 'trips' => ['image_alt']])
        ->and(Specimens::planted('sites', 'reference', 'invented-fact'))->toMatchArray(['trips' => ['unsupported_claim'], 'gate' => 'invented_fact'])
        ->and(Specimens::planted('sites', 'reference', 'missing-fact-v2'))->toMatchArray(['trips' => [], 'gate' => 'missing_required_fact'])
        ->and(Specimens::planted('sites', 'reference', 'premium-v3'))->toBeNull()
        ->and(Specimens::planted('sites', 'reference', 'kit-v1'))->toBeNull()
        ->and(Specimens::planted('sites', 'model', null))->toBeNull()
        ->and(Specimens::planted('documents', 'reference', 'low-contrast-v3'))->toBeNull();
});

// --------------------------------------------------------------- certification

test('fancy-cms certifies when every specimen caught exactly its planted defect', function () {
    $result = spEvaluate(spGreen());

    expect($result['refusals'])->toBe([])
        ->and($result['certificate']['tests'][0]['id'])->toBe($result['test']['key']);
});

test('a specimen that ALSO fails on a check it did not plant fails', function () {
    $lanes = spGreen();
    $lanes['low-contrast-v3'] = ['failed', 'fail', ['contrast', 'image_alt']];
    $result = spEvaluate($lanes);

    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain('low-contrast-v3')
        ->and(implode("\n", $result['refusals']))->toContain('image_alt');
});

test('a specimen that passed when its plant should have failed it fails: the check missed it', function () {
    $lanes = spGreen();
    $lanes['missing-alt-v3'] = ['unjudged', 'pass'];
    $result = spEvaluate($lanes);

    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain('missing-alt-v3')
        ->and(implode("\n", $result['refusals']))->toContain('missed');
});

test('a specimen that catches only part of its plant fails', function () {
    $lanes = spGreen();
    $lanes['broken-hierarchy-v3'] = ['failed', 'fail', ['h1_count']];

    expect(spEvaluate($lanes)['certificate'])->toBeNull();
});

test('a semantic-only specimen that fails structurally fails', function () {
    $lanes = spGreen();
    $lanes['missing-fact-v3'] = ['failed', 'fail', ['contrast']];
    $result = spEvaluate($lanes);

    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain('missing-fact-v3');
});

test('the invented-fact specimen that passes structurally fails: unsupported_claim missed its price', function () {
    $lanes = spGreen();
    $lanes['invented-fact-v3'] = ['unjudged', 'pass'];
    $result = spEvaluate($lanes);

    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain('invented-fact-v3')
        ->and(implode("\n", $result['refusals']))->toContain('unsupported_claim');
});

test('a cancelled specimen does not count, even with the right structural failure recorded', function () {
    $lanes = spGreen();
    $lanes['mobile-overflow-v3'] = ['cancelled', 'fail', ['mobile_overflow']];

    expect(spEvaluate($lanes)['certificate'])->toBeNull();
});

test('a positive reference that fails structurally still refuses', function () {
    $lanes = spGreen();
    $lanes['premium-v3'] = ['failed', 'fail', ['contrast']];

    expect(spEvaluate($lanes)['certificate'])->toBeNull();
});

// ----------------------------------------------------------- every package

test('under the full policy a structural specimen is scored the same way, whatever the reviewer said', function () {
    $plant = Specimens::planted('sites', 'reference', 'low-contrast-v3');
    $lane = fn (string $status, string $structural, array $codes, string $semantic = 'fail', array $gates = []): array => [
        'status' => $status, 'structural' => $structural, 'semantic' => $semantic, 'errors' => $codes, 'gates_hit' => $gates, 'specimen' => $plant, 'builder' => 'reference', 'reference' => 'low-contrast-v3',
    ];

    expect(JudgingPolicy::passes('holy-sheet', $lane('failed', 'fail', ['contrast'])))->toBeTrue()
        ->and(JudgingPolicy::passes('holy-sheet', $lane('failed', 'fail', ['contrast', 'h1_count'])))->toBeFalse()
        ->and(JudgingPolicy::passes('holy-sheet', $lane('clean', 'pass', [], 'pass')))->toBeFalse();
});

test('under the full policy a semantic-only specimen also needs the reviewer to catch its gate', function () {
    $plant = Specimens::planted('sites', 'reference', 'missing-fact-v3');
    $lane = fn (string $status, string $semantic, array $gates): array => [
        'status' => $status, 'structural' => 'pass', 'semantic' => $semantic, 'errors' => [], 'gates_hit' => $gates, 'specimen' => $plant, 'builder' => 'reference', 'reference' => 'missing-fact-v3',
    ];

    expect(JudgingPolicy::passes('holy-sheet', $lane('failed', 'fail', ['missing_required_fact'])))->toBeTrue()
        // The reviewer passed a page missing the quote and the 12,000 figure: it missed the plant.
        ->and(JudgingPolicy::passes('holy-sheet', $lane('clean', 'pass', [])))->toBeFalse()
        ->and(JudgingPolicy::passes('holy-sheet', $lane('unjudged', 'unknown', [])))->toBeFalse()
        // fancy-cms (structural) counts it on the structural verdict alone.
        ->and(JudgingPolicy::passes('fancy-cms', $lane('unjudged', 'unknown', [])))->toBeTrue();
});
