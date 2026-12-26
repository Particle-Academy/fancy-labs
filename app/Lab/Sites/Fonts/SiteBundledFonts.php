<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use FancyCms\Render\BundledFonts;

/** Explicit opt-in copy from the installed, published package. No downloads or activation. */
final readonly class SiteBundledFonts
{
    public function __construct(private SiteFontStore $store) {}

    public function prepareInter(): string
    {
        $files = BundledFonts::interFiles();
        $root = dirname($files[0]['path']);
        $upstream = file_get_contents($root.'/manifest.json');
        $licence = $this->store->putObject('licence', file_get_contents($root.'/OFL.txt'));
        $notice = $this->store->putObject('notice', file_get_contents($root.'/NOTICE'));
        $faces = [];
        foreach ($files as $file) {
            $object = $this->store->putObject('woff2', file_get_contents($file['path']));
            $faces[] = ['sha256' => $object['sha256'], 'bytes' => $object['bytes'], 'weight' => $file['weight'], 'style' => $file['style']];
        }

        return $this->store->stageManifest(['schema' => 1, 'family' => 'Inter', 'source' => 'bundled', 'version' => '4.1',
            'requested' => ['weights' => [400, 600, 700], 'styles' => ['normal', 'italic']],
            'licence' => ['spdx' => 'OFL-1.1', 'sha256' => $licence['sha256'], 'bytes' => $licence['bytes']],
            'notice' => ['sha256' => $notice['sha256'], 'bytes' => $notice['bytes']],
            'provenance' => ['provider' => 'published-cms-inter-4.1', 'bundleManifestSha256' => hash('sha256', $upstream),
                'archive' => json_decode($upstream, true, flags: JSON_THROW_ON_ERROR)['archive']], 'faces' => $faces]);
    }
}
