<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Tests\LabTests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use JsonException;

/** Host-only import; there is deliberately no generation/upload tool or route. */
final class SiteAssets
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    public function import(array $manifest, string $directory): array
    {
        $encoded = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->validate($manifest, $encoded);
        $brief = $manifest['brief'];
        $row = DB::table('lab_tests')->where('slug', $brief['slug'])->where('digest', $brief['digest'])->where('lab', 'sites')->where('status', 'approved')->first();
        if ($row === null || ! hash_equals((string) $row->digest, LabTests::specOf((new LabTests)->find((int) $row->id))->digest())) {
            self::refuse();
        }
        $hash = hash('sha256', $encoded);
        $existing = DB::table('site_asset_sets')->where('brief_digest', $brief['digest'])->first();
        if ($existing !== null && ! hash_equals($existing->sha256, $hash)) {
            throw new SiteRefused('asset_set_immutable');
        }
        $root = realpath($directory);
        if ($root === false || ! is_dir($root)) {
            self::refuse();
        }
        $files = self::files($manifest);
        // Validate ALL files before registering anything. Never follow a symlink
        // out of the operator-supplied import directory, even for a hashed name.
        foreach ($files as $record) {
            $path = realpath($root.DIRECTORY_SEPARATOR.$record['file']);
            if ($path === false || dirname($path) !== $root || ! is_file($path)) {
                self::refuse();
            }
            self::verifyFile($path, $record, decode: true);
        }
        $disk = Storage::disk('local');
        foreach ($files as $record) {
            $relative = 'site-assets/'.$record['file'];
            if ($disk->exists($relative)) {
                self::verifyFile($disk->path($relative), $record);
            } elseif (! $disk->put($relative, self::verifyFile($root.DIRECTORY_SEPARATOR.$record['file'], $record))) {
                throw new SiteRefused('asset_storage_failed');
            }
            self::verifyFile($disk->path($relative), $record);
        }
        // Unique brief_digest makes concurrent different imports fail closed.
        DB::table('site_asset_sets')->insertOrIgnore(['sha256' => $hash, 'brief_digest' => $brief['digest'], 'manifest_json' => $encoded, 'created_at' => now()]);
        if (DB::table('site_asset_sets')->where('brief_digest', $brief['digest'])->value('sha256') !== $hash) {
            throw new SiteRefused('asset_set_immutable');
        }

        return ['manifestHash' => $hash, 'briefDigest' => $brief['digest']];
    }

    public function forLane(int $laneId): SiteAssetSet
    {
        $run = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->where('lab_lanes.id', $laneId)->where('lab_runs.lab', 'sites')->select('lab_runs.digest')->first();
        if ($run === null) {
            throw new SiteRefused('lane_missing');
        }
        $page = DB::table('site_pages')->where('lane_id', $laneId)->first(['asset_set_sha256']);
        $hash = $page === null ? DB::table('site_asset_sets')->where('brief_digest', $run->digest)->value('sha256') : $page->asset_set_sha256;
        if ($hash === null) {
            return new SiteAssetSet($run->digest, null, []);
        }
        $set = $this->byHash($hash);
        if (! hash_equals($run->digest, $set->briefDigest)) {
            self::refuse();
        }

        return $set;
    }

    public function byHash(string $hash): SiteAssetSet
    {
        $row = DB::table('site_asset_sets')->where('sha256', $hash)->first();
        if ($row === null || ! hash_equals($hash, hash('sha256', $row->manifest_json))) {
            self::refuse();
        }
        try {
            $manifest = json_decode($row->manifest_json, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($manifest)) {
                self::refuse();
            }
            $this->validate($manifest, $row->manifest_json);
        } catch (JsonException) {
            self::refuse();
        }
        if ($manifest['brief']['digest'] !== $row->brief_digest) {
            self::refuse();
        }

        return new SiteAssetSet($row->brief_digest, $hash, $manifest['assets']);
    }

    public static function files(array $manifest): array
    {
        $files = [];
        foreach ($manifest['assets'] as $asset) {
            foreach ([$asset['master'], ...($asset['variants'] ?? [])] as $file) {
                if (isset($files[$file['file']]) && $files[$file['file']] !== $file) {
                    self::refuse();
                }
                $files[$file['file']] = $file;
            }
        }

        return $files;
    }

    public static function verifyFile(string $path, array $record, bool $decode = false): string
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size !== $record['bytes'] || $size > self::MAX_BYTES) {
            self::refuse();
        }
        $stream = @fopen($path, 'rb');
        $bytes = $stream === false ? false : stream_get_contents($stream, self::MAX_BYTES + 1);
        if (is_resource($stream)) {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) !== $record['bytes'] || ! hash_equals($record['sha256'], hash('sha256', $bytes))) {
            self::refuse();
        }
        $measured = @getimagesizefromstring($bytes);
        if ($measured === false || $measured[0] !== $record['width'] || $measured[1] !== $record['height'] || ($measured['mime'] ?? null) !== $record['mime']) {
            self::refuse();
        }
        if ($decode) {
            if (! function_exists('imagecreatefromstring')) {
                throw new SiteRefused('asset_decoder_unavailable');
            }
            $image = @imagecreatefromstring($bytes);
            if ($image === false || imagesx($image) !== $record['width'] || imagesy($image) !== $record['height']) {
                self::refuse();
            }
            unset($image);
        }

        return $bytes;
    }

    private function validate(array $manifest, string $encoded): void
    {
        if (strlen($encoded) > 131072 || ($manifest['version'] ?? null) !== 1
            || ! is_int($manifest['assetSetVersion'] ?? null) || $manifest['assetSetVersion'] < 1 || $manifest['assetSetVersion'] > 1000000 || ! is_array($manifest['brief'] ?? null)
            || ! is_string($manifest['brief']['slug'] ?? null) || preg_match('/\A[a-z0-9][a-z0-9-]{0,127}\z/D', $manifest['brief']['slug']) !== 1
            || ! is_string($manifest['brief']['digest'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $manifest['brief']['digest']) !== 1
            || ! is_array($manifest['assets'] ?? null) || ! array_is_list($manifest['assets']) || count($manifest['assets']) < 1 || count($manifest['assets']) > 4) {
            self::refuse();
        }
        $handles = [];
        $total = 0;
        foreach ($manifest['assets'] as $asset) {
            if (! is_array($asset) || ! is_string($asset['handle'] ?? null) || preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', $asset['handle']) !== 1
                || isset($handles[$asset['handle']]) || ! is_string($asset['role'] ?? null) || preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', $asset['role']) !== 1
                || ! is_string($asset['alt'] ?? null) || trim($asset['alt']) === '' || strlen($asset['alt']) > 1000
                || ($asset['synthetic'] ?? null) !== true || ! is_array($asset['provenance'] ?? null)
                || ! is_array($asset['master'] ?? null) || ! is_array($asset['variants'] ?? []) || ! array_is_list($asset['variants'] ?? []) || count($asset['variants'] ?? []) > 3) {
                self::refuse();
            }
            $handles[$asset['handle']] = true;
            $master = $asset['master'];
            $this->record($master);
            $widths = [];
            foreach ($asset['variants'] ?? [] as $variant) {
                $this->record($variant);
                if (isset($widths[$variant['width']]) || $variant['width'] > $master['width'] || $variant['height'] > $master['height']
                    || $variant['width'] * $master['height'] !== $variant['height'] * $master['width']) {
                    self::refuse();
                }
                $widths[$variant['width']] = true;
            }
            if (($asset['variants'] ?? []) !== [] && (! is_string($asset['sizes'] ?? null) || trim($asset['sizes']) === '' || strlen($asset['sizes']) > 2048
                || preg_match('/[<>\x00-\x1f\x7f]/', $asset['sizes']) === 1)) {
                self::refuse();
            }
            if (($asset['variants'] ?? []) !== []) {
                SiteCaptureImages::size($asset['sizes'], 375);
            }
        }
        foreach (self::files($manifest) as $file) {
            $total += $file['bytes'];
        }
        if ($total > 64 * 1024 * 1024) {
            self::refuse();
        }
    }

    private function record(mixed $file): void
    {
        if (! is_array($file) || ! is_string($file['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $file['sha256']) !== 1
            || ! in_array($file['mime'] ?? null, ['image/png', 'image/jpeg', 'image/webp'], true)
            || ($file['file'] ?? null) !== $file['sha256'].match ($file['mime']) {
                'image/png' => '.png', 'image/jpeg' => '.jpg', 'image/webp' => '.webp'
            }) {
            self::refuse();
        }
        foreach (['width', 'height', 'bytes'] as $key) {
            if (! is_int($file[$key] ?? null) || $file[$key] < 1) {
                self::refuse();
            }
        }
        if ($file['width'] > 4096 || $file['height'] > 4096 || $file['width'] * $file['height'] > 16000000 || $file['bytes'] > self::MAX_BYTES) {
            self::refuse();
        }
    }

    private static function refuse(): never
    {
        throw new SiteRefused('asset_manifest_refused');
    }
}
