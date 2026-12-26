<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Sites\SiteCaptureImages;
use App\Lab\Sites\SiteRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SiteCaptureImagesTest extends TestCase
{
    public static function slots(): array
    {
        return [['100vw', 375, 375.0], ['50vw', 768, 384.0], ['640px', 1280, 640.0],
            ['(max-width: 767px) 100vw, (max-width: 1279px) 50vw, 640px', 375, 375.0],
            ['(max-width: 767px) 100vw, (max-width: 1279px) 50vw, 640px', 768, 384.0],
            ['(max-width: 767px) 100vw, (max-width: 1279px) 50vw, 640px', 1280, 640.0],
            ['(min-width: 1280px) 640px, 100vw', 1279, 1279.0]];
    }

    #[DataProvider('slots')]
    public function test_closed_sizes_match_css_pixel_slots(string $sizes, int $width, float $expected): void
    {
        $this->assertSame($expected, SiteCaptureImages::size($sizes, $width));
    }

    public static function unsupported(): array
    {
        return [['auto'], ['calc(100vw - 40px)'], ['100em'], ['0px'], ['101vw'], ['999999px'],
            ['(orientation: portrait) 50vw, 100vw'], ['(max-width: 767px) 100vw'], ['100vw, 640px'], ['url(https://outside.invalid/)']];
    }

    #[DataProvider('unsupported')]
    public function test_unknown_sizes_are_refused_rather_than_predicted(string $sizes): void
    {
        $this->expectException(SiteRefused::class);
        SiteCaptureImages::size($sizes, 375);
    }

    public function test_variant_selection_is_sorted_bounded_and_does_not_modify_the_manifest(): void
    {
        $asset = ['master' => ['width' => 1536], 'variants' => [['width' => 1536], ['width' => 480], ['width' => 960]], 'sizes' => '100vw'];
        $original = $asset;
        foreach ([375 => 480, 480 => 480, 481 => 960, 768 => 960, 1280 => 1536, 2000 => 1536] as $width => $selected) {
            $this->assertSame($selected, SiteCaptureImages::select($asset, $width)['width']);
        }
        $this->assertSame($original, $asset);
        $this->assertSame(['width' => 1536], SiteCaptureImages::select(['master' => ['width' => 1536]], 375));
    }

    public function test_capture_projection_forces_eager_loading_without_changing_the_saved_page(): void
    {
        $doc = ['nodes' => ['image' => ['type' => 'image', 'props' => ['asset' => 'hero', 'loading' => 'lazy']],
            'text' => ['type' => 'text', 'props' => ['content' => 'Unchanged']]]];
        $copy = SiteCaptureImages::document($doc);
        $this->assertSame('eager', $copy['nodes']['image']['props']['loading']);
        $this->assertSame('lazy', $doc['nodes']['image']['props']['loading']);
        $this->assertSame($doc['nodes']['text'], $copy['nodes']['text']);
    }
}
