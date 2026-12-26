<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontProbe;
use FancyCms\Document\PageDoc;
use FancyCms\Render\PageRenderer;
use Illuminate\Http\Response;

/** Signed, inert admission document, rendered by the same published CMS as a site. */
final class SiteFontProbeController extends Controller
{
    public function show(string $manifest, int $batch, FontProbe $probe): Response
    {
        $nonce = bin2hex(random_bytes(16));
        $headers = [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; script-src 'none'; style-src 'nonce-{$nonce}'; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, noarchive',
        ];
        try {
            $page = $probe->page($manifest, $batch);
            PageDoc::assert($page['doc'], ['text']);
            $rendered = PageRenderer::render($page['doc'], [], null,
                static fn (array $reference): ?array => $page['assets'][$reference['family']] ?? null, 'block');
        } catch (FontImportRefused) {
            return response('Font verification refused.', 422, $headers);
        }
        $baseline = 'html,body{margin:0;padding:0}body{overflow-wrap:anywhere}.font-probe-italic{font-style:italic}';
        $html = '<!doctype html><html lang="en" data-prism-capture-ready><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Font verification</title><style nonce="'.$nonce.'">'.$baseline.$rendered['css'].'</style></head><body>'.$rendered['html'].'</body></html>';

        return response($html, 200, $headers);
    }
}
