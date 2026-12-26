<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/** Host-owned images only; a URL the author supplies is never an asset. */
final class SiteImagePolicy
{
    public static function assert(array $doc, ?string $revision = null, ?SiteAssetSet $assets = null): void
    {
        self::css($doc['theme'] ?? [], $revision);
        $checked = [];
        $count = 0;
        foreach ($doc['nodes'] ?? [] as $node) {
            foreach (['style', 'constraints', 'animations'] as $field) {
                self::css($node[$field] ?? [], $revision);
            }
            if (($node['type'] ?? null) !== 'image') {
                continue;
            }
            if (++$count > 100) {
                throw new SiteRefused('image_source_refused', $revision);
            }
            $props = $node['props'];
            $src = $props['src'] ?? '';
            if ($src !== '' || array_intersect(['srcSet', 'srcset', 'sizes', 'width', 'height'], array_keys($props)) !== []) {
                throw new SiteRefused('image_source_refused', $revision);
            }
            // An empty editor placeholder has no src attribute and cannot fetch.
            if (! array_key_exists('asset', $props)) {
                continue;
            }
            $handle = $props['asset'];
            if (! is_string($handle) || preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', $handle) !== 1 || $assets === null) {
                throw new SiteRefused('image_source_refused', $revision);
            }
            if (isset($checked[$handle])) {
                continue;
            }
            try {
                $asset = $assets->asset($handle);
            } catch (SiteRefused) {
                throw new SiteRefused('image_source_refused', $revision);
            }
            if ($asset === null) {
                throw new SiteRefused('image_source_refused', $revision);
            }
            $checked[$handle] = true;
        }
    }

    private static function css(mixed $value, ?string $revision): void
    {
        if (is_array($value) || is_object($value)) {
            foreach ((array) $value as $item) {
                self::css($item, $revision);
            }

            return;
        }
        if (! is_string($value)) {
            return;
        }
        // The lab needs declarative tokens, gradients and layout, not CSS URL
        // fetches. Reject escapes/comments too, rather than inventing a second
        // CSS parser whose canonicalization could disagree with Chromium.
        if (str_contains($value, '\\') || str_contains($value, '/*')
            || preg_match('/(?:\b(?:url|image|image-set)|-webkit-image-set)\s*\(|@import\b/i', $value) === 1) {
            throw new SiteRefused('image_source_refused', $revision);
        }
    }
}
