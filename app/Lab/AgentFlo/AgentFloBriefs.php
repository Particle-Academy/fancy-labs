<?php

declare(strict_types=1);

namespace App\Lab\AgentFlo;

final class AgentFloBriefs
{
    public const KIND = 'agent-flo';

    public const REFERENCE = 'agent-flo-v1';

    public const SLUG = 'agent-flo-host-v1';

    public static function all(): array
    {
        return require database_path('data/agent_flo_briefs.php');
    }
}
