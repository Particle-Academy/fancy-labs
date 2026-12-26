<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use Charlotte\Critique\Screenshot;
use GdImage;
use InvalidArgumentException;
use Prism\Browser\Capture\CapturedPage;

/**
 * A full-page capture, as the design critic needs it: one VIEWPORT per image,
 * at native resolution, top of the page first (Charlotte 0.4.0; the Prism
 * maintainers' advice). One tall strip is unreadable once a provider scales it
 * to fit, which is why Charlotte now refuses one.
 *
 * prism-browser captures at device pixel ratio 1 and can only shoot the whole
 * page or its top viewport, so the sections are cut from the full-page PNG:
 * the same pixels, never scaled. Each is the viewport's width (a page that
 * overflows sideways is cropped to what the viewport shows) and at most one
 * viewport tall; the last is whatever is left.
 */
final class ViewportSections
{
    /** @return list<Screenshot> at most $max sections, from the top */
    public static function split(CapturedPage $page, int $max): array
    {
        $bytes = (string) $page->image->rawContent();
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw new InvalidArgumentException('The capture is not a decodable image.');
        }
        $height = imagesy($image);
        $width = min($page->width, imagesx($image));
        $step = max(1, $page->viewportHeight);
        $out = [];
        for ($part = 1, $y = 0; $y < $height && $part <= $max; $part++, $y += $step) {
            $section = imagecrop($image, ['x' => 0, 'y' => $y, 'width' => $width, 'height' => min($step, $height - $y)]);
            if (! $section instanceof GdImage) {
                throw new InvalidArgumentException('The capture could not be cut into viewport sections.');
            }
            ob_start();
            imagepng($section);
            $out[] = Screenshot::png($page->width, (string) ob_get_clean(), part: $part);
        }

        return $out;
    }

    /** How many viewport sections the whole page makes, before any cap. */
    public static function count(CapturedPage $page): int
    {
        return (int) ceil($page->capturedHeight / max(1, $page->viewportHeight));
    }
}
