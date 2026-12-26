<?php

declare(strict_types=1);

namespace App\KitSite;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class SiteController
{
    public function __invoke(Request $request, ?string $path = null): HttpResponse
    {
        $site = SiteData::get();
        $route = '/'.trim((string) $path, '/');
        $page = SiteData::page($route);
        $status = 200;

        if ($page === null) {
            $status = 404;
            $page = ['route' => $route, 'title' => 'Page not found', 'description' => null, 'doc' => $site['notFound']];
        }

        // A page with a host data context (a report): its inputs come from the
        // query, so the first byte already shows what a shared link asked for.
        $inputs = SiteData::inputs($page, $request->query());
        $extra = is_array($page['data'] ?? null) ? ['data' => (object) SiteData::context($page, $inputs), 'inputs' => (object) $inputs] : [];

        return Inertia::render('Site', [
            'site' => [
                'name' => (string) $site['name'],
                'header' => $site['header'] ?? null,
                'footer' => $site['footer'] ?? null,
                'consent' => (bool) ($site['consent'] ?? false),
            ],
            'page' => [
                'route' => $route,
                'title' => (string) $page['title'],
                'description' => $page['description'] ?? null,
                'doc' => $page['doc'],
            ] + $extra,
            'forms' => (object) ($site['forms'] ?? []),
        ])->toResponse($request)->setStatusCode($status);
    }

    /** A page's data context for the input values in the query: what the page's loadData fetches. */
    public function data(Request $request, ?string $path = null): JsonResponse
    {
        $page = SiteData::page('/'.trim((string) $path, '/'));
        abort_unless($page !== null && is_array($page['data'] ?? null), 404);

        return response()->json((object) SiteData::context($page, SiteData::inputs($page, $request->query())));
    }

    /** Analytics, as the check sees it: one row per beacon, so "before Accept" is countable. */
    public function beacon(Request $request): Response
    {
        DB::table('beacons')->insert(['route' => (string) $request->query('route', ''), 'created_at' => now()]);

        return response('', 204);
    }

    /** @return JsonResponse */
    public function counts()
    {
        return response()->json([
            'submissions' => DB::table('submissions')->count(),
            'beacons' => DB::table('beacons')->count(),
        ]);
    }

    /** The brief's images, copied into the run's data directory by the lab. Content-addressed. */
    public function media(string $file): HttpResponse
    {
        $path = rtrim((string) config('kitsite.data'), '/').'/media/'.$file;
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Cache-Control' => 'max-age=3600']);
    }

    /** A local map tile fixture, so a Map island never reaches a tile CDN. */
    public function tile(int $z, int $x, int $y): Response
    {
        return response((string) file_get_contents(resource_path('kit/tile.png')), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'max-age=3600']);
    }
}
