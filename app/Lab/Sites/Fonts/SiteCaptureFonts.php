<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use Prism\Browser\Capture\CapturedPage;
use Prism\Browser\Exceptions\BrowserRefused;

final class SiteCaptureFonts
{
    public static function evidence(array $resolved, CapturedPage $page): array
    {
        try {
            $measured = FontCaptureEvidence::measured($page->facts, $resolved['required']);
        } catch (FontImportRefused) {
            throw new BrowserRefused('capture_fonts_failed', 'Required font evidence is incomplete.');
        }
        if ($measured === []) {
            return [];
        }

        return ['bindingSha256' => $resolved['bindingSha256'], 'bindings' => $resolved['bindings'], ...$measured];
    }
}
