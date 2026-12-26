<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Sites\Fonts\SiteBundledFonts;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\Fonts\SiteFrozenFonts;
use FancyCms\Render\BundledFonts;
use Illuminate\Support\Facades\DB;

/** Registry-state fixtures only. Direct verification flags here are never browser/decoder evidence. */
final class SiteFontFixtures
{
    public static function approved(): void
    {
        foreach ([app(SiteBundledFonts::class)->prepareInter(), app(SiteFrozenFonts::class)->prepareSourceSerif()] as $sha) {
            $store = new SiteFontStore;
            $manifest = $store->manifest($sha);
            DB::table('site_font_manifests')->where('sha256', $sha)->update(['verified_at' => now(), 'verification_json' => '{"fixture":true}']);
            DB::table('site_font_families')->updateOrInsert(['family' => $manifest['family'], 'source' => $manifest['source']], ['manifest_sha256' => $sha, 'updated_at' => now()]);
        }
    }

    public static function inter(string $note = 'Fixture'): string
    {
        $store = new SiteFontStore;
        $files = BundledFonts::interFiles();
        $root = dirname($files[0]['path']);
        $licence = $store->putObject('licence', file_get_contents($root.'/OFL.txt'));
        $notice = $store->putObject('notice', $note);
        $faces = [];
        foreach ($files as $file) {
            $object = $store->putObject('woff2', file_get_contents($file['path']));
            $faces[] = ['sha256' => $object['sha256'], 'bytes' => $object['bytes'], 'weight' => $file['weight'], 'style' => $file['style']];
        }
        $sha = $store->stageManifest(['family' => 'Inter', 'source' => 'bundled', 'requested' => ['weights' => [400, 600, 700], 'styles' => ['normal', 'italic']],
            'licence' => ['spdx' => 'OFL-1.1', 'sha256' => $licence['sha256'], 'bytes' => $licence['bytes']],
            'notice' => ['sha256' => $notice['sha256'], 'bytes' => $notice['bytes']], 'faces' => $faces]);
        DB::table('site_font_manifests')->where('sha256', $sha)->update(['verified_at' => now(), 'verification_json' => '{"fixture":true}']);
        DB::table('site_font_families')->updateOrInsert(['family' => 'Inter', 'source' => 'bundled'], ['manifest_sha256' => $sha, 'updated_at' => now()]);

        return $sha;
    }

    public static function document(): array
    {
        return ['id' => 'font-fixture', 'seq' => 0, 'meta' => ['title' => 'Font fixture', 'slug' => '/', 'scrollMode' => 'smooth'],
            'theme' => ['font' => ['body' => ['family' => 'Inter', 'source' => 'bundled', 'weights' => [400, 700], 'styles' => ['normal']]]],
            'breakpoints' => ['base'], 'nodes' => ['title' => ['id' => 'title', 'type' => 'heading', 'parent' => null, 'order' => 'V',
                'props' => ['level' => 1, 'content' => 'Real host font'], 'style' => ['base' => ['fontFamily' => 'var(--cms-font-body)', 'fontWeight' => 700]]]]];
    }
}
