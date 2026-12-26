<?php

declare(strict_types=1);

namespace Tests\Unit\Judging;

use App\Lab\Judging\CalibrationOutcomes;
use PHPUnit\Framework\TestCase;

/**
 * Each calibration card leads with one plain sentence: why it ended, what it
 * found, and whether the owner has to do anything (owner, 2026-11-15: "the
 * owner can't tell from the flabs lab pages what they mean or whether he needs
 * to do anything", and "Stopped everywhere is confusing").
 */
final class CalibrationOutcomesTest extends TestCase
{
    private const LABELS = ['C6' => 'Content and copy'];

    private const JUDGES = ['haiku-5-5' => 'claude-haiku-5-5', 'sonnet-5-5' => 'claude-sonnet-5-5'];

    /** @param array<string,mixed> $over */
    private function cal(int $id, string $state, array $over = []): array
    {
        return $over + ['id' => $id, 'state' => $state, 'gateway' => 'harness', 'judges' => self::JUDGES, 'criteria' => ['C6'],
            'cap_usd' => 10.0, 'spent_usd' => 9.25922, 'own_spent_usd' => 1.2, 'selection' => null, 'resumes_id' => null, 'error' => null];
    }

    private function noJudge(): array
    {
        return ['C6' => ['selected' => null, 'failed' => ['haiku-5-5' => ['detection 0.5 < 0.9']], 'note' => 'no judge clears every threshold']];
    }

    public function test_a_finished_calibration_where_no_judge_passed_says_the_reference_panel_keeps_scoring_and_nothing_to_do(): void
    {
        $out = CalibrationOutcomes::read([$this->cal(8, 'finished', ['selection' => $this->noJudge()])], self::LABELS)[8];

        $this->assertSame('finished', $out['ended']);
        $this->assertSame('Finished', $out['ended_label']);
        $this->assertStringStartsWith('Finished. Cost $9.26 of $10.', $out['verdict']);
        $this->assertStringContainsString('no judge is reliable enough yet for Content and copy, so the reference panel keeps scoring', $out['verdict']);
        $this->assertStringEndsWith('Nothing to do.', $out['verdict']);
        $this->assertNull($out['needs_owner']);
    }

    public function test_an_adopted_judge_is_named_in_plain_words(): void
    {
        $sel = ['C6' => ['selected' => 'haiku-5-5', 'failed' => [], 'note' => '']];
        $out = CalibrationOutcomes::read([$this->cal(9, 'finished', ['selection' => $sel])], self::LABELS)[9];

        $this->assertStringContainsString('Haiku 5.5 is reliable enough for Content and copy and takes over scoring it', $out['verdict']);
    }

    public function test_a_rejected_key_with_nothing_after_it_needs_a_working_key_and_the_owners_approval(): void
    {
        $out = CalibrationOutcomes::read([$this->cal(1, 'stopped_auth', ['spent_usd' => 0.58])], self::LABELS)[1];

        $this->assertSame('key', $out['ended']);
        $this->assertSame('Key rejected', $out['ended_label']);
        $this->assertStringStartsWith('Failed: the API key was rejected. Nothing was charged by Anthropic.', $out['verdict']);
        $this->assertStringContainsString('Needs a working key and your approval to retry.', $out['verdict']);
        $this->assertSame('credentials', $out['needs_owner']['kind']);
    }

    public function test_a_rejected_key_that_a_later_calibration_replaced_needs_nothing(): void
    {
        $outs = CalibrationOutcomes::read([$this->cal(2, 'finished', ['selection' => $this->noJudge()]), $this->cal(1, 'stopped_auth')], self::LABELS);

        $this->assertSame(2, $outs[1]['followed_by']);
        $this->assertStringContainsString('Calibration 2 ran after it with a working key. Nothing to do.', $outs[1]['verdict']);
        $this->assertNull($outs[1]['needs_owner']);
    }

    public function test_a_calibration_stopped_and_resumed_says_so_instead_of_just_stopped(): void
    {
        $outs = CalibrationOutcomes::read([$this->cal(7, 'finished', ['resumes_id' => 6, 'selection' => $this->noJudge()]), $this->cal(6, 'stopped')], self::LABELS);

        $this->assertSame('fixed', $outs[6]['ended']);
        $this->assertSame('Stopped to fix a problem', $outs[6]['ended_label']);
        $this->assertStringContainsString('Stopped to fix a problem, then resumed as calibration 7 under the same approval. Nothing to do.', $outs[6]['verdict']);
        $this->assertNull($outs[6]['needs_owner']);
    }

    public function test_a_resume_that_stopped_and_was_resumed_again_reads_as_one_chain(): void
    {
        // Live data: 7 resumed 6 and stopped; 8 resumed 6 again and finished.
        $outs = CalibrationOutcomes::read([
            $this->cal(8, 'finished', ['resumes_id' => 6, 'selection' => $this->noJudge()]),
            $this->cal(7, 'stopped', ['resumes_id' => 6]),
            $this->cal(6, 'stopped'),
        ], self::LABELS);

        $this->assertStringContainsString('then resumed as calibration 8 under the same approval', $outs[7]['verdict']);
        $this->assertTrue($outs[7]['resumed']);
        $this->assertSame(7, $outs[6]['followed_by']);
    }

    public function test_a_stopped_paid_calibration_with_nothing_after_it_needs_an_approval(): void
    {
        $out = CalibrationOutcomes::read([$this->cal(3, 'stopped')], self::LABELS)[3];

        $this->assertSame('stopped', $out['ended']);
        $this->assertStringContainsString('Needs your approval to run it again.', $out['verdict']);
        $this->assertSame('paid', $out['needs_owner']['kind']);
    }

    public function test_the_budget_reached_reads_as_a_budget(): void
    {
        $out = CalibrationOutcomes::read([$this->cal(4, 'stopped_at_cap', ['spent_usd' => 9.99])], self::LABELS)[4];

        $this->assertSame('Budget reached', $out['ended_label']);
        $this->assertStringStartsWith('Stopped: it reached its $10 budget ($9.99 spent).', $out['verdict']);
        $this->assertSame('paid', $out['needs_owner']['kind']);
    }

    public function test_an_unpaid_calibration_never_asks_for_an_approval(): void
    {
        $out = CalibrationOutcomes::read([$this->cal(5, 'stopped', ['gateway' => 'fake', 'cap_usd' => null])], self::LABELS)[5];

        $this->assertNull($out['needs_owner']);
    }

    public function test_the_summary_gives_the_current_answer_and_says_when_nothing_is_running(): void
    {
        $cals = [$this->cal(8, 'finished', ['selection' => $this->noJudge()]), $this->cal(6, 'stopped')];
        $sum = CalibrationOutcomes::summary($cals, self::LABELS);

        $this->assertSame('Current answer: the reference panel scores everything; no cheaper judge passed yet.', $sum['answer']);
        $this->assertSame([], $sum['running']);
        $this->assertSame('No calibration is running; this is history.', $sum['activity']);
    }

    public function test_the_summary_names_a_running_calibration(): void
    {
        $sum = CalibrationOutcomes::summary([$this->cal(9, 'running')], self::LABELS);

        $this->assertSame([9], $sum['running']);
        $this->assertSame('Calibration 9 is running now.', $sum['activity']);
        $this->assertSame('Current answer: the reference panel scores everything; no calibration has finished yet.', $sum['answer']);
    }

    public function test_the_summary_names_an_adopted_judge(): void
    {
        $sel = ['C6' => ['selected' => 'haiku-5-5', 'failed' => [], 'note' => '']];
        $sum = CalibrationOutcomes::summary([$this->cal(9, 'finished', ['selection' => $sel])], self::LABELS);

        $this->assertSame('Current answer: Haiku 5.5 scores Content and copy; the reference panel scores everything else.', $sum['answer']);
    }
}
