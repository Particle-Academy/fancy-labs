<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Lanes\LaneActivity;
use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Tests\TestSpec;
use FancyCms\Document\Icons;
use FancyCms\Document\PageDoc;
use FancyCms\Document\PageJson;
use FancyCms\Exceptions\FontResolutionException;
use FancyCms\PageSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use JsonException;
use Throwable;

/**
 * The site a website lane left behind, saved as fancy-cms configuration
 * (owner, 2026-11-13): "every Charlotte site build in the lab must save its
 * final site configuration ... to the database, keyed to its run and lane".
 *
 * ## What is saved
 *
 * A site, not a page, because that is what a builder makes and what a visitor
 * navigates: `pages` (each with its route, title and PageDoc), the shared
 * `header` / `footer` regions and a `notFound` page when the site has them, and
 * the pins it renders with: the brief's content-addressed image set and the
 * font family => manifest map. Today's sites lanes build one page (Charlotte's
 * page session, `site_pages`), so a saved site has one page at `/`; the shape
 * already holds a multi-page site, which is what the viewer navigates.
 *
 * ## Which revision
 *
 * The FINISHED page when the lane froze one (what the reviewer judged; a later
 * human edit in the live editor is not the build). A build that never finished
 * saves its last DRAFT, marked `draft`, so a failed build can still be looked
 * at as what it got to.
 *
 * ## Reused, not parallel
 *
 * It reads the same `site_pages` row, image set and font bindings the capture
 * (SiteRenderController) and the live editor (SiteLiveState) read, and the
 * viewer renders with the same PageRenderer and fancy-cms-ui. It is a copy
 * because the lane's own rows are deleted with the run and edited by hand
 * afterwards; the saved site is what the build produced.
 */
final class SiteConfigs
{
    public const VERSION = 1;

    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * Save (or refresh) a lane's site. Returns the saved state, or the reason
     * there is nothing to save.
     *
     * @return array{state: ?string, reason: ?string}
     */
    public function capture(int $laneId, bool $backfill = false): array
    {
        $lane = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->where('lab_lanes.id', $laneId)->where('lab_runs.lab', TestSpec::LAB_SITES)
            ->select('lab_lanes.id', 'lab_lanes.run_id', 'lab_lanes.builder', 'lab_lanes.model', 'lab_lanes.reference', 'lab_runs.test_id')
            ->first();
        if ($lane === null) {
            return ['state' => null, 'reason' => 'not a website lane'];
        }
        $row = DB::table('site_pages')->where('lane_id', $laneId)->first();
        if ($row === null) {
            return ['state' => null, 'reason' => 'no page was ever started'];
        }

        try {
            if ($row->finished_revision !== null && $row->finished_document_json !== null) {
                [$state, $revision, $doc] = ['finished', (string) $row->finished_revision, PageJson::decodeDocument($row->finished_document_json)];
            } else {
                $read = PageSession::fromJson($row->session_json, SiteSessions::nodeTypes())->get();
                [$state, $revision, $doc] = ['draft', (string) $read['revision'], $read['doc']];
            }
            PageDoc::assert($doc, SiteSessions::nodeTypes());
            $fonts = app(SiteFontBindings::class)->bindings($laneId, $revision);
        } catch (Throwable $e) {
            return ['state' => null, 'reason' => 'the stored page does not validate ('.class_basename($e).')'];
        }

        $title = (string) DB::table('lab_tests')->where('id', $lane->test_id)->value('title');
        $config = [
            'v' => self::VERSION,
            'name' => $title,
            'pages' => [[
                'id' => 'home',
                'route' => '/',
                'title' => (string) ($doc['meta']['title'] ?? $title),
                'description' => is_string($doc['meta']['seo']['description'] ?? null) ? $doc['meta']['seo']['description'] : null,
                'doc' => self::object($doc),
            ]],
            'header' => null,
            'footer' => null,
            'notFound' => null,
            'assets' => ['image_set' => $row->asset_set_sha256, 'fonts' => (object) $fonts],
        ];
        $json = json_encode($config, self::FLAGS);
        $existing = DB::table('lab_site_configs')->where('lane_id', $laneId)->first();
        $values = [
            'run_id' => (int) $lane->run_id, 'test_id' => (int) $lane->test_id, 'builder' => (string) $lane->builder, 'model' => $lane->model,
            'state' => $state, 'revision' => $revision, 'config_json' => $json, 'config_sha256' => hash('sha256', $json),
            'page_count' => count($config['pages']), 'updated_at' => now(),
        ];
        if ($existing === null) {
            DB::table('lab_site_configs')->insert($values + ['lane_id' => $laneId, 'created_at' => now(), 'backfilled_at' => $backfill ? now() : null]);
        } else {
            DB::table('lab_site_configs')->where('id', $existing->id)->update($values);
        }

        return ['state' => $state, 'reason' => null];
    }

    /**
     * The viewer URL for a lane's saved site, or null. Read on every run-room
     * poll, so it must never break one: a missing table (code ahead of its
     * migration) or any read failure is logged and reads as "no saved site".
     */
    public static function urlFor(int $laneId): ?string
    {
        try {
            // Asked first, not caught after: on Postgres a failed query inside a
            // caller's transaction aborts the whole transaction.
            if (! self::available()) {
                return null;
            }

            return DB::table('lab_site_configs')->where('lane_id', $laneId)->exists() ? '/sites/saved/'.$laneId : null;
        } catch (Throwable $e) {
            Log::warning('Saved-site lookup failed; the lane reads as having none.', ['lane' => $laneId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * At the end of a lane: never lets saving the site fail the lane it records.
     * A failure is logged and noted on the lane's activity, and the lane goes on.
     */
    public function captureQuietly(int $laneId): void
    {
        try {
            if (! self::available()) {
                throw new \RuntimeException('the lab_site_configs table does not exist yet (run the migration)');
            }
            $this->capture($laneId);
        } catch (Throwable $e) {
            Log::warning('The lane\'s site configuration could not be saved.', ['lane' => $laneId, 'error' => $e->getMessage()]);
            try {
                LaneActivity::record($laneId, 'site.config_not_saved', 'The site configuration could not be saved: '.mb_substr($e->getMessage(), 0, 300), null, 'warning');
            } catch (Throwable) {
                // The log line above is the record.
            }
        }
    }

    /**
     * Recover a saved site for every website page lane that has none, from its
     * stored `site_pages` row.
     *
     * @return array{saved: array{finished:int, draft:int}, already: int, unrecoverable: array<string, list<int>>, other_kinds: array<string,int>}
     */
    public function backfill(bool $dryRun = false): array
    {
        $out = ['saved' => ['finished' => 0, 'draft' => 0], 'already' => 0, 'unrecoverable' => [], 'other_kinds' => []];
        $lanes = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->join('lab_tests', 'lab_tests.id', '=', 'lab_runs.test_id')
            ->where('lab_runs.lab', TestSpec::LAB_SITES)
            ->orderBy('lab_lanes.id')->get(['lab_lanes.id', 'lab_tests.kind']);
        foreach ($lanes as $lane) {
            $kind = (string) $lane->kind;
            if ($kind !== 'page' && $kind !== '') {
                // A kit site, copilot, passkeys or sidecar lane serves a
                // hand-written reference through a host; no builder made a site.
                $out['other_kinds'][$kind] = ($out['other_kinds'][$kind] ?? 0) + 1;

                continue;
            }
            if (DB::table('lab_site_configs')->where('lane_id', $lane->id)->exists()) {
                $out['already']++;

                continue;
            }
            if ($dryRun) {
                $row = DB::table('site_pages')->where('lane_id', $lane->id)->first(['finished_revision']);
                if ($row === null) {
                    $out['unrecoverable']['no page was ever started'][] = (int) $lane->id;
                } else {
                    $out['saved'][$row->finished_revision === null ? 'draft' : 'finished']++;
                }

                continue;
            }
            $result = $this->capture((int) $lane->id, backfill: true);
            if ($result['state'] === null) {
                $out['unrecoverable'][(string) $result['reason']][] = (int) $lane->id;
            } else {
                $out['saved'][$result['state']]++;
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> every saved site, newest first */
    public function index(): array
    {
        return DB::table('lab_site_configs')
            ->leftJoin('lab_tests', 'lab_tests.id', '=', 'lab_site_configs.test_id')
            ->orderByDesc('lab_site_configs.lane_id')
            ->get(['lab_site_configs.*', 'lab_tests.title as test_title'])
            ->map(fn (object $r): array => self::meta($r) + ['test_title' => $r->test_title])
            ->all();
    }

    /**
     * One saved site: its meta, and its config decoded with every document as
     * a fancy-cms PageDoc array.
     *
     * @return array<string,mixed>|null
     */
    public function find(int $laneId): ?array
    {
        $row = DB::table('lab_site_configs')->where('lane_id', $laneId)->first();
        if ($row === null) {
            return null;
        }
        try {
            $config = json_decode($row->config_json, false, 160, JSON_THROW_ON_ERROR);
            $doc = static fn (mixed $d): ?array => is_object($d) ? PageJson::decodeDocument(json_encode($d, self::FLAGS)) : null;
            $pages = [];
            foreach ((array) $config->pages as $page) {
                $pages[] = ['id' => (string) $page->id, 'route' => self::route((string) $page->route), 'title' => (string) $page->title,
                    'description' => isset($page->description) && is_string($page->description) ? $page->description : null, 'doc' => $doc($page->doc)];
            }

            return self::meta($row) + [
                'name' => (string) ($config->name ?? ''),
                'pages' => $pages,
                'header' => $doc($config->header ?? null),
                'footer' => $doc($config->footer ?? null),
                'notFound' => $doc($config->notFound ?? null),
                'image_set' => is_string($config->assets->image_set ?? null) ? $config->assets->image_set : null,
                'fonts' => (array) ($config->assets->fonts ?? []),
            ];
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * What the viewer renders for one route of a saved site: the page (or the
     * site's not-found page), the regions, and the resolved images, fonts and
     * icons every document on screen needs.
     *
     * @return array{status:int, page: array<string,mixed>|null, header: ?array, footer: ?array, images: array, fonts: array, icons: array, font_error: bool}|null
     */
    public function view(int $laneId, string $route): ?array
    {
        $site = $this->find($laneId);
        if ($site === null) {
            return null;
        }
        $route = self::route($route);
        $page = collect($site['pages'])->firstWhere('route', $route);
        $status = 200;
        if ($page === null) {
            if ($site['notFound'] === null) {
                return ['status' => 404, 'page' => null] + $site;
            }
            $status = 404;
            $page = ['id' => 'not-found', 'route' => $route, 'title' => (string) ($site['notFound']['meta']['title'] ?? 'Page not found'), 'description' => null, 'doc' => $site['notFound']];
        }
        $docs = array_values(array_filter([$site['header'], $page['doc'], $site['footer']]));

        $images = [];
        if ($site['image_set'] !== null) {
            try {
                $images = (new SiteAssets)->byHash($site['image_set'])->images();
            } catch (SiteRefused) {
                $images = [];
            }
        }
        $fonts = [];
        $fontError = false;
        foreach ($docs as $doc) {
            try {
                $fonts += app(SiteFontBindings::class)->resolveBindings($site['fonts'], $doc)['assets'];
            } catch (FontResolutionException) {
                $fontError = true;
            }
        }
        $icons = [];
        foreach ($docs as $doc) {
            foreach ($doc['nodes'] as $node) {
                if (($node['type'] ?? null) === 'icon' && Icons::validProps($node['props'] ?? null)) {
                    $icons[$node['props']['name']] = Icons::glyph($node['props']['name']);
                }
            }
        }

        return ['status' => $status, 'page' => $page, 'images' => $images, 'fonts' => $fonts, 'icons' => $icons, 'font_error' => $fontError] + $site;
    }

    private static ?bool $available = null;

    /** Whether the table exists; remembered once it does, re-asked until then. */
    public static function available(): bool
    {
        if (self::$available === true) {
            return true;
        }

        self::$available = Schema::hasTable('lab_site_configs') ? true : null;

        return self::$available === true;
    }

    /** For tests that drop the table. */
    public static function forgetAvailability(): void
    {
        self::$available = null;
    }

    /** A PageDoc as the JSON object fancy-cms-ui reads (empty maps stay objects). */
    public static function object(array $doc): object
    {
        return json_decode(PageJson::encodeDocument($doc), false, 128, JSON_THROW_ON_ERROR);
    }

    public static function route(string $path): string
    {
        return '/'.trim($path, '/');
    }

    /** @return array<string,mixed> */
    private static function meta(object $r): array
    {
        return [
            'id' => (int) $r->id, 'run_id' => (int) $r->run_id, 'lane_id' => (int) $r->lane_id, 'test_id' => (int) $r->test_id,
            'builder' => (string) $r->builder, 'model' => $r->model, 'state' => (string) $r->state, 'revision' => $r->revision,
            'page_count' => (int) $r->page_count, 'backfilled' => $r->backfilled_at !== null,
            'saved_at' => (string) $r->updated_at, 'url' => '/sites/saved/'.$r->lane_id, 'view_url' => '/sites/saved/'.$r->lane_id.'/view',
            'run_url' => '/runs/'.$r->run_id.'?lane='.$r->lane_id,
        ];
    }
}
