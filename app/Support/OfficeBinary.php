<?php

declare(strict_types=1);

namespace App\Support;

final class OfficeBinary
{
    public static function discover(string $programFiles): string
    {
        $candidate = rtrim(str_replace('\\', '/', $programFiles), '/').'/LibreOffice/program/soffice.com';

        return $programFiles !== '' && is_file($candidate) ? $candidate : 'soffice';
    }
}
