<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Prism\Browser\Capture\CapturedPage;
use Prism\Browser\Exceptions\BrowserRefused;

/** Inert capture markup and a closed sizes grammar at the SDK's fixed DPR 1. */
final class SiteCaptureImages
{
    public static function document(array $doc): array
    {
        foreach ($doc['nodes'] as &$node) {
            if ($node['type'] === 'image') {
                $node['props']['loading'] = 'eager';
            }
        }
        unset($node);

        return $doc;
    }

    public static function size(string $sizes, int $width): float
    {
        if ($width < 1 || $width > 16384 || strlen($sizes) > 2048) {
            throw new SiteRefused('image_sizes_refused');
        }
        $parts = explode(',', $sizes);
        if (count($parts) > 4) {
            throw new SiteRefused('image_sizes_refused');
        }
        $selected = null;
        foreach ($parts as $index => $part) {
            if (preg_match('/\A(?:\((min|max)-width:\s*([0-9]{1,5})px\)\s+)?([0-9]{1,5}(?:\.[0-9]{1,3})?)(px|vw)\z/D', trim($part), $match) !== 1) {
                throw new SiteRefused('image_sizes_refused');
            }
            $condition = $match[1];
            $boundary = $condition === '' ? null : (int) $match[2];
            $amount = (float) $match[3];
            $unit = $match[4];
            if (($index === count($parts) - 1) !== ($condition === '') || ($boundary !== null && $boundary > 16384)
                || $amount <= 0 || $amount > ($unit === 'vw' ? 100 : 4096)) {
                throw new SiteRefused('image_sizes_refused');
            }
            $matches = $condition === '' || ($condition === 'max' && $width <= $boundary) || ($condition === 'min' && $width >= $boundary);
            if ($selected === null && $matches) {
                $selected = $unit === 'vw' ? $width * $amount / 100 : $amount;
            }
        }

        return $selected;
    }

    public static function select(array $asset, int $width): array
    {
        if (($asset['variants'] ?? []) === []) {
            return $asset['master'];
        }
        $slot = self::size($asset['sizes'], $width);
        $variants = $asset['variants'];
        usort($variants, static fn (array $a, array $b): int => $a['width'] <=> $b['width']);
        foreach ($variants as $variant) {
            if ($variant['width'] >= $slot) {
                return $variant;
            }
        }

        return $variants[array_key_last($variants)];
    }

    public static function evidence(array $doc, SiteAssetSet $set, int $width): array
    {
        $images = [];
        $resolved = [];
        foreach ($doc['nodes'] as $node) {
            if ($node['type'] !== 'image' || ! isset($node['props']['asset'])) {
                continue;
            }
            $handle = $node['props']['asset'];
            $asset = $resolved[$handle] ??= $set->asset($handle) ?? throw new SiteRefused('image_source_refused');
            $selected = self::select($asset, $width);
            $images[] = ['id' => $node['id'], 'asset' => $handle, 'masterSha256' => $asset['master']['sha256'],
                'selectedSha256' => $selected['sha256'], 'file' => $selected['file'], 'width' => $selected['width'], 'height' => $selected['height']];
        }

        return ['manifestHash' => $set->hash, 'viewportWidth' => $width, 'dpr' => 1,
            'selectionMethod' => 'manifest-sizes-dpr-1', 'images' => $images];
    }

    public static function verifiedEvidence(array $doc, SiteAssetSet $set, CapturedPage $page, string $origin): array
    {
        $expected = self::evidence($doc, $set, $page->width);
        $facts = $page->facts;
        if ($facts === null || $facts->imagesTotal !== count($expected['images']) || count($facts->images) !== count($expected['images'])) {
            self::mismatch($facts?->images ?? []);
        }
        $paths = [];
        foreach ($expected['images'] as $image) {
            $paths[] = URL::route('sites.asset', ['set' => $set->hash, 'file' => $image['file']], absolute: false);
        }
        $actual = [];
        foreach ($facts->images as $image) {
            $src = $image['src'];
            if (self::origin($src) === null || self::origin($src) !== self::origin($origin)
                || $image['natural_width'] < 1 || $image['natural_height'] < 1
                || ! URL::hasValidRelativeSignature(Request::create($src))) {
                self::mismatch($facts->images);
            }
            $actual[] = parse_url($src, PHP_URL_PATH);
        }
        sort($paths);
        sort($actual);
        if ($paths !== $actual) {
            self::mismatch($facts->images);
        }

        return [...$expected, 'selectionVerified' => true, 'measurementSource' => 'sdk-page-facts',
            'measuredImages' => array_map(self::safeSource(...), $facts->images)];
    }

    public static function failure(BrowserRefused $error): array
    {
        $context = $error->context();
        $out = ['code' => $error->code()];
        if (isset($context['failed_images'])) {
            $out['failed_images'] = array_map(self::safeSource(...), array_slice($context['failed_images'], 0, 100));
            $out['failed_images_total'] = $context['failed_images_total'];
        }
        if (isset($context['images'])) {
            $out['observed_images'] = array_map(self::safeSource(...), array_slice($context['images'], 0, 100));
        }
        if (is_array($context['failed_fonts'] ?? null) && is_int($context['failed_fonts_total'] ?? null)
            && $context['failed_fonts_total'] >= 1 && $context['failed_fonts_total'] <= 16) {
            $fonts = [];
            foreach (array_slice($context['failed_fonts'], 0, 16) as $face) {
                if (is_array($face) && is_string($face['family'] ?? null) && preg_match('/\Acms-font-[a-f0-9]{64}\z/D', $face['family'])
                    && is_int($face['weight'] ?? null) && $face['weight'] >= 1 && $face['weight'] <= 1000
                    && in_array($face['style'] ?? null, ['normal', 'italic'], true)
                    && in_array($face['status'] ?? null, ['missing', 'unloaded', 'error', 'fallback_rendered'], true)) {
                    $fonts[] = array_intersect_key($face, array_flip(['family', 'weight', 'style', 'status']));
                }
            }
            if ($fonts !== []) {
                $out['failed_fonts'] = $fonts;
                $out['failed_fonts_total'] = $context['failed_fonts_total'];
            }
        }

        return $out;
    }

    private static function safeSource(array $image): array
    {
        $src = $image['src'] ?? '';
        // Preserve the exact selected origin/path, without leaking expiring
        // signed capabilities, credentials or query data into saved reports.
        $parts = is_string($src) ? parse_url($src) : false;
        $safe = is_array($parts) && in_array($parts['scheme'] ?? null, ['http', 'https'], true) && isset($parts['host'])
            ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '/') : '[unavailable source]';

        return [...array_intersect_key($image, array_flip(['natural_width', 'natural_height', 'complete', 'decoded'])), 'src' => substr($safe, 0, 2048)];
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);

        return $scheme.'://'.strtolower($parts['host']).':'.($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    private static function mismatch(array $images): never
    {
        throw new BrowserRefused('capture_images_mismatch', 'The measured image sources do not match the pinned manifest.', ['images' => array_slice($images, 0, 100)]);
    }
}
