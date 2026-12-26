<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** One host-validated immutable set, with no request-global resolver cache. */
final readonly class SiteAssetSet
{
    public function __construct(public string $briefDigest, public ?string $hash, private array $assets) {}

    public function catalogue(): array
    {
        return ['briefDigest' => $this->briefDigest, 'manifestHash' => $this->hash,
            'assets' => array_map(static fn (array $asset): array => [
                'handle' => $asset['handle'], 'role' => $asset['role'], 'alt' => $asset['alt'],
                'width' => $asset['master']['width'], 'height' => $asset['master']['height'], 'synthetic' => true,
                'props' => ['asset' => $asset['handle'], 'alt' => $asset['alt'], 'loading' => 'lazy', 'fit' => 'cover'],
            ], $this->assets)];
    }

    public function asset(string $handle): ?array
    {
        foreach ($this->assets as $asset) {
            if ($asset['handle'] === $handle) {
                foreach ([$asset['master'], ...($asset['variants'] ?? [])] as $file) {
                    SiteAssets::verifyFile(Storage::disk('local')->path('site-assets/'.$file['file']), $file);
                }

                return $asset;
            }
        }

        return null;
    }

    public function file(string $name): ?array
    {
        return SiteAssets::files(['assets' => $this->assets])[$name] ?? null;
    }

    public function images(): array
    {
        $out = [];
        // Fixed minute boundary keeps the metadata stable within a read/render.
        $expires = now()->startOfMinute()->addMinutes(30);
        $image = fn (array $file): array => ['src' => URL::temporarySignedRoute('sites.asset', $expires, ['set' => $this->hash, 'file' => $file['file']], absolute: false), 'width' => $file['width'], 'height' => $file['height']];
        foreach ($this->assets as $asset) {
            $this->asset($asset['handle']);
            $out[$asset['handle']] = $image($asset['master']);
            if (($asset['variants'] ?? []) !== []) {
                $out[$asset['handle']]['variants'] = array_map($image, $asset['variants']);
                $out[$asset['handle']]['sizes'] = $asset['sizes'];
            }
        }

        return $out;
    }
}
