<?php

declare(strict_types=1);

namespace App\Lab\Overseer\Chat;

use App\Lab\ToolCallArguments;
use App\Models\User;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Facades\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

/**
 * The Overseer on Prism Harness: one durable session, mode `overseer`.
 *
 * Unchanged from the chat this replaces: the same participant, the same scope,
 * the same mode, and the images ride the turn itself (prism-harness 0.10.0).
 */
final class PrismOverseerHarness implements OverseerHarness
{
    public const SCOPE = 'overseer';

    public function stream(string $prompt, array $images): iterable
    {
        yield from app(AgentRuntime::class)->stream($this->session(), $prompt, null, $images);
    }

    public function decide(array $decisions): array
    {
        $session = $this->session();
        $responses = [];
        foreach ($decisions as $id => $approved) {
            $responses[] = new ToolApprovalResponse((string) $id, $approved, $approved ? null : 'The person declined it in the chat.');
        }

        // prism-harness resumes an approval with send(), not stream(), so the
        // resumed part of the turn arrives whole rather than step by step.
        $response = $session->decide($responses);

        $calls = [];
        foreach ($response->response->steps ?? [] as $step) {
            foreach ($step->toolCalls ?? [] as $call) {
                $calls[$call->id] = $call;
            }
        }

        $pending = [];
        foreach ($response->awaitingApproval() ? $response->pendingApprovals() : [] as $request) {
            $call = $calls[$request->toolCallId] ?? null;
            // Since prism 0.152.0 reading a malformed call's arguments throws.
            $malformed = $call !== null && ToolCallArguments::failure($call) !== null;
            $pending[] = [
                'approvalId' => $request->approvalId,
                'toolCallId' => $request->toolCallId,
                'name' => $call?->name ?? 'a tool',
                'arguments' => $malformed ? [] : ($call?->arguments() ?? []),
                'argumentsMalformed' => $malformed,
            ];
        }

        return ['text' => $response->text(), 'pending' => $pending, 'finishReason' => $response->response->finishReason];
    }

    public function newConversation(): void
    {
        $this->session()->newConversation();
    }

    private function session(): Session
    {
        return PrismHarness::session(self::participant(), self::SCOPE)->usingMode('overseer');
    }

    public static function participant(): User
    {
        return User::query()->firstOrCreate(
            ['email' => 'overseer@flabs.local'],
            ['name' => 'Overseer', 'password' => bcrypt(bin2hex(random_bytes(16)))],
        );
    }
}
