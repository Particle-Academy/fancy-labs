<?php

declare(strict_types=1);

namespace App\Lab\PdfReaderPython;

final class PdfPackages
{
    public const REPO = 'fine-print-py';

    public const NAME = 'fancy-fine-print';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'pypi', 'name' => self::NAME, 'target' => 'venv'] : null;
    }
}
