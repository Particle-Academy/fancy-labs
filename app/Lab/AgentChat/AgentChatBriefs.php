<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

use RuntimeException;

/** The `agent-chat` briefs (database/data/agent_chat_briefs.php). */
final class AgentChatBriefs
{
    /** @var list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $briefs = null;

    /** @return list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/agent_chat_briefs.php');
    }

    /** @return array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No agent-chat brief {$slug}.");
    }
}
