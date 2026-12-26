<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

/** Path capabilities keep candidate URLs compatible with the CMS's query-free font contract. */
final class FontProbeUrls
{
    private static function signature(string $manifest, string $sha, string $expires): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new FontImportRefused('font_probe_refused');
        }

        return hash_hmac('sha256', 'site-font-probe:v1:'.$manifest.':'.$sha.':'.$expires, $key);
    }

    public static function font(string $manifest, string $sha): string
    {
        $expires = (string) (now()->getTimestamp() + 600);

        return route('sites.font-probe-asset', ['manifest' => $manifest, 'sha' => $sha, 'expires' => $expires,
            'signature' => self::signature($manifest, $sha, $expires)], absolute: false);
    }

    public static function valid(string $manifest, string $sha, string $expires, string $signature): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/D', $manifest) === 1 && preg_match('/\A[a-f0-9]{64}\z/D', $sha) === 1
            && preg_match('/\A[0-9]{10}\z/D', $expires) === 1 && preg_match('/\A[a-f0-9]{64}\z/D', $signature) === 1
            && (int) $expires > now()->getTimestamp() && (int) $expires <= now()->getTimestamp() + 600
            && hash_equals(self::signature($manifest, $sha, $expires), $signature);
    }
}
