<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Sites\SiteConfigs;
use FancyCms\Exceptions\FontResolutionException;
use FancyCms\Render\PageRenderer;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Saved sites (App\Lab\Sites\SiteConfigs): the list, the viewer in the lab, and
 * the site itself as a visitor gets it.
 *
 * The visitor document (`view`) is what a fancy-cms consumer serves: the PHP
 * PageRenderer's HTML and stylesheet on the first byte, then fancy-cms-ui's
 * CmsPage mounted over it on the client (resources/js/site-viewer.tsx) from the
 * same configuration. A link to another of the site's routes navigates to that
 * page of the saved site. No lab chrome is inside it; the lab page frames it.
 */
final class SiteConfigController extends Controller
{
    public function index(SiteConfigs $configs): InertiaResponse
    {
        return Inertia::render('SitesSaved', ['sites' => $configs->index()]);
    }

    public function show(int $laneId, SiteConfigs $configs): InertiaResponse
    {
        $site = $configs->find($laneId);
        abort_if($site === null, 404, 'No saved site for this lane.');

        return Inertia::render('SiteViewer', ['config' => [
            ...array_diff_key($site, array_flip(['pages', 'header', 'footer', 'notFound', 'fonts'])),
            'pages' => array_map(static fn (array $p): array => ['id' => $p['id'], 'route' => $p['route'], 'title' => $p['title']], $site['pages']),
            'regions' => array_keys(array_filter(['header' => $site['header'], 'footer' => $site['footer'], 'not found page' => $site['notFound']])),
        ]]);
    }

    public function view(int $laneId, SiteConfigs $configs, ?string $path = null): Response
    {
        $view = $configs->view($laneId, '/'.($path ?? ''));
        abort_if($view === null, 404, 'No saved site for this lane.');
        if ($view['page'] === null) {
            return response('This saved site has no page at '.e(SiteConfigs::route($path ?? '')).'.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $images = $view['images'];
        $fonts = $view['fonts'];
        $imageResolver = static fn (string $handle): ?array => $images[$handle] ?? null;
        $fontResolver = static fn (array $ref): ?array => $fonts[$ref['source'].':'.$ref['family']] ?? null;
        $parts = [];
        foreach (['header' => $view['header'], 'page' => $view['page']['doc'], 'footer' => $view['footer']] as $region => $doc) {
            if ($doc === null) {
                continue;
            }
            try {
                $rendered = PageRenderer::render($doc, [], $imageResolver, $fontResolver, 'swap');
            } catch (FontResolutionException) {
                // The page still renders, in the fallback stack, rather than not at all.
                $rendered = PageRenderer::render($doc, [], $imageResolver, null, 'swap');
            }
            $parts[$region] = ['html' => $rendered['html'], 'style' => PageRenderer::styleTag($doc, $rendered['css'])];
        }

        $base = '/sites/saved/'.$laneId.'/view';
        $payload = [
            'base' => $base,
            'route' => $view['page']['route'],
            'routes' => array_map(static fn (array $p): array => ['route' => $p['route'], 'title' => $p['title']], $view['pages']),
            'page' => SiteConfigs::object($view['page']['doc']),
            'header' => $view['header'] === null ? null : SiteConfigs::object($view['header']),
            'footer' => $view['footer'] === null ? null : SiteConfigs::object($view['footer']),
            'images' => (object) $images,
            'fonts' => (object) $fonts,
            'icons' => (object) $view['icons'],
        ];

        $nonce = bin2hex(random_bytes(16));
        Vite::useCspNonce($nonce);
        $scripts = ["'self'", "'nonce-{$nonce}'"];
        $connect = ["'self'"];
        if (Vite::isRunningHot()) {
            $hot = rtrim((string) file_get_contents(Vite::hotFile()));
            $scripts[] = $hot;
            $connect[] = $hot;
            $connect[] = preg_replace('/^http/', 'ws', $hot);
        }

        return response()->view('site-viewer', [
            'title' => $view['page']['title'],
            'description' => $view['page']['description'],
            'parts' => $parts,
            'regions' => $view['header'] !== null || $view['footer'] !== null,
            'payload' => $payload,
            'nonce' => $nonce,
        ], $view['status'], [
            'Content-Security-Policy' => "default-src 'none'; script-src ".implode(' ', $scripts)."; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; media-src 'self'; connect-src ".implode(' ', $connect)."; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, noarchive',
        ]);
    }
}
