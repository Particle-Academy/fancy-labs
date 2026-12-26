<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

/**
 * Where a judge call goes. `fake` and `recorded` cost nothing; `harness` goes
 * through prism-harness and the lab's spend ledger and is refused without an
 * owner approval (PaidApproval) before any call is made.
 */
interface JudgeGateway
{
    public function name(): string;

    public function spends(): bool;

    /** @param array{ledger_session:?string, subject:string} $account */
    public function answer(JudgeCall $call, array $account): JudgeAnswer;
}
