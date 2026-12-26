<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** A scoped per-call account, used only by this lane's authenticated loopback broker. */
final class AdvisorBudgetBroker
{
    public function __construct(private readonly int $laneId) {}

    public function call(array $body): void
    {
        AdvisorRunner::assertPaidApproval();
        $lane = DB::table('lab_lanes')->find($this->laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $test = $run === null ? null : LabRuns::assertRunnable((int) $run->test_id);
        if ($lane === null || $run === null || $lane->status !== 'running' || ($test['kind'] ?? null) !== AdvisorPlan::KIND) {
            throw new RuntimeException('The broker serves only its active approved advisor lane.');
        }
        AdvisorPaidGrant::assertForRun((int) $run->id);
        $case = $body['case'] ?? null;
        if (! is_string($case) || ! array_key_exists($case, AdvisorPlan::turns()) || ! is_string($body['call'] ?? null) || ! is_numeric($body['usd'] ?? null)) {
            throw new RuntimeException('Invalid fixed advisor budget scope.');
        }
        $session = 'sites-run:'.$lane->run_id;
        $account = new SiteSpendBudget($session, 'lane-'.$this->laneId.':advisor:'.$case, 'claude-sonnet-5-5', 'advisor_turn');
        if (($body['action'] ?? null) === 'reserve') {
            if (DB::table('site_budget_calls')->where('session', $session)->count() >= AdvisorPlan::maximumCalls()) {
                throw new RuntimeException('Advisor maximum provider-call count reached.');
            }
            $account->reserveCall($body['call'], (float) $body['usd'], static fn () => null);
        } elseif (($body['action'] ?? null) === 'settle') {
            $usage = (array) ($body['usage'] ?? []);
            $usage['call_id'] = $body['call'];
            $usage['turn'] = $case;
            $usd = (float) $body['usd'];
            if (($usage['usage_known'] ?? false) !== true) {
                $reserved = DB::table('site_budget_calls')->where('session', $session)->where('call_key', $body['call'])->value('reserved_micros');
                $usd = max($usd, (int) $reserved / 1_000_000);
                $usage['settlement'] = 'reserved_maximum';
            }
            $account->settleCall($body['call'], $usd, $usage + ['owner_approval' => config('advisor_lab.paid_approval')]);
        } else {
            throw new RuntimeException('Unknown budget action.');
        }
    }
}
