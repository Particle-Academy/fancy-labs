<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

/** Offline copy of the single approved real import. Browser admission is still mandatory. */
final readonly class SiteFrozenFonts
{
    public const SOURCE_SERIF_SHA = 'c3f45e06ee1550cd92701d036d93bd7d33db9f102b1dbb6e1dc99df59ea0cd3f';

    private const CATALOGUE_SHA = '14fb1eab2937b8edce50e7528ad85da0bcb81ecbc0697e0230c031834bf0ac9f';

    public function __construct(private SiteFontStore $store) {}

    private static function bytes(string $file, string $sha, int $limit): string
    {
        $path = resource_path('site-fonts/source-serif-4/'.$file);
        if (! is_file($path) || is_link($path) || filesize($path) > $limit) {
            throw new FontImportRefused('font_frozen_refused');
        }
        $bytes = file_get_contents($path, length: $limit + 1);
        if (! is_string($bytes) || strlen($bytes) > $limit || ! hash_equals($sha, hash('sha256', $bytes))) {
            throw new FontImportRefused('font_frozen_refused');
        }

        return $bytes;
    }

    public function prepareSourceSerif(): string
    {
        $manifest = json_decode(self::bytes('manifest.json', self::SOURCE_SERIF_SHA, 65536), true, 32, JSON_THROW_ON_ERROR);
        $catalogue = json_decode(self::bytes('catalogue.json', self::CATALOGUE_SHA, 65536), true, 32, JSON_THROW_ON_ERROR);
        $entry = $catalogue['families']['Source Serif 4'];
        $metadata = self::bytes('METADATA.pb', $manifest['provenance']['metadataSha256'], 65536);
        $parsed = GoogleFontMetadata::read($metadata, 'ofl/sourceserif4', $manifest['catalogueRevision']);
        $licence = self::bytes('OFL.txt', $manifest['licence']['sha256'], 65536);
        $notice = self::bytes('NOTICE', $manifest['notice']['sha256'], 65536);
        $css = self::bytes('provider.css', $manifest['provenance']['cssSha256'], GoogleFontCss::MAX_BYTES);
        if ($parsed['family'] !== 'Source Serif 4' || $parsed['licence'] !== 'OFL-1.1'
            || $entry['metadataGitSha1'] !== sha1('blob '.strlen($metadata)."\0".$metadata)
            || $entry['licenceGitSha1'] !== sha1('blob '.strlen($licence)."\0".$licence)) {
            throw new FontImportRefused('font_frozen_refused');
        }
        $faces = GoogleFontCss::parse($css, 'Source Serif 4', [400], ['normal'], $parsed['subsets']);
        if (count($faces) !== count($manifest['faces'])) {
            throw new FontImportRefused('font_frozen_refused');
        }
        $objects = [];
        foreach ($manifest['faces'] as $index => $face) {
            foreach (['source' => $face['origin'], 'weight' => $face['weight'], 'style' => $face['style'], 'unicodeRange' => $face['unicodeRange'], 'subset' => $face['subset']] as $key => $value) {
                if (($faces[$index][$key] ?? null) !== $value) {
                    throw new FontImportRefused('font_frozen_refused');
                }
            }
            $objects[$face['sha256']] = self::bytes($face['sha256'].'.woff2', $face['sha256'], FontWoff2::MAX_BYTES);
            FontWoff2::inspect($objects[$face['sha256']]);
        }
        foreach (['metadata' => $metadata, 'licence' => $licence, 'notice' => $notice, 'css' => $css] as $kind => $bytes) {
            $this->store->putObject($kind, $bytes);
        }
        foreach ($objects as $bytes) {
            $this->store->putObject('woff2', $bytes);
        }
        $sha = $this->store->stageManifest($manifest);
        (new SiteFontManifest($this->store))->asset($sha);

        return $sha;
    }
}
