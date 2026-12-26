<?php

declare(strict_types=1);

namespace App\Lab\ChatPython;

final class ChatPackages
{
    public const REPO = 'fancy-chat-py';

    public const NAME = 'fancy-chat-core';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'pypi', 'name' => self::NAME, 'target' => 'venv'] : null;
    }
}
