<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Tests\TestSpec;
use FancyCms\Document\Icons;
use FancyCms\Document\PageJson;
use FancyCms\Exceptions\FontResolutionException;
use Illuminate\Support\Facades\DB;

/** Read-only authoritative state; opening a page never starts or resets a run. */
final class SiteLiveState
{
    public static function isSiteLane(int $id): bool
    {
        return DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->where('lab_lanes.id', $id)->where('lab_runs.lab', TestSpec::LAB_SITES)->exists();
    }

    public function read(int $id): array
    {
        return DB::transaction(function () use ($id): array {
            $lane = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
                ->where('lab_lanes.id', $id)->where('lab_runs.lab', TestSpec::LAB_SITES)
                ->select('lab_lanes.id', 'lab_lanes.run_id', 'lab_lanes.status')->first();
            if ($lane === null) {
                throw new SiteRefused('lane_missing');
            }
            $page = null;
            if (DB::table('site_pages')->where('lane_id', $id)->exists()) {
                $sessions = new SiteSessions;
                $page = $sessions->get($id);
                // Host-owned preview data, outside PageDoc and agent tool results.
                // Resolve the selected package glyphs at this same revision so
                // SSR and hydration need no lazy full-catalogue browser import.
                $icons = [];
                foreach ($page['doc']['nodes'] as $node) {
                    if ($node['type'] === 'icon' && Icons::validProps($node['props'])) {
                        $icons[$node['props']['name']] = Icons::glyph($node['props']['name']);
                    }
                }
                $page['icons'] = (object) $icons;
                $page['images'] = (object) (new SiteAssets)->forLane($id)->images();
                try {
                    $fonts = app(SiteFontBindings::class)->resolve($id, $page['revision'], $page['doc']);
                    $page['fonts'] = $fonts['assets'];
                    $page['font_error'] = null;
                } catch (FontResolutionException) {
                    $page['fonts'] = [];
                    $page['font_error'] = ['code' => 'font_unavailable'];
                }
                $page['doc'] = json_decode(PageJson::encodeDocument($page['doc']), false, 128, JSON_THROW_ON_ERROR);
                $page['finished'] = $sessions->finished($id);
            }
            $events = DB::table('site_page_events')->where('lane_id', $id)->orderByDesc('id')->limit(50)
                ->get(['id', 'revision', 'kind', 'actor', 'op_count', 'delivery', 'attempts', 'failure_code', 'created_at'])
                ->reverse()->values()->map(static fn (object $row): array => (array) $row)->all();

            return ['lane' => (array) $lane, 'page' => $page, 'events' => $events, 'live_enabled' => config('site-live.enabled') === true];
        });
    }
}
