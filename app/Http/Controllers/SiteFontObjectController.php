<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontProbeUrls;
use App\Lab\Sites\Fonts\SiteFontStore;
use Illuminate\Http\Response;

/** Content-addressed public assets. Raw provider CSS and metadata have no public route. */
final class SiteFontObjectController extends Controller
{
    private function object(string $kind, string $sha, SiteFontStore $store, bool $public = true): Response
    {
        try {
            if ($public && ! $store->admittedObject($kind, $sha)) {
                abort(404);
            }
            $bytes = $store->object($kind, $sha);
        } catch (FontImportRefused) {
            abort(404);
        }

        return response($bytes, 200, [
            'Content-Type' => $kind === 'woff2' ? 'font/woff2' : 'text/plain; charset=UTF-8',
            'Cache-Control' => $public ? 'public, max-age=31536000, immutable' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function font(string $sha, SiteFontStore $store): Response
    {
        return $this->object('woff2', $sha, $store);
    }

    public function licence(string $sha, SiteFontStore $store): Response
    {
        return $this->object('licence', $sha, $store);
    }

    public function notice(string $sha, SiteFontStore $store): Response
    {
        return $this->object('notice', $sha, $store);
    }

    public function probe(string $manifest, string $sha, string $expires, string $signature, SiteFontStore $store): Response
    {
        if (! FontProbeUrls::valid($manifest, $sha, $expires, $signature)) {
            abort(403);
        }
        if (! $store->linkedObject($manifest, 'woff2', $sha)) {
            abort(404);
        }

        return $this->object('woff2', $sha, $store, false);
    }
}
