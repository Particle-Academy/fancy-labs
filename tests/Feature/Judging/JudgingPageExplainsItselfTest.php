<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The judging page in plain words (owner, 2026-11-15): the current answer
 * first, then the history chart, then a card per calibration that leads with
 * one sentence; and scoring points whose gate column says whether a failure was
 * the EXPECTED result of a planted flaw.
 */
final class JudgingPageExplainsItselfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function calibration(string $state, array $over = []): int
    {
        return DB::table('judging_calibrations')->insertGetId($over + [
            'judges' => json_encode([['id' => 'haiku-5-5', 'model' => 'claude-haiku-5-5']]), 'reference_panel' => '[]', 'variants' => '{"default":"x"}',
            'repeats' => 1, 'point_ids' => '[]', 'gateway' => 'harness', 'approval_question' => 'q_'.uniqid(), 'approval_answer' => 'msg_x', 'cap_usd' => 10,
            'state' => $state, 'thresholds' => '{"agreement":0.8,"repeat_sd":0.5,"detection":0.9,"false_drop":0.1}', 'criteria' => '["C6"]',
            'created_at' => now()->subHour(), 'finished_at' => now(),
        ]);
    }

    private function point(string $kind, array $failing, ?int $defectSite = null): int
    {
        $gates = [];
        foreach (['G5', 'G9', 'G10'] as $g) {
            $gates[] = ['id' => $g, 'status' => in_array($g, $failing, true) ? 'fail' : 'pass'];
        }

        return DB::table('judging_points')->insertGetId(['subject_kind' => $kind, 'defect_site_id' => $defectSite, 'brief_slug' => 'b1', 'artifact_dir' => 'x',
            'artifact_hashes' => '{}', 'gates' => json_encode($gates), 'items' => '[]', 'measures' => '{}', 'site_digest' => str_repeat('a', 64)]);
    }

    private function defectSite(string $kind, string $target): int
    {
        return DB::table('judging_defect_sites')->insertGetId(['brief_slug' => 'b1', 'defect_id' => 'd-'.$target, 'severity' => 'mild', 'target_kind' => $kind, 'target_id' => $target,
            'reference_digest' => str_repeat('b', 64), 'site_digest' => str_repeat('c', 64), 'site' => '{}', 'change' => '{}', 'created_by' => 't', 'reason' => 'r']);
    }

    public function test_the_page_leads_with_the_answer_and_each_card_with_a_plain_verdict(): void
    {
        $first = $this->calibration('stopped');
        $this->calibration('finished', ['resumes_id' => $first, 'approval_question' => null, 'selection' => '{"C6":{"selected":null,"failed":{},"note":""}}']);

        $this->get('/judging')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('JudgingIndex')
            ->where('summary.answer', 'Current answer: the reference panel scores everything; no cheaper judge passed yet.')
            ->where('summary.activity', 'No calibration is running; this is history.')
            ->where('labels.criteria.C6', 'Content and copy')
            ->where('labels.gates.G9', 'HTML validity')
            ->where('calibrations.0.outcome.ended_label', 'Finished')
            ->where('calibrations.1.outcome.ended_label', 'Stopped to fix a problem')
            ->where('calibrations.1.outcome.needs_owner', null)
            ->has('calibrations.0.own_spent_usd'));
    }

    public function test_the_gate_column_reads_a_planted_flaw_as_expected(): void
    {
        $this->point('reference', ['G9', 'G10']);
        $caught = $this->point('defect', ['G5', 'G9', 'G10'], $this->defectSite('gate', 'G5'));
        $judged = $this->point('defect', ['G9', 'G10'], $this->defectSite('criterion', 'C6'));

        $this->get('/judging')->assertOk()->assertInertia(function (AssertableInertia $page) use ($caught, $judged): void {
            $points = collect($page->toArray()['props']['points'])->keyBy('id');
            $this->assertSame('Flaw planted, caught as expected', $points[$caught]['reading']['label']);
            $this->assertSame('green', $points[$caught]['reading']['tone']);
            $this->assertSame('Flaw planted, gates as expected', $points[$judged]['reading']['label']);
            $this->assertSame(['G9', 'G10'], $points[$judged]['reading']['inherited']);
            $reference = $points->firstWhere('kind', 'reference');
            $this->assertSame('The clean site fails HTML validity and SEO basics', $reference['reading']['label']);
        });
    }

    public function test_the_page_draws_the_summary_then_the_chart_then_the_cards(): void
    {
        $src = (string) file_get_contents(resource_path('js/Pages/JudgingIndex.tsx'));

        $summary = strpos($src, 'data-testid="judging-summary"');
        $chart = strpos($src, '<CalibrationHistoryChart');
        $cards = strpos($src, 'data-testid={`calibration-${c.id}`}');
        $this->assertNotFalse($summary);
        $this->assertNotFalse($chart);
        $this->assertNotFalse($cards);
        $this->assertTrue($summary < $chart && $chart < $cards, 'summary, then chart, then cards');
        $this->assertStringContainsString("from '@particle-academy/fancy-echarts'", (string) file_get_contents(resource_path('js/lab/CalibrationHistoryChart.tsx')));
        // The technical detail lives behind a toggle, and the verdict leads.
        $this->assertStringContainsString('<Accordion', $src);
        $this->assertStringContainsString('outcome.verdict', $src);
        // The codes the owner named are not printed bare.
        foreach (['A/B arm', '>Best kappa', 'Panel alpha', 'Kappa (&gt;='] as $jargon) {
            $this->assertStringNotContainsString($jargon, $src);
        }
    }
}
