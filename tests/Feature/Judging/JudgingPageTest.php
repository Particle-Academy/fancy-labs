<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Calibration\CalibrationRunner;
use App\Lab\Judging\Calibration\DefectSites;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Prism\Prism\Facades\Prism;
use Tests\Support\FakeJudgeGateway;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;

final class JudgingPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['judging.artifacts_root' => sys_get_temp_dir().'/flabs-judging-test-'.bin2hex(random_bytes(4))]);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory((string) config('judging.artifacts_root'));
        parent::tearDown();
    }

    private function lane(): int
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('saas-landing-kit-v1');

        return (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1']], reviewPolicy: 'checks')['lanes'][0]['id'];
    }

    public function test_the_page_shows_three_scoring_points_and_never_spends(): void
    {
        $lane = $this->lane();
        (new ScoringPoints(new FakeSiteCollector))->create('saas-landing-kit-v1', KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1')), ['kind' => 'lane', 'lane_id' => $lane, 'round' => 0]);
        $fake = Prism::fake([]);

        $this->get("/judging/lanes/{$lane}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Judging')
            ->where('lane.id', $lane)
            ->has('columns', 3)
            ->where('columns.0.label', 'DONE')
            ->where('columns.0.point.done', true)
            ->has('columns.0.point.gates', 12)
            ->where('columns.1.point', null)
            ->where('next_request.round', 1)
            ->where('next_request.open', true));
        $this->getJson("/lab/judging/lanes/{$lane}")->assertOk()->assertJsonPath('columns.2.label', 'After round 2');
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('judging_passes', 0);
    }

    public function test_a_change_request_is_submitted_verbatim_through_the_api(): void
    {
        $lane = $this->lane();
        (new ScoringPoints(new FakeSiteCollector))->create('saas-landing-kit-v1', KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1')), ['kind' => 'lane', 'lane_id' => $lane, 'round' => 0]);
        $text = "  Make the hero warmer.  \n\nKeep the prices.  ";

        $this->postJson("/lab/judging/lanes/{$lane}/change-requests", ['round' => 1, 'tester_kind' => 'human', 'text' => $text,
            'items' => [['text' => 'Warmer hero', 'targets' => ['C7']]]])->assertCreated()->assertJsonPath('change_request.items.0.id', 'cr1:1');
        $this->assertSame($text, DB::table('judging_change_requests')->value('text'), 'stored byte for byte, leading and trailing spaces included');
        $this->assertSame('owner@example.test', DB::table('judging_change_requests')->value('tester'));

        $this->postJson("/lab/judging/lanes/{$lane}/change-requests", ['round' => 1, 'tester_kind' => 'human', 'text' => 'again',
            'items' => [['text' => 'x']]])->assertStatus(422)->assertJsonPath('error', "Round 1 of lane {$lane} already has its change request.");
    }

    public function test_the_judging_index_shows_calibrations_with_their_selection_and_spend(): void
    {
        $points = new ScoringPoints(new FakeSiteCollector);
        $clean = $points->create('saas-landing-kit-v1', KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1')), ['kind' => 'reference']);
        $site = (new DefectSites)->create('saas-landing-kit-v1', 'lorem-ipsum', 'mild', 't', 'r');
        $defect = $points->create('saas-landing-kit-v1', $site['site'], ['kind' => 'defect', 'defect_site_id' => $site['id']]);
        config(['judging.judges' => [
            'small' => ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'family' => 'anthropic', 'line' => 'haiku', 'max_tokens' => 512],
            'big1' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'family' => 'anthropic', 'line' => 'sonnet', 'max_tokens' => 512],
            'big2' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'family' => 'anthropic', 'line' => 'opus', 'max_tokens' => 512],
        ]]);
        $cal = (new CalibrationRunner)->run([$clean['id'], $defect['id']], ['small'], ['big1', 'big2'], ['anchored'], 2,
            new FakeJudgeGateway(fn ($c) => str_contains($c->prompt, 'Lorem ipsum') ? 0.25 : 0.75), [], ['C6']);

        $this->get('/judging')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('JudgingIndex')
            ->where('calibrations.0.id', $cal['id'])
            ->where('calibrations.0.criteria', ['C6'])
            ->where('calibrations.0.family_rule.granularity', 'model_line')
            ->where('calibrations.0.selection.C6.selected', 'small')
            ->where('calibrations.0.spent_usd', 0)
            ->where('calibrations.0.error', null)
            ->has('calibrations.0.metrics.small.C6')
            ->has('calibrations.0.metrics.small.C6.raw_exact')
            ->has('calibrations.0.panel.C6.alpha')
            ->has('points', 2));
    }

    public function test_an_unknown_lane_is_a_404(): void
    {
        $this->get('/judging/lanes/999999')->assertNotFound();
        $this->getJson('/lab/judging/lanes/999999')->assertNotFound();
    }
}
