<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

/**
 * A DM to one agent. The Genie implementation calls exactly one MCP tool with
 * one action; tests bind a fake.
 */
interface AgentInbox
{
    /**
     * @return array{ok:bool, message:string}
     */
    public function send(string $to, string $text): array;
}
