<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use RuntimeException;

/** Provider content, URLs, body bytes and transport diagnostics never enter the message. */
final class FontImportRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Site font import refused: '.$reason);
    }
}
