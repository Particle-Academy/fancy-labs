<?php

declare(strict_types=1);

namespace App\Flow\Nodes;

use FancyFlow\Contracts\NodeExecutor;
use FancyFlow\Runtime\ExecutionContext;
use FancyFlow\Runtime\Port;

/**
 * `lab_gate` — park the run until a person answers.
 *
 * The lab needs one because an agent-authored flow that can only be STARTED is
 * half-tested. A pause is where a durable run crosses a worker boundary, and it
 * is the point at which "the agent built a working flow" stops being provable
 * from a single in-process call.
 *
 * FAILS CLOSED, deliberately. A pre-filled `approved` on the input port does
 * NOT satisfy the gate — `fancy-flow-php` 0.13 fixed exactly that in the
 * builtin human nodes, where a value arriving on the input ran the flow
 * straight past the person it was waiting for. A lab node that re-created the
 * bug would teach it back.
 */
final class LabGateExecutor implements NodeExecutor
{
    public function execute(ExecutionContext $ctx): mixed
    {
        $question = (string) $ctx->option('question', 'Approve?');

        // A decision RECORDED for this node by the resume path -- never one
        // read off the input port.
        $decision = $ctx->option('__decision');

        if ($decision === null) {
            $ctx->pauseForHuman('approval', ['question' => $question]);
        }

        $approved = $decision === true || $decision === 'approved';

        return Port::branch($approved ? 'approved' : 'denied', [
            'approved' => $approved,
            'question' => $question,
        ]);
    }
}
