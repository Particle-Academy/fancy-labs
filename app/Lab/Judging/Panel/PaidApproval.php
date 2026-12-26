<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

use Illuminate\Support\Facades\DB;

/**
 * No judging call that spends money runs without the owner's go-ahead.
 *
 * The lab gates paid work by refusing it (KitSiteRunner, KitCopilotRunner) and
 * records owner decisions as ForceTheQuestion ids (.ai/merge-approvals). This
 * does both: a spending gateway is refused unless the command names the owner's
 * question and inbox answer, and a USD cap no larger than the sites session cap.
 * One approval authorises ONE pass or calibration (a unique column), so an old
 * answer cannot be replayed for new spending.
 *
 * The lab cannot see Genie's inbox, so it cannot prove the ids are real; it
 * records them on the row, so every paid score traces to an answer someone can
 * look up. Free gateways (fake, recorded) need none of this.
 */
final class PaidApproval
{
    /** @return array{question:string, answer:string, cap:float} */
    /**
     * @param  ?string  $arm  a declared A/B arm: one approval may cover several
     *                        calibrations only as distinct arms of one A/B
     */
    public static function assert(?string $question, ?string $answer, ?float $cap, ?string $arm = null): array
    {
        // A ForceTheQuestion id is short hex (q_8f0358c6) or a UUID (q_cff09788-34c4-...).
        if ($question === null || preg_match('/\Aq_[0-9a-f]{6,40}(-[0-9a-f]{4,12}){0,4}\z/', $question) !== 1) {
            throw new PanelRefused('Refused: a paid judging run needs the owner\'s approval: --approval=<ForceTheQuestion id, q_...>.');
        }
        if ($answer === null || preg_match('/\Amsg_[A-Za-z0-9_-]{4,60}\z/', $answer) !== 1) {
            throw new PanelRefused('Refused: a paid judging run needs the owner\'s inbox answer id: --answer=<msg_...>.');
        }
        $session = (float) config('lab.budget.sites.session_usd');
        if ($cap === null || ! is_finite($cap) || $cap <= 0 || $cap > $session) {
            throw new PanelRefused(sprintf('Refused: a paid judging run needs --cap in USD, above 0 and at most the sites session cap ($%.2f).', $session));
        }
        if ($arm !== null && preg_match('/\A[a-z0-9][a-z0-9_-]{0,31}\z/i', $arm) !== 1) {
            throw new PanelRefused('Refused: an A/B arm is a short name such as v1.');
        }
        $used = DB::table('judging_calibrations')->where('approval_question', $question)->get(['id', 'arm']);
        if (DB::table('judging_passes')->where('approval_question', $question)->exists()) {
            throw new PanelRefused("Refused: approval {$question} was already used by a scoring pass. One approval authorises one run.");
        }
        if ($used->isNotEmpty()) {
            // Several calibrations under one approval only as DISTINCT arms of an A/B.
            if ($arm === null || $used->contains(static fn ($r) => $r->arm === null)) {
                throw new PanelRefused("Refused: approval {$question} was already used. One approval authorises one run, or the declared arms of one A/B.");
            }
            if ($used->contains(static fn ($r) => $r->arm === $arm)) {
                throw new PanelRefused("Refused: approval {$question} already ran arm {$arm}.");
            }
        }

        return ['question' => $question, 'answer' => $answer, 'cap' => $cap];
    }
}
