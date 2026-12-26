<?php

declare(strict_types=1);

namespace App\Lab;

use App\Lab\Sites\SiteBudgetRefused;

/** Total generated tokens, including thinking; dollar admission remains independent. */
final class LabOutputAllowance
{
    public static function forModel(string $model): int
    {
        $requested = config('lab.max_output_tokens_per_call');
        $maximum = config('lab.model_output_token_limits.'.$model);
        if (! is_int($requested) || $requested < 1 || ! is_int($maximum) || $maximum < 1) {
            throw new SiteBudgetRefused('invalid_scope');
        }

        return min($requested, $maximum);
    }
}
