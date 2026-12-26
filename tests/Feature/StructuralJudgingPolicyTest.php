<?php

declare(strict_types=1);

use App\Lab\Certify\CertificateSigner;
use App\Lab\Certify\CertifiedPackages;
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
 * The owner's ruling (ForceTheQuestion q_37123c1a-e908-4139-b4ee-a2e3ef432db5,
 * 2026-11-12): fancy-cms is certified on STRUCTURAL checks plus the kit tests;
 * charlotte keeps the full (structural AND semantic) bar.
 *
 * So, when certifying fancy-cms, a covering lane counts as passed when its
 * structural outcome passed, whatever the semantic reviewer said. Certifying
 * charlotte from the very same lane still needs both. The policy is a recorded,
 * per-package entry citing the ruling, and every certificate says which policy
 * judged it.
 *
 * charlotte's half was superseded for certification on 2026-11-15
 * (q_f70eadc9): its model lanes pass when finished, structurally sound and
 * SCORED, whatever the score (CharlotteScoredPolicyTest). It is still never
 * judged structural: an unscored page refuses charlotte where it certifies
 * fancy-cms.
 */

uses(TestCase::class, RefreshDatabase::class);

const JP_COMMIT = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
const JP_RULING = 'q_37123c1a-e908-4139-b4ee-a2e3ef432db5';
// The label names every ruling the policy rests on: q_67be4e16 extended this one.
const JP_RULINGS = JP_RULING.', q_67be4e16-25d4-475f-bf7e-b661e505714a';

beforeEach(function () {
    // The migrations seed the built-in briefs; every case builds its own suite.
    DB::table('lab_lane_activities')->delete();
    DB::table('lab_lanes')->delete();
    DB::table('lab_runs')->delete();
    DB::table('lab_test_lanes')->delete();
    DB::table('lab_tests')->delete();
    DB::table('lab_benchmark_tests')->delete();
    DB::table('lab_benchmarks')->delete();
});

/**
 * An approved one-page site brief with a model lane (it covers charlotte, the
 * builder) and a reference lane (it covers fancy-cms, the writer: model lanes
 * never count toward fancy-cms, q_67be4e16, ModelLanesExcludedPolicyTest).
 */
function jpSite(string $title): array
{
    $tests = new LabTests;
    $test = $tests->draft(new TestSpec(lab: 'sites', title: $title, brief: 'b', structural: 's', semantic: 'm', kind: 'page'), 'operator');
    (new TestLanes)->replace($test['id'], [
        ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'],
        ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium-v3'],
    ]);
    $tests->requestApproval($test['id']);

    return $tests->approve($test['id']);
}

/**
 * A run whose model lane (fancy-cms + charlotte) and reference lane (fancy-cms)
 * both settled with these verdicts, at JP_COMMIT.
 */
function jpRun(array $test, string $status, ?string $structural, ?string $semantic): int
{
    $runId = DB::table('lab_runs')->insertGetId([
        'test_id' => $test['id'], 'lab' => $test['lab'], 'mode' => 'queue',
        'digest' => $test['digest'], 'lane_order' => '[]', 'state' => 'done',
        'review_policy' => 'model', 'started_at' => now(), 'finished_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    DB::table('lab_lanes')->insert([
        'run_id' => $runId,
        'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->where('builder', 'reference')->value('id'),
        'position' => 2, 'runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'premium-v3',
        'status' => $status,
        'structural_outcome' => $structural,
        'semantic_outcome' => $semantic,
        'used' => null,
        'stack' => json_encode(['runtime' => 'php', 'builder' => 'reference',
            'writer' => ['name' => 'particle-academy/fancy-cms', 'version' => 'v0.9.0', 'reference' => JP_COMMIT]]),
        'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    DB::table('lab_lanes')->insert([
        'run_id' => $runId,
        'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->where('builder', 'model')->value('id'),
        'position' => 1, 'runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5', 'reference' => null,
        'status' => $status,
        'structural_outcome' => $structural,
        'semantic_outcome' => $semantic,
        'used' => null,
        'stack' => json_encode(['runtime' => 'php',
            'writer' => ['name' => 'particle-academy/fancy-cms', 'version' => 'v0.9.0', 'reference' => JP_COMMIT],
            'builder' => ['name' => 'particle-academy/charlotte', 'version' => 'v0.4.0', 'reference' => JP_COMMIT]]),
        'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $runId;
}

// ------------------------------------------------------------------ the policy

test('the policy is recorded per package and cites the ruling', function () {
    expect(JudgingPolicy::for('fancy-cms'))->toMatchArray(['judged' => JudgingPolicy::STRUCTURAL, 'ruling' => JP_RULING])
        ->and(JudgingPolicy::for('charlotte'))->toMatchArray(['judged' => JudgingPolicy::SCORED, 'ruling' => 'q_f70eadc9-26a2-4fb1-850d-8a03812e4093'])
        ->and(JudgingPolicy::for('holy-sheet'))->toMatchArray(['judged' => JudgingPolicy::FULL, 'ruling' => null])
        ->and(JudgingPolicy::for('react-fancy'))->toMatchArray(['judged' => JudgingPolicy::FULL]);
});

test('every relaxed policy names an owner ruling, a date and a reason', function () {
    foreach (JudgingPolicy::all() as $package => $policy) {
        expect($policy['judged'])->toBeIn([JudgingPolicy::STRUCTURAL, JudgingPolicy::SCORED])
            ->and($policy['ruling'])->toMatch('/^q_[0-9a-f-]{36}$/')
            ->and($policy['decided'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
            ->and(trim($policy['reason']))->not->toBe('')
            // Keyed by repo name, like CertifiedPackages, so it cannot drift to a registry name.
            ->and($package)->toMatch('/^[a-z0-9-]+$/');
    }
    expect(array_keys(JudgingPolicy::all()))->toBe(['charlotte', 'fancy-cms']);
});

test('charlotte is never judged structural: its pages must also be scored', function () {
    expect(JudgingPolicy::for('charlotte')['judged'])->not->toBe(JudgingPolicy::STRUCTURAL)
        ->and(CertifiedPackages::find('charlotte'))->not->toBeNull();
});

// --------------------------------------------------------------- certification

test('fancy-cms certifies on a lane that passed structurally and failed semantically', function () {
    $test = jpSite('Bakery');
    $runId = jpRun($test, 'failed', 'pass', 'fail');

    $result = app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', JP_COMMIT);

    expect($result['refusals'])->toBe([])
        ->and($result['certificate']['judged'])->toBe('structural')
        ->and($result['certificate']['judged_ruling'])->toBe(JP_RULING)
        ->and($result['certificate']['tests'])->toBe([['id' => $test['key'], 'run_id' => $runId, 'result' => 'pass']]);
});

test('fancy-cms certifies on a structural pass the semantic reviewer could not judge', function () {
    $test = jpSite('Bakery');
    jpRun($test, 'unjudged', 'pass', 'unknown');

    expect(app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', JP_COMMIT)['refusals'])->toBe([]);
});

test('charlotte is refused on the very lane the reviewer could not judge: it needs a score', function () {
    $test = jpSite('Bakery');
    jpRun($test, 'unjudged', 'pass', 'unknown');

    $result = app(LabCertification::class)->evaluate('charlotte', '0.4.0', JP_COMMIT);

    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain("test {$test['key']} failed on ".JP_COMMIT);
});

test('fancy-cms is still refused when the structural outcome failed', function () {
    $test = jpSite('Bakery');
    jpRun($test, 'failed', 'fail', 'pass');

    $result = app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', JP_COMMIT);

    expect($result['certificate'])->toBeNull()
        ->and(implode("\n", $result['refusals']))->toContain("test {$test['key']} failed on ".JP_COMMIT)
        ->and(implode("\n", $result['refusals']))->toContain('structural');
});

test('fancy-cms is refused when the structural outcome was never recorded', function () {
    $test = jpSite('Bakery');
    jpRun($test, 'unjudged', null, 'pass');

    expect(app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', JP_COMMIT)['certificate'])->toBeNull();
});

test('a cancelled lane does not count, even with a structural pass recorded mid-run', function () {
    // RunLaneJob shows a verdict on the row as soon as it is known; a lane
    // cancelled after that never settled, and its run did not finish.
    $test = jpSite('Bakery');
    jpRun($test, 'cancelled', 'pass', null);

    expect(app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', JP_COMMIT)['certificate'])->toBeNull();
});

test('a later structural failure is not outvoted by an earlier structural pass', function () {
    $test = jpSite('Bakery');
    jpRun($test, 'failed', 'pass', 'fail');
    jpRun($test, 'failed', 'fail', 'fail');

    expect(app(LabCertification::class)->evaluate('fancy-cms', '0.9.0', JP_COMMIT)['certificate'])->toBeNull();
});

test('a charlotte certificate records judged scored and its ruling', function () {
    $test = jpSite('Bakery');
    jpRun($test, 'clean', 'pass', 'pass');

    $cert = app(LabCertification::class)->evaluate('charlotte', '0.4.0', JP_COMMIT)['certificate'];

    expect($cert['judged'])->toBe('scored')
        ->and($cert['judged_ruling'])->toBe('q_f70eadc9-26a2-4fb1-850d-8a03812e4093');
});

// ------------------------------------------------------------ CLI and UI parity

test('the coverage rows, the CLI table and the certificates page all show the policy', function () {
    $test = jpSite('Bakery');
    jpRun($test, 'failed', 'pass', 'fail');

    $rows = collect((new CoverageReport(app(LabCertification::class)))->rows([]))->keyBy('package');
    expect($rows['fancy-cms']['judged'])->toBe('structural ('.JP_RULINGS.')')
        ->and($rows['charlotte']['judged'])->toBe('scored (q_f70eadc9-26a2-4fb1-850d-8a03812e4093)');

    // A local bare repo stands in for lab-certificates: nothing reaches GitHub.
    $remote = new LabCertificateRemote(storage_path('framework/testing/jp-certs-'.bin2hex(random_bytes(4))));
    $dir = $remote->clone;

    try {
        expect(Artisan::call('lab:certify', ['--coverage' => true]))->toBe(0);
        $cli = Artisan::output();
        expect($cli)->toContain('judged')
            ->and($cli)->toMatch('/\|\s*fancy-cms\s*\|.*\|\s*structural \('.preg_quote(JP_RULINGS, '/').'\)\s*\|/')
            ->and($cli)->toMatch('/\|\s*charlotte\s*\|.*\|\s*scored \(q_f70eadc9-26a2-4fb1-850d-8a03812e4093\)\s*\|/');

        // A structurally judged certificate and one written before the policy existed.
        $pair = sodium_crypto_sign_keypair();
        $signer = CertificateSigner::fromSecretKey(sodium_crypto_sign_secretkey($pair));
        $base = ['v' => 1, 'ecosystem' => 'packagist', 'commit' => JP_COMMIT, 'lab_commit' => JP_COMMIT, 'benchmarks' => [], 'tests' => [], 'known_red' => [], 'paid_runs' => 0, 'issued_at' => '2026-11-12T00:00:00Z'];
        File::ensureDirectoryExists($dir.'/fancy-cms');
        File::put($dir.'/fancy-cms/0.9.0.json', json_encode($signer->sign($base + ['package' => 'fancy-cms', 'version' => '0.9.0', 'judged' => 'structural', 'judged_ruling' => JP_RULING])));
        File::put($dir.'/fancy-cms/0.8.0.json', json_encode($signer->sign($base + ['package' => 'fancy-cms', 'version' => '0.8.0'])));

        $certs = collect((new CertificateLedger)->present()['certificates'])->keyBy('version');
        expect($certs['0.9.0']['judged'])->toBe('structural')
            ->and($certs['0.9.0']['judged_ruling'])->toBe(JP_RULING)
            // Before the policy existed every certificate was judged on both verdicts.
            ->and($certs['0.8.0']['judged'])->toBe('full')
            ->and($certs['0.8.0']['judged_recorded'])->toBeFalse();

        $props = $this->get('/records/certificates')->assertOk()->viewData('page')['props'];
        expect(collect($props['coverage'])->keyBy('package')['fancy-cms']['judged'])->toBe('structural ('.JP_RULINGS.')')
            ->and(collect($props['certificates'])->keyBy('version')['0.9.0']['judged'])->toBe('structural');
    } finally {
        $remote->remove();
    }
});
