<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

/** Operator-only preparation. Browser verification must precede admission to the active family registry. */
final readonly class SiteGoogleFonts
{
    public const MAX_FAMILY_BYTES = 32 * 1024 * 1024;

    public function __construct(private GoogleFontCatalogue $catalogue, private FontProviderHttp $provider, private SiteFontStore $store) {}

    private static function variants(array $entry, array $weights, array $styles): array
    {
        if (! array_is_list($weights) || count($weights) < 1 || count($weights) > 16
            || ! array_is_list($styles) || count($styles) < 1 || count($styles) > 2) {
            throw new FontImportRefused('font_variant_refused');
        }
        $range = $entry['weightRange'] ?? null;
        foreach ($weights as $weight) {
            if (! is_int($weight) || $weight < 1 || $weight > 1000
                || ($range === null ? ! in_array($weight, $entry['weights'], true) : $weight < $range[0] || $weight > $range[1])) {
                throw new FontImportRefused('font_variant_refused');
            }
        }
        foreach ($styles as $style) {
            if (! in_array($style, ['normal', 'italic'], true) || ! in_array($style, $entry['styles'], true)) {
                throw new FontImportRefused('font_variant_refused');
            }
        }
        if (count(array_unique($weights)) !== count($weights) || count(array_unique($styles)) !== count($styles)) {
            throw new FontImportRefused('font_variant_refused');
        }
        sort($weights, SORT_NUMERIC);
        sort($styles, SORT_STRING);

        return [$weights, $styles];
    }

    public function prepare(string $family, array $weights = [400], array $styles = ['normal']): string
    {
        // Read one immutable catalogue revision even if an operator refreshes the pointer concurrently.
        $catalogueSha = $this->store->catalogueHash();
        $entry = $this->catalogue->entry($family, $catalogueSha);
        [$weights, $styles] = self::variants($entry, $weights, $styles);
        $metadata = $this->store->object('metadata', $entry['metadataSha256']);
        $directory = dirname($entry['metadataPath']);
        $licence = $this->provider->licence($entry['catalogueRevision'], $directory);
        if ($entry['licence'] !== 'OFL-1.1' || strlen($licence) !== $entry['licenceBytes']
            || ! hash_equals($entry['licenceGitSha1'], sha1('blob '.strlen($licence)."\0".$licence))
            || ! str_contains($licence, 'SIL OPEN FONT LICENSE Version 1.1')) {
            throw new FontImportRefused('font_licence_refused');
        }
        $css = $this->provider->css($family, $weights, $styles);
        $parsed = GoogleFontCss::parse($css, $family, $weights, $styles, $entry['subsets']);
        $totalBytes = strlen($css) + strlen($licence) + strlen($metadata);
        $downloads = [];
        foreach ($parsed as $face) {
            if (isset($downloads[$face['source']])) {
                continue;
            }
            $bytes = $this->provider->font($face['source']);
            $totalBytes += strlen($bytes);
            if ($totalBytes > self::MAX_FAMILY_BYTES) {
                throw new FontImportRefused('font_import_limit');
            }
            $downloads[$face['source']] = $bytes;
        }
        // Only bounded, validated bytes reach storage. No active family pointer is changed here.
        $licenceObject = $this->store->putObject('licence', $licence);
        $cssObject = $this->store->putObject('css', $css);
        $importedAt = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $notice = $family."\nDownloaded unmodified from Google Fonts CSS2 on ".$importedAt.".\n".
            "Licence: SIL OFL 1.1, copied byte-for-byte beside these assets.\n".
            'Catalogue source revision: '.$entry['catalogueRevision'].".\n".
            'Provider CSS SHA256: '.$cssObject['sha256'].".\n".
            "No provider CSS is published; the host serves only pinned same-origin font bytes.\n";
        $noticeObject = $this->store->putObject('notice', $notice);
        $objects = [];
        foreach ($downloads as $source => $bytes) {
            $objects[$source] = $this->store->putObject('woff2', $bytes);
        }
        $faces = [];
        foreach ($parsed as $face) {
            $object = $objects[$face['source']];
            $faces[] = ['sha256' => $object['sha256'], 'bytes' => $object['bytes'], 'origin' => $face['source'],
                'weight' => $face['weight'], 'style' => $face['style'], 'unicodeRange' => $face['unicodeRange'], 'subset' => $face['subset']];
        }

        return $this->store->stageManifest(['schema' => 1, 'family' => $family, 'source' => 'google',
            'catalogueSha256' => $catalogueSha, 'catalogueRevision' => $entry['catalogueRevision'],
            'requested' => ['weights' => $weights, 'styles' => $styles], 'importedAt' => $importedAt,
            'licence' => ['spdx' => 'OFL-1.1', 'sha256' => $licenceObject['sha256'], 'bytes' => $licenceObject['bytes'], 'originPath' => $entry['licencePath']],
            'notice' => ['sha256' => $noticeObject['sha256'], 'bytes' => $noticeObject['bytes']],
            'provenance' => ['metadataSha256' => $entry['metadataSha256'], 'metadataGitSha1' => $entry['metadataGitSha1'],
                'licenceGitSha1' => $entry['licenceGitSha1'], 'cssSha256' => $cssObject['sha256'], 'cssBytes' => $cssObject['bytes'],
                'profile' => FontProviderHttp::PROFILE, 'provider' => 'google-css2'], 'faces' => $faces]);
    }
}
