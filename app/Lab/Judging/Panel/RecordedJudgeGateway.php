<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

use RuntimeException;

/**
 * Replays recorded judge answers; costs nothing and calls nothing.
 *
 * A recording is a JSON object. Each answer is looked up first by its exact
 * input, `<judge>|<prompt_hash>|<repeat>`, then by a descriptive key,
 * `<judge>|<criterion>|<unit>|<variant>|<repeat>`, then `<judge>|<criterion>|<unit>|*|*`.
 * A call with no recording is REFUSED, never answered with a default: an
 * invented score is the one thing a replay must not produce.
 *
 *   { "<key>": {"structured": {...}, "input_tokens": 0, "output_tokens": 0,
 *               "cost_usd": 0.0, "latency_ms": 0, "model_id": "..."} }
 */
final class RecordedJudgeGateway implements JudgeGateway
{
    /** @var array<string, array<string,mixed>> */
    private array $records;

    public function __construct(string|array $recording)
    {
        $this->records = is_array($recording) ? $recording
            : (json_decode((string) @file_get_contents($recording), true) ?? throw new RuntimeException("No readable recording at {$recording}."));
    }

    public function name(): string
    {
        return 'recorded';
    }

    public function spends(): bool
    {
        return false;
    }

    public function answer(JudgeCall $call, array $account): JudgeAnswer
    {
        $j = $call->judge->id;
        foreach (["{$j}|{$call->promptHash}|{$call->repeat}", "{$j}|{$call->criterion}|{$call->unit}|{$call->variant}|{$call->repeat}", "{$j}|{$call->criterion}|{$call->unit}|*|*"] as $key) {
            if (isset($this->records[$key])) {
                $r = $this->records[$key];

                return new JudgeAnswer((array) $r['structured'], $r['input_tokens'] ?? null, $r['output_tokens'] ?? null,
                    isset($r['cost_usd']) ? (float) $r['cost_usd'] : 0.0, (int) ($r['latency_ms'] ?? 0), (string) ($r['model_id'] ?? $call->judge->model), 'recorded');
            }
        }

        throw new RuntimeException("No recorded answer for {$j} {$call->criterion} {$call->unit} {$call->variant} repeat {$call->repeat} ({$call->promptHash}).");
    }
}
