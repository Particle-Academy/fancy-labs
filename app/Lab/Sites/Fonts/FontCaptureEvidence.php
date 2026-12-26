<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use Prism\Browser\Capture\PageFacts;

/** Native requireFonts is mandatory; these facts also refuse old/incomplete sidecar responses. */
final class FontCaptureEvidence
{
    public static function measured(?PageFacts $facts, array $required): array
    {
        if ($required === []) {
            return [];
        }
        if ($facts === null || ! $facts->fontsMeasured) {
            throw new FontImportRefused('font_verification_refused');
        }
        foreach ($required as $ref) {
            $loaded = false;
            foreach ($facts->fonts as $font) {
                $family = trim(strtolower($font['family']), " \t\r\n\"'");
                $weights = preg_split('/\s+/', trim($font['weight']));
                if ($family === strtolower($ref['family']) && $font['style'] === $ref['style'] && $font['status'] === 'loaded'
                    && count($weights) >= 1 && count($weights) <= 2 && ctype_digit($weights[0])
                    && ctype_digit($weights[count($weights) - 1]) && (int) $weights[0] <= $ref['weight'] && (int) $weights[count($weights) - 1] >= $ref['weight']) {
                    $loaded = true;
                    break;
                }
            }
            if (! $loaded) {
                throw new FontImportRefused('font_verification_refused');
            }
        }
        if (! array_filter($facts->renderedFonts, static fn (array $f): bool => $f['custom'] && $f['glyph_count'] > 0)) {
            throw new FontImportRefused('font_verification_refused');
        }

        return ['required' => $required, 'fonts' => $facts->fonts, 'renderedFonts' => $facts->renderedFonts, 'fontsMeasured' => true];
    }
}
