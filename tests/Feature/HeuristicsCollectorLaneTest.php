<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\LaneNpmPackages;
use App\Lab\Heuristics\CollectorBrief;
use App\Lab\Heuristics\CollectorChecks;
use App\Lab\Heuristics\CollectorConformance;
use App\Lab\Heuristics\CollectorFixture;
use App\Lab\Heuristics\CollectorPackages;
use App\Lab\Heuristics\CollectorRunner;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CollectorEvidence;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class HeuristicsCollectorLaneTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_collector_has_one_explicit_zero_paid_candidate_lane(): void
    {
        $test = (new LabTests)->findBySlug('heuristics-collector-v1');
        $this->assertNotNull($test);
        $this->assertSame(['sites', 'heuristics-collector', 'awaiting_approval'], [$test['lab'], $test['kind'], $test['status']]);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, CollectorRunner::REFERENCE], array_map(fn ($key) => $lanes[0][$key], ['runtime', 'builder', 'model', 'reference']));
        $this->assertSame([], LaneCatalog::errors($lanes[0], $test));
        $this->assertNotEmpty(LaneCatalog::errors(array_replace($lanes[0], ['model' => 'claude-sonnet-5']), $test));
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-heuristics-js', 'repo' => 'fancy-heuristics-js'], (new CandidateInstaller)->resolve('fancy-heuristics-js'));
        $this->assertSame(['fancy-heuristics-js'], BenchmarkCandidates::declared('heuristics-collector'));
        $this->assertNull(LaneNpmPackages::find('fancy-heuristics-js'), 'A browser fixture is not a document writer or flow engine.');
        $this->assertTrue((new CoverageApplicability)->assess('fancy-heuristics-js', $test, $lanes)['can_load']);
        $this->assertFalse((new CoverageApplicability)->assess('fancy-heuristics', $test, $lanes)['can_load']);
        $before = DB::table('lab_tests')->orderBy('id')->get()->toJson();
        (require database_path('migrations/2026_12_25_000200_add_heuristics_collector_test.php'))->up();
        $this->assertSame($before, DB::table('lab_tests')->orderBy('id')->get()->toJson());
    }

    public function test_an_empty_or_self_attested_capture_cannot_pass(): void
    {
        $judged = CollectorChecks::evaluate(['ok' => true, 'checks' => array_fill(0, 6, true)], []);
        $this->assertNotEmpty($judged['failures']);
        $this->assertContains('instrument', array_column($judged['failures'], 'check'));
    }

    public function test_both_real_browser_builds_and_exact_commit_are_required(): void
    {
        $this->assertFalse(CollectorChecks::measured(['npm' => ['executed' => true], 'script' => ['executed' => true]], ['commit' => str_repeat('a', 40)]));
    }

    public function test_all_raw_body_and_stored_row_controls_pass(): void
    {
        [$result, $fixture] = CollectorEvidence::control();
        $judged = CollectorChecks::evaluate($result, $fixture);
        $this->assertSame([], $judged['failures']);
        $this->assertCount(22, $judged['steps']);
    }

    public function test_certification_requires_the_collector_reference_before_its_first_run(): void
    {
        $tests = new LabTests;
        $test = $tests->findBySlug(CollectorRunner::REFERENCE);
        $tests->approve($test['id']);
        $plan = (new LabCertification)->plan(CollectorPackages::REPO);
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
    }

    public function test_the_browser_row_amendment_keeps_the_approved_history_and_requests_a_new_approval(): void
    {
        $tests = new LabTests;
        $current = $tests->findBySlug(CollectorRunner::REFERENCE);
        $spec = LabTests::specOf($current);
        $tests->delete($current['id']);
        $legacy = new TestSpec(lab: $spec->lab, title: $spec->title, brief: $spec->brief,
            structural: str_replace("\n".CollectorConformance::REQUIREMENT, '', $spec->structural),
            semantic: '', kind: $spec->kind);
        $previous = $tests->draft($legacy, 'test');
        DB::table('lab_tests')->where('id', $previous['id'])->update(['slug' => CollectorRunner::REFERENCE]);
        $tests->requestApproval($previous['id']);
        $previous = $tests->approveAsAgent($previous['id'], 'test', 'Previous zero-paid consumer');
        $migration = require database_path('migrations/2026_12_26_000900_amend_collector_browser_conformance.php');
        $migration->up();
        $revised = $tests->findBySlug(CollectorRunner::REFERENCE);
        $this->assertNotSame($previous['id'], $revised['id']);
        $this->assertSame('superseded', $tests->find($previous['id'])['status']);
        $this->assertSame($previous['digest'], $tests->find($previous['id'])['digest']);
        $this->assertSame('', $tests->find($previous['id'])['semantic']);
        $this->assertSame('awaiting_approval', $revised['status']);
        $this->assertSame(CollectorBrief::get()['structural'], $revised['structural']);
        $this->assertSame(CollectorBrief::get()['semantic'], $revised['semantic']);
        $migration->up();
        $this->assertSame($revised['id'], $tests->findBySlug(CollectorRunner::REFERENCE)['id']);
    }

    public function test_the_exact_candidate_artifact_is_verified_and_never_repaired(): void
    {
        $root = storage_path('framework/testing/collector-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root.'/candidates');
        $this->beforeApplicationDestroyed(static fn () => File::deleteDirectory($root));
        config(['lab.heuristics_collector.root' => $root, 'lab.certify.candidates' => $root.'/registry.json']);
        $pack = NpmPackFixture::make($root.'/candidates/collector.tgz', CollectorPackages::NAME, '0.5.0',
            ['dist/index.js' => 'export const control = true;']);
        $entry = ['name' => CollectorPackages::NAME, 'ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'commit' => str_repeat('a', 40),
            'version' => '0.5.0', 'integrity' => $pack['integrity'], 'tarball' => $root.'/candidates/collector.tgz'];
        $entry['artifact'] = (new FixtureCandidateHistory($root.'/candidates'))->snapshot($entry);
        $registry = json_encode([CollectorPackages::REPO => $entry], JSON_THROW_ON_ERROR);
        File::put($root.'/registry.json', $registry);
        $this->assertSame($entry, CollectorFixture::selected());
        File::append($entry['tarball'], 'changed');
        try {
            CollectorFixture::selected();
            $this->fail('Changed candidate bytes earned selection.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('changed', $error->getMessage());
        }
        $this->assertSame($registry, File::get($root.'/registry.json'));
        $this->assertStringEndsWith('changed', File::get($entry['tarball']));
    }

    #[DataProvider('defects')]
    public function test_a_planted_defect_fails_its_specific_control(string $defect, string $check): void
    {
        [$result, $fixture] = CollectorEvidence::control();
        switch ($defect) {
            case 'denied sends': $result['variants']['npm']['consent']['denied_requests'][] = ['body' => '{}'];
                break;
            case 'wrong stored name': $result['variants']['npm']['consent']['events'][1]['name'] = 'ui.view';
                break;
            case 'wire name wrong': $result['variants']['npm']['consent']['requests'][0]['body'] = '{}';
                break;
            case 'token navigation collapsed': array_pop($result['variants']['npm']['navigation']['events']);
                break;
            case 'raw wire token': $result['variants']['npm']['privacy']['requests'][0]['body'] .= 'MadeUpToken123456789';
                break;
            case 'raw stored token': $result['variants']['npm']['privacy']['events'][0]['path'] = '/reset-password/MadeUpToken123456789';
                break;
            case 'referrer not real': $result['variants']['npm']['privacy']['observed_referrer'] = '';
                break;
            case 'excluded sends': $result['variants']['npm']['exclusions']['denied_requests'][] = ['body' => '{}'];
                break;
            case 'excluded referrer leaks': $result['variants']['npm']['exclusions']['sessions'][0]['referrer'] .= 'opaque';
                break;
            case 'throw sends': $result['variants']['npm']['throwing']['requests'][] = ['body' => '{}'];
                break;
            case 'false still redacts': $result['variants']['npm']['disabled']['requests'][0]['body'] = '{}';
                break;
            case 'script unused': unset($result['measurements']['script']);
                break;
            case 'root evaluation only': $result['measurements']['npm']['modules']['dist/index.js']['functions'][0]['functionName'] = '';
                break;
            case 'wrong source bytes': $result['measurements']['npm']['modules']['dist/index.js']['sha256'] = str_repeat('d', 64);
                break;
            case 'wrong commit': $result['candidate']['commit'] = str_repeat('e', 40);
                break;
            case 'script import': $fixture['script_has_import'] = true;
                break;
            case 'nonzero exit': break;
            default: $this->fail('Unknown planted defect');
        }
        $judged = CollectorChecks::evaluate($result, $fixture, $defect === 'nonzero exit' ? 1 : 0);
        $this->assertContains($check, array_column($judged['failures'], 'check'));
    }

    public static function defects(): array
    {
        $out = [];
        foreach (['denied sends' => 'npm.consent', 'wrong stored name' => 'npm.consent', 'wire name wrong' => 'npm.consent',
            'token navigation collapsed' => 'npm.navigation', 'raw wire token' => 'npm.privacy', 'raw stored token' => 'npm.privacy', 'referrer not real' => 'npm.privacy',
            'excluded sends' => 'npm.exclusions', 'excluded referrer leaks' => 'npm.exclusions', 'throw sends' => 'npm.policy', 'false still redacts' => 'npm.policy',
            'script unused' => 'instrument', 'root evaluation only' => 'instrument', 'wrong source bytes' => 'instrument', 'wrong commit' => 'instrument',
            'script import' => 'instrument', 'nonzero exit' => 'instrument'] as $defect => $check) {
            $out[$defect] = [$defect, $check];
        }

        return $out;
    }
}
