<?php

declare(strict_types=1);

namespace App\Mlm;

use FancyMlm\Contracts\RewardSink;
use FancyMlm\Referral\RewardComputation;
use Illuminate\Support\Facades\DB;

/**
 * The host's commission ledger: every reward the engine computes becomes one
 * auditable row, in cents, traced to the action that caused it.
 */
final class LedgerRewardSink implements RewardSink
{
    public function pay(RewardComputation $reward): void
    {
        DB::table('commission_ledger')->insert([
            'origin_member_id' => $reward->originMemberId,
            'recipient_member_id' => $reward->recipientMemberId,
            'level' => $reward->level,
            'tier' => $reward->tier,
            'amount_cents' => (int) round($reward->amount * 100),
            'metric' => $reward->metric,
            'created_at' => now(),
        ]);
    }
}
