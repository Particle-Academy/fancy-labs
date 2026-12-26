<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteCaptureImages;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteSessions;
use FancyCms\Document\PageDoc;
use FancyCms\Exceptions\FontResolutionException;
use FancyCms\Render\PageRenderer;
use Illuminate\Http\Response;
use InvalidArgumentException;
use JsonException;

/** Capability-protected immutable HTML for the capture, outside session middleware. */
final class SiteRenderController extends Controller
{
    public function show(int $laneId, SiteSessions $sessions): Response
    {
        $nonce = bin2hex(random_bytes(16));
        $headers = [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; script-src 'none'; style-src 'nonce-{$nonce}'; img-src 'self'; font-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex, noarchive',
        ];
        try {
            // A signed `revision` names the DRAFT at that revision (the design
            // critic's capture, mid-turn); without it, the frozen review page.
            $revision = request()->query('revision');
            $snapshot = is_string($revision) && $revision !== ''
                ? $sessions->draftSnapshot($laneId, $revision)
                : $sessions->reviewSnapshot($laneId);
            $doc = SiteCaptureImages::document($snapshot['doc']);
            PageDoc::assert($doc, SiteSessions::nodeTypes());
            $set = (new SiteAssets)->forLane($laneId);
            $images = $set->images();
            $fonts = app(SiteFontBindings::class)->resolve($laneId, $snapshot['revision'], $doc);
            $rendered = PageRenderer::render($doc, [], static fn (string $handle): ?array => $images[$handle] ?? null,
                static fn (array $ref): ?array => $fonts['assets'][$ref['source'].':'.$ref['family']] ?? null, 'block');
        } catch (FontResolutionException) {
            return response('Required font unavailable.', 422, $headers);
        } catch (SiteRefused $error) {
            if (in_array($error->reason, ['image_source_refused', 'asset_manifest_refused'], true)) {
                return response('Page validation refused.', 422, $headers);
            }

            return response('No review page.', 404, $headers);
        } catch (InvalidArgumentException|JsonException) {
            return response('Page validation refused.', 422, $headers);
        }
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $escape($doc['meta']['title']);
        $description = $escape($doc['meta']['seo']['description'] ?? '');
        // The same small host baseline a normal consumer supplies around CmsPage.
        $hostCss = 'html,body{margin:0;padding:0}body{font-family:var(--cms-font-body,system-ui,sans-serif);color:var(--cms-color-ink,#0f172a);background:var(--cms-color-surface,#fff)}';
        $html = '<!doctype html><html lang="en" data-prism-capture-ready><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$title.'</title><meta name="description" content="'.$description.'"><style nonce="'.$nonce.'">'.$hostCss."\n".$rendered['css'].'</style></head><body>'.$rendered['html'].'</body></html>';

        return response($html, 200, $headers);
    }
}
