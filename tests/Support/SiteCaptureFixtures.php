<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteCaptureImages;
use App\Lab\Sites\SiteSessions;
use Illuminate\Support\Facades\URL;
use Prism\Browser\Capture\CapturedPage;
use Prism\Browser\Capture\PageFacts;
use Prism\Prism\ValueObjects\Media\Image;

/** Synthetic images for contract tests, never browser or visual-quality evidence. */
final class SiteCaptureFixtures
{
    public static function pages(bool $overflow = false, ?int $laneId = null): array
    {
        return array_map(static function (int $width) use ($overflow, $laneId): CapturedPage {
            $actual = $overflow && $width === 375 ? 600 : $width;
            $chunk = static fn (string $kind, string $data): string => pack('N', strlen($data)).$kind.$data.pack('N', crc32($kind.$data));
            $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $actual, 900, 8, 2, 0, 0, 0))
                .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\xff", $actual * 3), 900))).$chunk('IEND', '');

            $images = [];
            $fonts = [];
            $renderedFonts = [];
            if ($laneId !== null) {
                $snapshot = (new SiteSessions)->reviewSnapshot($laneId);
                $doc = $snapshot['doc'];
                $resolved = app(SiteFontBindings::class)->resolve($laneId, $snapshot['revision'], $doc);
                foreach ($resolved['required'] as $face) {
                    $fonts[] = ['family' => $face['family'], 'weight' => (string) $face['weight'], 'style' => $face['style'], 'status' => 'loaded'];
                    $renderedFonts[] = ['family' => $face['family'], 'glyph_count' => 10, 'custom' => true];
                }
                $set = (new SiteAssets)->forLane($laneId);
                foreach (SiteCaptureImages::evidence($doc, $set, $width)['images'] as $record) {
                    $relative = URL::temporarySignedRoute('sites.asset', now()->startOfMinute()->addMinutes(30),
                        ['set' => $set->hash, 'file' => $record['file']], absolute: false);
                    $images[] = ['src' => rtrim((string) config('app.url'), '/').$relative,
                        'natural_width' => $record['width'], 'natural_height' => $record['height']];
                }
            }

            return new CapturedPage($width, $actual, 900, 900, 900, false,
                Image::fromRawContent($png, 'image/png'), strlen($png), new PageFacts($actual, $actual > $width, [], 0, $images, count($images), $fonts, $renderedFonts, $fonts !== []));
        }, [375, 768, 1280]);
    }
}
