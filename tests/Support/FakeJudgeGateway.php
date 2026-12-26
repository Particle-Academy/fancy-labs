<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Judging\Panel\JudgeAnswer;
use App\Lab\Judging\Panel\JudgeCall;
use App\Lab\Judging\Panel\JudgeGateway;

/**
 * A judge that calls nothing and costs nothing. `$policy(JudgeCall)` returns
 * the score for a scalar criterion, or the verdict for every listed item of an
 * itemized one (C1). Every call is kept, so a test can read exactly what each
 * judge was shown.
 */
final class FakeJudgeGateway implements JudgeGateway
{
    /** @var list<JudgeCall> */
    public array $calls = [];

    /** @param callable(JudgeCall):(string|float) $policy */
    /** @param array<string,float> $costs judge id => logged cost per call (nothing is spent) */
    public function __construct(private $policy = null, private readonly array $costs = [], private $inputTokens = null) {}

    public function name(): string
    {
        return 'fake';
    }

    public function spends(): bool
    {
        return false;
    }

    public function answer(JudgeCall $call, array $account): JudgeAnswer
    {
        $this->calls[] = $call;
        $decision = $this->policy === null ? 0.75 : ($this->policy)($call);
        // Template v2 cites short ids; v1 cites internal names.
        $evidence = $call->idMap !== [] ? [array_key_first($call->idMap)] : ($call->images === [] ? ['gates.json'] : [$call->images[0]]);
        $quotes = [];
        if ($call->quotes) {
            $id = array_key_first($call->quoteTexts);
            $quotes = [['artifact' => $id, 'quote' => mb_substr(trim((string) preg_replace('/\s+/', ' ', $call->quoteTexts[$id])), 0, 24)]];
        }
        if ($call->itemized) {
            $section = explode("\n\n", explode('ITEMS TO DECIDE', $call->prompt)[1] ?? '')[0];
            preg_match_all('/^- \[([^\]]+)\] /m', $section, $m);
            $verdict = is_string($decision) ? $decision : 'pass';
            $structured = ['items' => array_map(static fn ($id) => ['id' => $id, 'verdict' => $verdict, 'reason' => 'fixture'], array_values(array_unique($m[1]))),
                'reason' => 'fixture items', 'evidence' => $evidence];
        } else {
            $structured = ['score' => (string) $decision, 'reason' => 'fixture reason', 'evidence' => $evidence] + ($quotes === [] ? [] : ['quotes' => $quotes]);
        }

        return new JudgeAnswer($structured, $this->inputTokens === null ? 1000 : ($this->inputTokens)($call), 50, $this->costs[$call->judge->id] ?? 0.0, 1, $call->judge->model.'-fake', null, 7, 3);
    }
}
