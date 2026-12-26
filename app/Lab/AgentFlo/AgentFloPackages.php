<?php

declare(strict_types=1);

namespace App\Lab\AgentFlo;

/** This consumer loads one retained Composer tree, never shared vendor. */
final class AgentFloPackages
{
    public const REPO = 'agent-flo';

    public const NAME = 'particle-academy/agent-flo';

    public static function all(): array
    {
        return [self::REPO => ['ecosystem' => 'packagist', 'name' => self::NAME, 'target' => 'host']];
    }

    public static function find(string $repo): ?array
    {
        return self::all()[$repo] ?? null;
    }
}
