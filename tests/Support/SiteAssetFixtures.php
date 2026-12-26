<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;

/** Deterministic technical pixels, never generated brief artwork. */
final class SiteAssetFixtures
{
    public static function png(int $width, int $height, string $rgb = "\x22\x66\x99"): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat($rgb, $width), $height)))
            .$chunk('IEND', '');
    }

    public static function manifest(array $test, string $directory, string $handle = 'receipt-hero'): array
    {
        File::ensureDirectoryExists($directory);
        $record = static function (int $width, int $height) use ($directory): array {
            $bytes = self::png($width, $height);
            $sha = hash('sha256', $bytes);
            $file = $sha.'.png';
            File::put($directory.'/'.$file, $bytes);

            return ['file' => $file, 'sha256' => $sha, 'bytes' => strlen($bytes), 'mime' => 'image/png', 'width' => $width, 'height' => $height];
        };

        return ['version' => 1, 'brief' => ['slug' => $test['slug'], 'digest' => $test['digest']], 'assetSetVersion' => 1,
            'assets' => [['handle' => $handle, 'role' => 'hero', 'alt' => 'A blue technical test rectangle', 'synthetic' => true,
                'master' => $record(1536, 1024), 'variants' => [$record(480, 320), $record(960, 640), $record(1536, 1024)],
                'sizes' => '100vw', 'provenance' => ['tool' => 'test-fixture', 'model' => null, 'cost' => null, 'prompt' => 'Deterministic test pixels, not brief artwork.']]]];
    }

    public static function node(string $handle = 'receipt-hero'): array
    {
        return ['id' => 'test-image', 'type' => 'image', 'parent' => null, 'order' => 'z',
            'props' => ['asset' => $handle, 'alt' => 'A blue technical test rectangle', 'loading' => 'lazy'],
            'style' => ['base' => ['display' => 'block', 'width' => ['value' => 100, 'unit' => '%'], 'height' => 'auto']]];
    }
}
