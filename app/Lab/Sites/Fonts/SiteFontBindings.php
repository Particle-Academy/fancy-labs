<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use FancyCms\Exceptions\FontResolutionException;
use FancyCms\Render\FontAssets;
use Illuminate\Support\Facades\DB;
use JsonException;

/** Host-only immutable bindings. Reads never resolve through the current active family pointer. */
final readonly class SiteFontBindings
{
    public function __construct(private SiteFontStore $store, private SiteFontManifest $manifests) {}

    private function read(int $laneId, string $revision): ?array
    {
        $row = DB::table('site_font_bindings')->where('lane_id', $laneId)->where('revision', $revision)->first();
        if ($row === null) {
            return null;
        }
        if (strlen($row->bindings_json) > 8192 || ! hash_equals($row->sha256, hash('sha256', $row->bindings_json))) {
            throw new FontResolutionException('invalid-binding');
        }
        try {
            $bindings = json_decode($row->bindings_json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new FontResolutionException('invalid-binding');
        }
        if (! is_array($bindings) || count($bindings) > 8) {
            throw new FontResolutionException('invalid-binding');
        }

        return $bindings;
    }

    private function project(array $doc, callable $select, bool $verifyBytes = false): array
    {
        $bindings = [];
        $assets = [];
        $required = [];
        $hostFailure = null;
        try {
            FontAssets::prepare($doc, function (array $ref) use ($select, $verifyBytes, &$bindings, &$assets, &$required, &$hostFailure): ?array {
                $key = $ref['source'].':'.$ref['family'];
                try {
                    $sha = $bindings[$key] ??= $select($key, $ref);
                    if (! is_string($sha)) {
                        throw new FontResolutionException('missing-font');
                    }
                    if (DB::table('site_font_manifests')->where('sha256', $sha)->where('family', $ref['family'])->where('source', $ref['source'])->whereNotNull('verified_at')->doesntExist()) {
                        throw new FontResolutionException('font-not-admitted');
                    }
                    $asset = $assets[$key] ??= $this->manifests->asset($sha, $verifyBytes);
                } catch (FontImportRefused) {
                    $hostFailure = new FontResolutionException('font-unavailable');
                    throw $hostFailure;
                } catch (FontResolutionException $error) {
                    $hostFailure = $error;
                    throw $error;
                }
                foreach ($ref['weights'] as $weight) {
                    foreach ($ref['styles'] as $style) {
                        $face = ['family' => 'cms-font-'.$sha, 'weight' => $weight, 'style' => $style];
                        $required[json_encode($face, JSON_THROW_ON_ERROR)] = $face;
                    }
                }

                return $asset;
            });
        } catch (FontResolutionException $error) {
            // The CMS intentionally masks callback exceptions. Restore only our safe constant reasons.
            throw $hostFailure ?? $error;
        }
        if (count($required) > 16) {
            throw new FontResolutionException('too-many-fonts');
        }
        ksort($bindings, SORT_STRING);
        ksort($assets, SORT_STRING);
        ksort($required, SORT_STRING);
        $json = json_encode((object) $bindings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return ['bindings' => $bindings, 'bindingSha256' => hash('sha256', $json), 'assets' => $assets, 'required' => array_values($required)];
    }

    /** Called inside SiteSessions' lane lock and database transaction. Retained families keep their prior pin. */
    public function pin(int $laneId, string $revision, array $doc, ?string $previousRevision = null): void
    {
        $previous = $previousRevision === null ? [] : ($this->read($laneId, $previousRevision) ?? []);
        $existing = $this->read($laneId, $revision);
        $projected = $this->project($doc, fn (string $key, array $ref) => $existing !== null ? ($existing[$key] ?? null) : ($previous[$key] ?? $this->store->active($ref['source'], $ref['family'])));
        if ($projected['bindings'] === []) {
            return;
        }
        $json = json_encode((object) $projected['bindings'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        DB::table('site_font_bindings')->insertOrIgnore(['lane_id' => $laneId, 'revision' => $revision, 'sha256' => $projected['bindingSha256'], 'bindings_json' => $json, 'created_at' => now()]);
        if ($this->read($laneId, $revision) !== $projected['bindings']) {
            throw new FontResolutionException('invalid-binding');
        }
    }

    /**
     * The pinned family => manifest map for a lane at a revision (empty when the
     * page names no font). What a saved site configuration carries, so it
     * renders after the lane's own rows are gone (App\Lab\Sites\SiteConfigs).
     *
     * @return array<string,string>
     */
    public function bindings(int $laneId, string $revision): array
    {
        return $this->read($laneId, $revision) ?? [];
    }

    /** {@see resolve()} from a saved binding map instead of the lane's rows. */
    public function resolveBindings(array $bindings, array $doc): array
    {
        return $this->project($doc, static fn (string $key): ?string => is_string($bindings[$key] ?? null) ? $bindings[$key] : null);
    }

    public function resolve(int $laneId, string $revision, array $doc, bool $verifyBytes = false): array
    {
        $bindings = null;

        return $this->project($doc, function (string $key) use ($laneId, $revision, &$bindings): ?string {
            $bindings ??= $this->read($laneId, $revision) ?? [];

            return $bindings[$key] ?? null;
        }, $verifyBytes);
    }
}
