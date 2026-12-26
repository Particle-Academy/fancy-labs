<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use JsonException;

/** Keyless, revision-pinned OFL catalogue. Refresh is an operator action, never an implicit lookup. */
final readonly class GoogleFontCatalogue
{
    public function __construct(private FontProviderHttp $provider, private SiteFontStore $store) {}

    private static function refuse(): never
    {
        throw new FontImportRefused('font_catalogue_refused');
    }

    private static function sha(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{40}\z/D', $value) === 1;
    }

    private static function json(string $bytes): array
    {
        try {
            $data = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::refuse();
        }
        if (! is_array($data)) {
            self::refuse();
        }

        return $data;
    }

    private static function blob(string $bytes): string
    {
        return sha1('blob '.strlen($bytes)."\0".$bytes);
    }

    /** null refreshes all eligible OFL families; an explicit scope never claims completeness. */
    public function refresh(?array $directories = null): string
    {
        if ($directories !== null) {
            if (! array_is_list($directories) || count($directories) < 1 || count($directories) > 64 || count(array_unique($directories)) !== count($directories)) {
                self::refuse();
            }
            foreach ($directories as $directory) {
                if (! is_string($directory) || ! preg_match('/\Aofl\/[a-z0-9][a-z0-9_-]{0,79}\z/D', $directory)) {
                    self::refuse();
                }
            }
            sort($directories, SORT_STRING);
        }
        $ref = self::json($this->provider->reference());
        $revision = $ref['object']['sha'] ?? null;
        if (($ref['ref'] ?? null) !== 'refs/heads/main' || ($ref['object']['type'] ?? null) !== 'commit' || ! self::sha($revision)) {
            self::refuse();
        }
        $commit = self::json($this->provider->commit($revision));
        $treeSha = $commit['tree']['sha'] ?? null;
        if (($commit['sha'] ?? null) !== $revision || ! self::sha($treeSha)) {
            self::refuse();
        }
        $tree = self::json($this->provider->tree($treeSha));
        if (($tree['sha'] ?? null) !== $treeSha || ! is_bool($tree['truncated'] ?? null)
            || $directories === null && $tree['truncated'] || ! is_array($tree['tree'] ?? null)
            || ! array_is_list($tree['tree']) || count($tree['tree']) > 100000) {
            self::refuse();
        }
        $files = [];
        foreach ($tree['tree'] as $item) {
            if (! is_array($item) || ! is_string($item['path'] ?? null)) {
                self::refuse();
            }
            if (! preg_match('/\A(ofl\/[a-z0-9][a-z0-9_-]{0,79})\/(METADATA\.pb|OFL\.txt)\z/D', $item['path'], $path)) {
                continue;
            }
            if (($item['type'] ?? null) !== 'blob' || ! in_array($item['mode'] ?? null, ['100644', '100755'], true) || ! self::sha($item['sha'] ?? null)
                || ! is_int($item['size'] ?? null) || $item['size'] < 1 || $item['size'] > 65536 || isset($files[$path[1]][$path[2]])) {
                self::refuse();
            }
            $files[$path[1]][$path[2]] = ['sha' => $item['sha'], 'bytes' => $item['size']];
        }
        $selected = $directories ?? array_keys($files);
        if ($selected === [] || count($selected) > 4096) {
            self::refuse();
        }
        sort($selected, SORT_STRING);
        $families = [];
        foreach ($selected as $directory) {
            $pair = $files[$directory] ?? [];
            if (! isset($pair['METADATA.pb'], $pair['OFL.txt'])) {
                self::refuse();
            }
            $bytes = $this->provider->metadata($revision, $directory);
            if (strlen($bytes) !== $pair['METADATA.pb']['bytes'] || ! hash_equals($pair['METADATA.pb']['sha'], self::blob($bytes))) {
                self::refuse();
            }
            $entry = GoogleFontMetadata::read($bytes, $directory, $revision);
            if (isset($families[$entry['family']])) {
                self::refuse();
            }
            $this->store->putObject('metadata', $bytes);
            $families[$entry['family']] = [...$entry, 'metadataGitSha1' => $pair['METADATA.pb']['sha'],
                'licenceGitSha1' => $pair['OFL.txt']['sha'], 'licenceBytes' => $pair['OFL.txt']['bytes']];
        }
        ksort($families, SORT_STRING);

        return $this->store->activateCatalogue(['schema' => 1, 'sourceRevision' => $revision, 'sourceTree' => $treeSha,
            'complete' => $directories === null, 'scope' => $directories, 'treeTruncated' => $tree['truncated'],
            'licencePolicy' => 'OFL-1.1', 'refreshedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'families' => $families]);
    }

    public function entry(string $family, ?string $catalogueSha = null): array
    {
        $catalogue = $this->store->catalogue($catalogueSha);
        $entry = $catalogue['families'][$family] ?? null;
        if (! is_array($entry) || ($entry['family'] ?? null) !== $family) {
            throw new FontImportRefused('font_unknown_family');
        }

        return $entry;
    }
}
