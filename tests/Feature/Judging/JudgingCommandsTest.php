<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Artifacts\SiteCollector;
use App\Lab\Judging\Calibration\CalibrationRunner;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\Facades\Prism;
use Tests\Support\FakeJudgeGateway;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;

final class JudgingCommandsTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/flabs-judging-test-'.bin2hex(random_bytes(4));
        config(['judging.artifacts_root' => $this->tmp]);
        $this->app->instance(SiteCollector::class, new FakeSiteCollector);
        config(['judging.judges' => [
            'a1' => ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 512],
            'a2' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 512],
            'o1' => ['provider' => 'openai', 'model' => 'gpt-test-mini', 'family' => 'openai', 'temperature' => 0.0, 'max_tokens' => 512],
        ], 'judging.panels.mixed' => ['a1', 'a2', 'o1']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function point(): int
    {
        $this->artisan('judging:collect', ['--brief' => 'saas-landing-kit-v1', '--reference' => true])->assertExitCode(0);

        return (int) DB::table('judging_points')->max('id');
    }

    public function test_rubrics_lists_and_freezes_both_variants(): void
    {
        $this->artisan('judging:rubrics')->expectsOutputToContain('site-quality v1 anchored')->expectsOutputToContain('site-quality v1 deduction')->assertExitCode(0);
        $this->assertDatabaseCount('judging_rubric_versions', 2);
    }

    public function test_checklist_freezes_and_records_a_review(): void
    {
        $this->artisan('judging:checklist', ['brief' => 'saas-landing-kit-v1'])->expectsOutputToContain('unreviewed')->assertExitCode(0);
        $this->artisan('judging:checklist', ['brief' => 'saas-landing-kit-v1', '--reviewed-by' => 'owner@example.test'])->expectsOutputToContain('reviewed by owner@example.test')->assertExitCode(0);
    }

    public function test_collect_prints_every_gate_and_exits_zero_only_when_all_pass(): void
    {
        $this->artisan('judging:collect', ['--brief' => 'saas-landing-kit-v1', '--reference' => true])
            ->expectsOutputToContain('G1 pass')->expectsOutputToContain('G12 pass')->expectsOutputToContain('DONE')->assertExitCode(0);

        $this->app->instance(SiteCollector::class, new FakeSiteCollector(function (array &$e): void {
            $e['measures']['routes'][0]['vitals']['cls'] = 0.3;
        }));
        $this->artisan('judging:collect', ['--brief' => 'saas-landing-kit-v1', '--reference' => true])
            ->expectsOutputToContain('G11 fail')->expectsOutputToContain('NOT DONE')->assertExitCode(1);
    }

    public function test_defects_are_made_with_an_audit_trail(): void
    {
        $this->artisan('judging:defects', ['brief' => 'saas-landing-kit-v1', '--defect' => ['lorem-ipsum'], '--severity' => 'mild'])->assertExitCode(2);
        $this->artisan('judging:defects', ['brief' => 'saas-landing-kit-v1', '--defect' => ['lorem-ipsum', 'low-contrast'], '--by' => 'calibration', '--reason' => 'first corpus', '--collect' => true])
            ->expectsOutputToContain('lorem-ipsum mild')->expectsOutputToContain('low-contrast severe')->assertExitCode(0);
        $this->assertDatabaseCount('judging_defect_sites', 3);
        $this->assertSame(3, DB::table('judging_points')->where('subject_kind', 'defect')->count());
    }

    /**
     * Found on the first real purity run (2026-11-12): the clean reference already
     * failed G9 and G10, so every defect read as "impure". Purity is the change
     * against the clean reference, and a target already failing there is masked.
     */
    public function test_defect_purity_is_measured_against_the_clean_reference(): void
    {
        $this->app->instance(SiteCollector::class, new FakeSiteCollector(function (array &$e): void {
            $e['measures']['site']['sitemap'] = ['status' => 404, 'paths' => []];
        }));
        $this->artisan('judging:collect', ['--brief' => 'saas-landing-kit-v1', '--reference' => true])->assertExitCode(1);
        $this->artisan('judging:defects', ['brief' => 'saas-landing-kit-v1', '--defect' => ['lorem-ipsum'], '--severity' => 'mild', '--by' => 'c', '--reason' => 'r', '--collect' => true])
            ->expectsOutputToContain('newly failing vs the clean reference: none')->assertExitCode(0);
        $this->artisan('judging:defects', ['brief' => 'saas-landing-kit-v1', '--defect' => ['duplicate-title'], '--by' => 'c', '--reason' => 'r', '--collect' => true])
            ->expectsOutputToContain('MASKED: G10 already fails on the clean reference')->assertExitCode(0);
    }

    public function test_score_refuses_the_paid_gateway_without_an_approval_and_calls_nothing(): void
    {
        $point = $this->point();
        $fake = Prism::fake([]);
        $this->artisan('judging:score', ['point' => $point, '--judges' => 'a1,a2,o1', '--gateway' => 'harness'])
            ->expectsOutputToContain('Refused')->assertExitCode(2);
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('judging_passes', 0);
    }

    public function test_score_with_a_recording_logs_scores_and_prints_the_aggregate(): void
    {
        $point = $this->point();
        $recording = $this->tmp.'/recording.json';
        $records = [];
        foreach (['a1', 'a2', 'o1'] as $j) {
            foreach (['C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'C11'] as $c) {
                foreach (['/', '/pricing', '/signup', '/thanks', 'site'] as $u) {
                    $records["{$j}|{$c}|{$u}|*|*"] = ['structured' => ['score' => '0.75', 'reason' => 'recorded', 'evidence' => ['gates']], 'input_tokens' => 10, 'output_tokens' => 5, 'cost_usd' => 0.0, 'latency_ms' => 3, 'model_id' => 'recorded-model'];
                }
            }
            $records["{$j}|C1|site|*|*"] = ['structured' => ['items' => [['id' => 'semantic:1', 'verdict' => 'pass', 'reason' => 'r'], ['id' => 'semantic:2', 'verdict' => 'pass', 'reason' => 'r']], 'reason' => 'recorded', 'evidence' => ['gates']], 'model_id' => 'recorded-model'];
        }
        File::put($recording, json_encode($records));

        $this->artisan('judging:score', ['point' => $point, '--panel' => 'mixed', '--gateway' => 'recorded', '--recording' => $recording])
            ->expectsOutputToContain('C3')->expectsOutputToContain('Q ')->expectsOutputToContain('DONE')->assertExitCode(0);
        $this->assertSame(0, DB::table('judging_scores')->whereNotNull('error')->count());
        $this->assertSame('recorded', DB::table('judging_passes')->value('gateway'));
    }

    public function test_change_request_then_round_through_the_commands(): void
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('saas-landing-kit-v1');
        $lane = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1']], reviewPolicy: 'checks')['lanes'][0]['id'];
        $this->artisan('judging:collect', ['--lane' => $lane, '--round' => 0, '--site' => $this->siteFile()])->expectsOutputToContain('queued')->assertExitCode(2);
        DB::table('lab_lanes')->where('id', $lane)->update(['status' => 'clean']);
        $this->artisan('judging:collect', ['--lane' => $lane, '--round' => 0, '--site' => $this->siteFile()])->assertExitCode(0);
        File::put($this->tmp.'/cr.txt', "Add a pricing note.\nVerbatim, with a second line.");
        File::put($this->tmp.'/items.json', json_encode([['text' => 'A pricing note', 'targets' => ['C6'], 'predicate' => ['type' => 'text_present', 'route' => '/pricing', 'text' => 'pricing note']]]));
        $this->artisan('judging:change-request', ['lane' => $lane, 'round' => 1, '--tester' => 'owner', '--tester-kind' => 'human', '--text-file' => $this->tmp.'/cr.txt', '--items-file' => $this->tmp.'/items.json'])
            ->expectsOutputToContain('cr1:1')->assertExitCode(0);
        $this->assertSame("Add a pricing note.\nVerbatim, with a second line.", DB::table('judging_change_requests')->value('text'));
        $this->artisan('judging:collect', ['--lane' => $lane, '--round' => 1, '--site' => $this->siteFile()])->assertExitCode(0);
        $this->artisan('judging:round', ['lane' => $lane, 'round' => 1, '--judges' => 'a1,a2,o1', '--gateway' => 'harness'])->expectsOutputToContain('Refused')->assertExitCode(2);
    }

    public function test_estimate_prices_a_plan_from_the_ledger_prices_without_calling_anything(): void
    {
        $point = $this->point();
        $fake = Prism::fake([]);
        $this->artisan('judging:estimate', ['--points' => (string) $point, '--judges' => 'a1,a2', '--repeats' => 3])
            ->expectsOutputToContain('claude-haiku-5-5')->expectsOutputToContain('Total:')->assertExitCode(0);
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('judging_passes', 0);
    }

    public function test_select_recomputes_with_the_chance_corrected_statistics_and_estimate_projects_from_measured_calls(): void
    {
        $clean = $this->point();
        $this->artisan('judging:defects', ['brief' => 'saas-landing-kit-v1', '--defect' => ['lorem-ipsum'], '--severity' => 'mild', '--by' => 'c', '--reason' => 'r', '--collect' => true])->assertExitCode(0);
        $defect = (int) DB::table('judging_points')->max('id');
        config(['judging.judges.a1.line' => 'haiku', 'judging.judges.a2.line' => 'sonnet']);
        $cal = (new CalibrationRunner)->run([$clean, $defect], ['a1'], ['a2', 'a1'], ['anchored'], 2,
            new FakeJudgeGateway(fn () => 0.75), [], ['C6']);
        $fake = Prism::fake([]);

        $this->artisan('judging:select', ['calibration' => $cal['id'], '--recompute' => true])
            ->expectsOutputToContain('raw exact')->expectsOutputToContain('Krippendorff alpha (ordinal), every judge')->assertExitCode(0);
        $this->artisan('judging:estimate', ['--points' => "{$clean},{$defect}", '--judges' => 'a1', '--repeats' => 2, '--criteria' => 'C6',
            '--rubric-version' => 2, '--project-from' => $cal['id']])
            ->expectsOutputToContain('Projection learned from calibration')->expectsOutputToContain('projected $')->assertExitCode(0);
        $fake->assertCallCount(0);
    }

    private function siteFile(): string
    {
        $site = KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1'));
        File::ensureDirectoryExists($this->tmp);
        File::put($this->tmp.'/site.json', json_encode($site));

        return $this->tmp.'/site.json';
    }
}
