<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ImageReferencePagesV3;
use App\Lab\Sites\ReferenceTarget;
use App\Lab\Sites\SiteRunReport;
use App\Lab\Sites\SiteVerdict;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Verdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Modes\ModeRegistry;
use Tests\TestCase;

/**
 * Charlotte's quality target is the premium reference's running average, by the
 * same judge (owner q_940013cf, 2026-11-15). It is computed
 * from stored reference scores, never typed in, and a changed reference document
 * or a changed judge starts the average again.
 */
final class ReferenceTargetTest extends TestCase
{
    use RefreshDatabase;

    private const JUDGE = 'claude-sonnet-5-5';

    private int $testId;

    public function test_the_ruling_keeps_its_policy_reference_without_an_inbox_identifier(): void
    {
        $this->assertStringContainsString('q_940013cf', ReferenceTarget::RULING);
        $this->assertStringNotContainsString('msg_', ReferenceTarget::RULING);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['lab.site_reviewer_model' => self::JUDGE]);
        $this->testId = (int) (new LabTests)->findBySlug('saas-landing-site')['id'];
    }

    /** Dimensions whose weighted score is exactly $score (every dimension equal except visual). */
    private function dims(int $visual, int $others): array
    {
        return ['brief_fit' => $others, 'visual_design' => $visual, 'responsive' => $others, 'accessibility' => $others, 'editability' => $others];
    }

    private function site(array $dims, array $gates = [], ?string $model = self::JUDGE, bool $judged = true, ?string $fingerprint = null): array
    {
        $verdict = SiteVerdict::judged($dims, $gates, [], 'summary');

        return array_filter([
            'judged' => $judged, 'score' => $judged ? $verdict->score() : null, 'professional' => $judged ? $verdict->professional() : null,
            'dimensions' => $judged ? $dims : [], 'gates_hit' => $gates, 'review_model' => $model,
            'review_prompt_sha256' => $fingerprint,
        ], static fn ($v): bool => $v !== null);
    }

    /** One finished lane in its own sites run; returns [runId, laneId]. */
    private function lane(?string $reference, array $site, ?array $doc = null, bool $siteAsString = false, string $builder = 'reference'): array
    {
        $runId = (int) DB::table('lab_runs')->insertGetId(['test_id' => $this->testId, 'lab' => 'sites', 'digest' => str_repeat('a', 64),
            'lane_order' => '[]', 'state' => 'done', 'created_at' => now(), 'updated_at' => now()]);
        $report = ['kind' => 'site', 'site' => $siteAsString ? json_encode($site) : $site];
        $laneId = (int) DB::table('lab_lanes')->insertGetId(['run_id' => $runId, 'position' => 0, 'runtime' => 'php', 'harness' => 'php',
            'provider' => 'anthropic', 'model' => $builder === 'model' ? 'claude-opus-5-5' : '', 'builder' => $builder, 'reference' => $reference,
            'status' => 'failed', 'report' => json_encode($report), 'created_at' => now(), 'updated_at' => now()]);
        if ($doc !== null) {
            DB::table('site_pages')->insert(['lane_id' => $laneId, 'session_json' => '{}', 'document_json' => json_encode($doc),
                'finished_document_json' => json_encode($doc), 'created_at' => now(), 'updated_at' => now()]);
        }

        return [$runId, $laneId];
    }

    private function premium(): array
    {
        return ImageReferencePagesV3::document(ReferenceTarget::REFERENCE);
    }

    /** The run-138 shape: three judgments of today's premium-v3 document. */
    private function seedCurrentReference(): array
    {
        $runs = [];
        foreach ([[72, 84], [72, 83], [72, 84]] as [$visual, $others]) {
            $runs[] = $this->lane(ReferenceTarget::REFERENCE, $this->site($this->dims($visual, $others)), $this->premium())[0];
        }

        return $runs;
    }

    public function test_the_target_is_the_running_average_of_the_current_reference_by_the_same_judge(): void
    {
        $runs = $this->seedCurrentReference();
        // A different (since edited) premium-v3 document that scored higher: not today's reference.
        $older = $this->premium();
        $older['nodes'][array_key_first($older['nodes'])]['props']['edited'] = true;
        $this->lane(ReferenceTarget::REFERENCE, $this->site($this->dims(80, 88)), $older);
        // The same document under another judge model.
        $this->lane(ReferenceTarget::REFERENCE, $this->site($this->dims(90, 95), model: 'claude-opus-5-5'), $this->premium());
        // Not judged, and a different reference: neither counts.
        $this->lane(ReferenceTarget::REFERENCE, $this->site([], judged: false), $this->premium());
        $this->lane('premium-v2', $this->site($this->dims(78, 90)), $this->premium());
        // A report whose site block was stored as a JSON string (run 758) still reads.
        $runs[] = $this->lane(ReferenceTarget::REFERENCE, $this->site($this->dims(72, 84)), $this->premium(), siteAsString: true)[0];

        $target = ReferenceTarget::measure(self::JUDGE);

        $expected = round((0.25 * 72 + 0.75 * 84 + 0.25 * 72 + 0.75 * 83 + 0.25 * 72 + 0.75 * 84 + 0.25 * 72 + 0.75 * 84) / 4, 1);
        $this->assertTrue($target['measured']);
        $this->assertSame($expected, $target['overall']);
        $this->assertSame(72.0, $target['visual']);
        $this->assertSame(4, $target['samples']);
        $this->assertSame($runs, array_column($target['source'], 'run'));
        $this->assertSame(1, $target['excluded']['other_document']);
        $this->assertSame(1, $target['excluded']['other_judge']);
        $this->assertSame(self::JUDGE, $target['review_model']);
        $this->assertSame('target: matches the premium reference ('.number_format($expected, 1).' / 72)', $target['label']);
        $this->assertStringContainsString('q_940013cf', $target['ruling']);
    }

    public function test_with_no_stored_reference_score_there_is_no_target_and_no_verdict(): void
    {
        $target = ReferenceTarget::measure(self::JUDGE);

        $this->assertFalse($target['measured']);
        $this->assertNull($target['overall']);
        $this->assertNotSame('', $target['why_unmeasured']);
        $this->assertNull(ReferenceTarget::meets(SiteVerdict::judged($this->dims(95, 95), [], [], 's'), $target));
    }

    public function test_a_reference_that_hit_a_gate_leaves_the_target_unmeasured(): void
    {
        $this->seedCurrentReference();
        $this->lane(ReferenceTarget::REFERENCE, $this->site($this->dims(72, 84), ['invented_fact']), $this->premium());

        $target = ReferenceTarget::measure(self::JUDGE);

        $this->assertFalse($target['measured']);
        $this->assertStringContainsString('gate', $target['why_unmeasured']);
    }

    public function test_a_changed_judge_prompt_starts_the_average_again(): void
    {
        $this->seedCurrentReference();
        $this->assertTrue(ReferenceTarget::measure(self::JUDGE)['measured']);

        config(['prism-harness.agent.modes.site_reviewer.system_prompt' => 'A different reviewer prompt.']);
        $this->app->forgetInstance(ModeRegistry::class);

        $target = ReferenceTarget::measure(self::JUDGE);
        $this->assertFalse($target['measured'], 'Scores from an earlier judge prompt are not this judge\'s.');

        // A reference judged under the new prompt records its fingerprint and counts.
        $this->lane(ReferenceTarget::REFERENCE, $this->site($this->dims(76, 86), fingerprint: ReferenceTarget::judgeFingerprint()), $this->premium());
        $target = ReferenceTarget::measure(self::JUDGE);
        $this->assertTrue($target['measured']);
        $this->assertSame(1, $target['samples']);
    }

    public function test_a_page_meets_the_target_at_or_above_both_numbers_and_never_through_a_gate(): void
    {
        $target = ['measured' => true, 'overall' => 80.8, 'visual' => 72.0];

        $this->assertTrue(ReferenceTarget::meets(SiteVerdict::judged($this->dims(72, 84), [], [], 's'), $target));   // 81.0 / 72
        $this->assertFalse(ReferenceTarget::meets(SiteVerdict::judged($this->dims(72, 83), [], [], 's'), $target));  // 80.3 / 72
        $this->assertFalse(ReferenceTarget::meets(SiteVerdict::judged($this->dims(70, 90), [], [], 's'), $target));  // visual below
        $this->assertFalse(ReferenceTarget::meets(SiteVerdict::judged($this->dims(90, 90), ['invented_fact'], [], 's'), $target));
        $this->assertNull(ReferenceTarget::meets(SiteVerdict::notJudged('capture refused'), $target));
    }

    public function test_a_builder_page_that_matches_the_reference_passes_although_it_is_under_85(): void
    {
        $test = LabTest::fromRow((new LabTests)->findBySlug('saas-landing-site'));
        $review = SiteVerdict::judged(['brief_fit' => 93, 'visual_design' => 78, 'responsive' => 86, 'accessibility' => 80, 'editability' => 84], [], [], 'Generic but clean.');
        $target = ['measured' => true, 'overall' => 80.8, 'visual' => 72.0, 'label' => 'target: matches the premium reference (80.8 / 72)'];

        $report = new SiteRunReport($test, Verdict::pass('ok'), $review, [], 'r1', [], [], [], $target);

        $this->assertSame(84.6, $review->score());
        $this->assertFalse($review->professional(), 'Below the old fixed 85/80/80 bar.');
        $this->assertTrue($report->semantic()->passed());
        $this->assertTrue($report->toArray()['site']['reference_target']['meets']);
        $this->assertSame(80.8, $report->toArray()['site']['reference_target']['overall']);
    }

    public function test_a_builder_page_is_unjudged_while_the_reference_has_no_target(): void
    {
        $test = LabTest::fromRow((new LabTests)->findBySlug('saas-landing-site'));
        $review = SiteVerdict::judged($this->dims(95, 95), [], [], 'Great.');
        $target = ['measured' => false, 'overall' => null, 'visual' => null, 'why_unmeasured' => 'No stored judgment of the current premium reference.'];

        $semantic = (new SiteRunReport($test, Verdict::pass('ok'), $review, [], 'r1', [], [], [], $target))->semantic();

        $this->assertFalse($semantic->passed());
        $this->assertSame('unknown', $semantic->outcome->value);
    }

    public function test_the_lab_shows_every_judged_builder_page_against_the_target_at_read_time(): void
    {
        $this->seedCurrentReference();
        [$runId] = $this->lane(null, $this->site(['brief_fit' => 93, 'visual_design' => 78, 'responsive' => 86, 'accessibility' => 80, 'editability' => 84]), builder: 'model');

        $lane = (new LabRuns)->find($runId)['lanes'][0];

        $this->assertTrue($lane['report']['site']['reference_target']['meets']);
        $this->assertStringStartsWith('target: matches the premium reference (', $lane['report']['site']['reference_target']['label']);
        $this->assertNotEmpty($lane['report']['site']['reference_target']['source']);
    }
}
