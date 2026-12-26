<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use FancyCms\Exceptions\FontResolutionException;
use FancyCms\Render\FontAssets;

/** Projection of one immutable stored manifest into the published renderer contract. */
final readonly class SiteFontManifest
{
    public function __construct(private SiteFontStore $store) {}

    private static function refuse(): never
    {
        throw new FontImportRefused('font_manifest_refused');
    }

    public function asset(string $sha, bool $verifyBytes = false): array
    {
        $manifest = $this->store->manifest($sha);
        if (! is_array($manifest['faces'] ?? null) || ! array_is_list($manifest['faces']) || count($manifest['faces']) < 1 || count($manifest['faces']) > 256
            || ($manifest['licence']['spdx'] ?? null) !== 'OFL-1.1' || ! is_string($manifest['licence']['sha256'] ?? null)
            || ! is_string($manifest['notice']['sha256'] ?? null)) {
            self::refuse();
        }
        $licence = $this->store->objectRecord('licence', $manifest['licence']['sha256']);
        $notice = $this->store->objectRecord('notice', $manifest['notice']['sha256']);
        if ($licence['bytes'] !== ($manifest['licence']['bytes'] ?? null) || $notice['bytes'] !== ($manifest['notice']['bytes'] ?? null)) {
            self::refuse();
        }
        if ($verifyBytes) {
            if (! str_contains($this->store->object('licence', $manifest['licence']['sha256']), 'SIL OPEN FONT LICENSE Version 1.1')) {
                self::refuse();
            }
            $this->store->object('notice', $manifest['notice']['sha256']);
        }
        $faces = [];
        $seen = [];
        $total = 0;
        foreach ($manifest['faces'] as $face) {
            if (! is_array($face) || ! is_string($face['sha256'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/D', $face['sha256'])
                || ! is_int($face['bytes'] ?? null) || $face['bytes'] < 48 || $face['bytes'] > FontWoff2::MAX_BYTES) {
                self::refuse();
            }
            if (! isset($seen[$face['sha256']])) {
                $record = $this->store->objectRecord('woff2', $face['sha256']);
                if ($record['bytes'] !== $face['bytes']) {
                    self::refuse();
                }
                if ($verifyBytes) {
                    FontWoff2::inspect($this->store->object('woff2', $face['sha256']));
                }
                $total += $record['bytes'];
                if ($total > SiteGoogleFonts::MAX_FAMILY_BYTES) {
                    self::refuse();
                }
                $seen[$face['sha256']] = $record['bytes'];
            }
            if ($seen[$face['sha256']] !== $face['bytes']) {
                self::refuse();
            }
            $item = ['src' => '/site-fonts/'.$face['sha256'].'.woff2', 'sha256' => $face['sha256'],
                'weight' => $face['weight'] ?? null, 'style' => $face['style'] ?? null];
            if (array_key_exists('unicodeRange', $face)) {
                $item['unicodeRange'] = $face['unicodeRange'];
            }
            $faces[] = $item;
        }
        $asset = ['family' => $manifest['family'], 'source' => $manifest['source'], 'manifestSha256' => $sha, 'faces' => $faces];
        $reference = ['family' => $manifest['family'], 'source' => $manifest['source'],
            'weights' => $manifest['requested']['weights'] ?? [400], 'styles' => $manifest['requested']['styles'] ?? ['normal']];
        try {
            FontAssets::prepare(['nodes' => [], 'theme' => ['font' => ['body' => $reference]]], static fn () => $asset, 'block');
        } catch (FontResolutionException) {
            self::refuse();
        }

        return $asset;
    }
}
