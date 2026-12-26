<?php

declare(strict_types=1);

namespace App\Lab\FlowMcp;

final class FlowMcpPackages
{
    public const REPO = 'fancy-flow-mcp-js';

    public const NAME = '@particle-academy/fancy-flow-mcp-js';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'] : null;
    }
}
