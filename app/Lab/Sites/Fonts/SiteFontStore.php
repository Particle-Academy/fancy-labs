<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use JsonException;

/** Immutable storage primitives. Import/admission services own catalogue and licence policy. */
final class SiteFontStore
{
    private static function refuse(): never
    {
        throw new FontImportRefused('font_storage_refused');
    }

    private static function sha(string $sha): void
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $sha)) {
            self::refuse();
        }
    }

    private static function limit(string $kind): int
    {
        return match ($kind) {
            'woff2' => FontWoff2::MAX_BYTES,
            'licence', 'notice', 'metadata' => 65536,
            'css' => GoogleFontCss::MAX_BYTES,
            default => self::refuse(),
        };
    }

    private static function path(string $kind, string $sha): string
    {
        self::limit($kind);
        self::sha($sha);

        return Storage::disk('local')->path('site-fonts/objects/'.$kind.'/'.$sha.($kind === 'woff2' ? '.woff2' : '.txt'));
    }

    private static function readFile(string $path, string $sha, int $limit): string
    {
        if (! is_file($path) || is_link($path) || filesize($path) > $limit) {
            self::refuse();
        }
        $bytes = file_get_contents($path, length: $limit + 1);
        if (! is_string($bytes) || strlen($bytes) > $limit || ! hash_equals($sha, hash('sha256', $bytes))) {
            self::refuse();
        }

        return $bytes;
    }

    public function putObject(string $kind, string $bytes): array
    {
        $limit = self::limit($kind);
        if ($bytes === '' || strlen($bytes) > $limit) {
            self::refuse();
        }
        if ($kind === 'woff2') {
            FontWoff2::inspect($bytes);
        }
        $sha = hash('sha256', $bytes);
        $target = self::path($kind, $sha);
        $directory = dirname($target);
        if (! is_dir($directory) && ! mkdir($directory, 0770, true) && ! is_dir($directory)) {
            self::refuse();
        }
        if (file_exists($target) || is_link($target)) {
            if (self::readFile($target, $sha, $limit) !== $bytes) {
                self::refuse();
            }
        } else {
            $temporary = $directory.'/.tmp-'.bin2hex(random_bytes(16));
            $handle = fopen($temporary, 'xb');
            if ($handle === false) {
                self::refuse();
            }
            try {
                $written = 0;
                while ($written < strlen($bytes)) {
                    $count = fwrite($handle, substr($bytes, $written));
                    if ($count === false || $count === 0) {
                        self::refuse();
                    }
                    $written += $count;
                }
                if (! fflush($handle)) {
                    self::refuse();
                }
                fclose($handle);
                $handle = null;
                if (! rename($temporary, $target)) {
                    self::refuse();
                }
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }
        $record = ['sha256' => $sha, 'kind' => $kind, 'bytes' => strlen($bytes)];
        DB::table('site_font_objects')->insertOrIgnore([...$record, 'created_at' => now()]);
        $stored = DB::table('site_font_objects')->where('sha256', $sha)->where('kind', $kind)->first();
        if ($stored === null || (int) $stored->bytes !== $record['bytes']) {
            self::refuse();
        }

        return $record;
    }

    public function object(string $kind, string $sha): string
    {
        $path = self::path($kind, $sha);
        $record = $this->objectRecord($kind, $sha);
        $bytes = self::readFile($path, $sha, self::limit($kind));
        if (strlen($bytes) !== $record['bytes']) {
            self::refuse();
        }

        return $bytes;
    }

    /** Cheap ordinary-read check. Admission, capture and delivery additionally hash the body. */
    public function objectRecord(string $kind, string $sha): array
    {
        $path = self::path($kind, $sha);
        $record = DB::table('site_font_objects')->where('sha256', $sha)->where('kind', $kind)->first();
        clearstatcache(true, $path);
        if ($record === null || (int) $record->bytes < 1 || (int) $record->bytes > self::limit($kind)
            || ! is_file($path) || is_link($path) || filesize($path) !== (int) $record->bytes) {
            self::refuse();
        }

        return ['sha256' => $sha, 'kind' => $kind, 'bytes' => (int) $record->bytes];
    }

    public function linkedObject(string $manifest, string $kind, string $sha): bool
    {
        self::sha($manifest);
        self::sha($sha);
        self::limit($kind);

        return DB::table('site_font_manifest_objects')->where('manifest_sha256', $manifest)->where('kind', $kind)->where('object_sha256', $sha)->exists();
    }

    public function admittedObject(string $kind, string $sha): bool
    {
        self::sha($sha);
        self::limit($kind);

        return DB::table('site_font_manifest_objects as objects')
            ->join('site_font_manifests as manifests', 'manifests.sha256', '=', 'objects.manifest_sha256')
            ->where('objects.object_sha256', $sha)->where('objects.kind', $kind)->whereNotNull('manifests.verified_at')->exists();
    }

    private static function encode(array $manifest, int $limit): string
    {
        try {
            $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, 32);
        } catch (JsonException) {
            self::refuse();
        }
        if (strlen($json) > $limit) {
            self::refuse();
        }

        return $json;
    }

    private static function document(string $table, string $sha, int $limit): array
    {
        self::sha($sha);
        $json = DB::table($table)->where('sha256', $sha)->value('manifest_json');
        if (! is_string($json) || strlen($json) > $limit || ! hash_equals($sha, hash('sha256', $json))) {
            self::refuse();
        }
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::refuse();
        }
        if (! is_array($data)) {
            self::refuse();
        }

        return $data;
    }

    public function activateCatalogue(array $catalogue): string
    {
        if (! is_string($catalogue['sourceRevision'] ?? null) || ! preg_match('/\A[a-f0-9]{40}\z/D', $catalogue['sourceRevision'])
            || ! is_bool($catalogue['complete'] ?? null) || ! is_array($catalogue['families'] ?? null) || count($catalogue['families']) < 1 || count($catalogue['families']) > 4096) {
            self::refuse();
        }
        $json = self::encode($catalogue, 8 * 1024 * 1024);
        $sha = hash('sha256', $json);
        DB::transaction(function () use ($catalogue, $json, $sha): void {
            DB::table('site_font_catalogues')->insertOrIgnore(['sha256' => $sha, 'revision' => $catalogue['sourceRevision'], 'manifest_json' => $json, 'created_at' => now()]);
            if (DB::table('site_font_catalogues')->where('sha256', $sha)->value('manifest_json') !== $json) {
                self::refuse();
            }
            DB::table('site_font_state')->updateOrInsert(['name' => 'google-catalogue'], ['sha256' => $sha, 'updated_at' => now()]);
        });

        return $sha;
    }

    public function catalogueHash(): string
    {
        $sha = DB::table('site_font_state')->where('name', 'google-catalogue')->value('sha256');
        if (! is_string($sha)) {
            throw new FontImportRefused('font_catalogue_refused');
        }

        self::sha($sha);

        return $sha;
    }

    public function catalogue(?string $sha = null): array
    {
        return self::document('site_font_catalogues', $sha ?? $this->catalogueHash(), 8 * 1024 * 1024);
    }

    public function stageManifest(array $manifest): string
    {
        if (! in_array($manifest['source'] ?? null, ['bundled', 'google'], true) || ! is_string($manifest['family'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._+-]{0,99}\z/D', $manifest['family']) || trim($manifest['family']) !== $manifest['family']) {
            self::refuse();
        }
        $json = self::encode($manifest, 4 * 1024 * 1024);
        $sha = hash('sha256', $json);
        DB::transaction(function () use ($manifest, $sha, $json): void {
            DB::table('site_font_manifests')->insertOrIgnore(['sha256' => $sha, 'source' => $manifest['source'], 'family' => $manifest['family'], 'manifest_json' => $json, 'created_at' => now()]);
            if (DB::table('site_font_manifests')->where('sha256', $sha)->value('manifest_json') !== $json) {
                self::refuse();
            }
            $objects = [];
            foreach ($manifest['faces'] ?? [] as $face) {
                $objects[] = ['kind' => 'woff2', 'sha256' => $face['sha256'] ?? null];
            }
            foreach (['licence', 'notice'] as $kind) {
                if (isset($manifest[$kind]['sha256'])) {
                    $objects[] = ['kind' => $kind, 'sha256' => $manifest[$kind]['sha256']];
                }
            }
            foreach ($objects as $object) {
                if (! is_string($object['sha256'])) {
                    self::refuse();
                }
                $this->objectRecord($object['kind'], $object['sha256']);
                DB::table('site_font_manifest_objects')->insertOrIgnore(['manifest_sha256' => $sha, 'object_sha256' => $object['sha256'], 'kind' => $object['kind']]);
            }
        });

        return $sha;
    }

    public function manifest(string $sha): array
    {
        return self::document('site_font_manifests', $sha, 4 * 1024 * 1024);
    }

    /** Only the admission service may create an active registry row after native font verification. */
    public function active(string $source, string $family): ?string
    {
        $sha = DB::table('site_font_families')->where('source', $source)->where('family', $family)->value('manifest_sha256');
        if ($sha === null) {
            return null;
        }
        self::sha($sha);
        if (DB::table('site_font_manifests')->where('sha256', $sha)->whereNotNull('verified_at')->doesntExist()) {
            self::refuse();
        }

        return $sha;
    }
}
