<?php

declare(strict_types=1);

namespace App\Lab;

use Prism\Prism\Enums\FinishReason;

/** A final provider reply must be complete enough to judge its work. */
final class ProviderFinish
{
    public static function canJudge(FinishReason $reason): bool
    {
        return in_array($reason, [FinishReason::Stop, FinishReason::ToolCalls], true);
    }
}
