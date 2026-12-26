<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\SiteFontManifest;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\Fonts\SiteFrozenFonts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class SiteFrozenFontsTest extends TestCase
{
    use RefreshDatabase;

    public function test_offline_seed_retains_the_one_real_import_identity_and_all_six_shards_without_admitting_or_fetching(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $sha = app(SiteFrozenFonts::class)->prepareSourceSerif();
        $this->assertSame('c3f45e06ee1550cd92701d036d93bd7d33db9f102b1dbb6e1dc99df59ea0cd3f', $sha);
        $store = new SiteFontStore;
        $manifest = $store->manifest($sha);
        $asset = (new SiteFontManifest($store))->asset($sha);
        $this->assertSame('Source Serif 4', $asset['family']);
        $this->assertCount(6, $asset['faces']);
        $this->assertSame(['weights' => [400], 'styles' => ['normal']], $manifest['requested']);
        $this->assertSame($sha, app(SiteFrozenFonts::class)->prepareSourceSerif());
        $this->assertNull($store->active('google', 'Source Serif 4'));
        $this->assertSame(file_get_contents(resource_path('site-fonts/source-serif-4/OFL.txt')), $store->object('licence', $manifest['licence']['sha256']));
        foreach ($asset['faces'] as $face) {
            $this->assertSame($face['sha256'], hash('sha256', $store->object('woff2', $face['sha256'])));
        }
        Http::assertNothingSent();
    }

    public function test_offline_seed_never_overwrites_a_corrupt_existing_immutable_object(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $sha = app(SiteFrozenFonts::class)->prepareSourceSerif();
        $face = (new SiteFontStore)->manifest($sha)['faces'][0];
        Storage::disk('local')->put('site-fonts/objects/woff2/'.$face['sha256'].'.woff2', 'corrupt');
        $this->expectException(FontImportRefused::class);
        app(SiteFrozenFonts::class)->prepareSourceSerif();
    }

    public function test_operator_seed_command_needs_no_provider_credentials_or_network(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->artisan('sites:fonts', ['action' => 'seed'])->assertExitCode(0);
        $this->assertDatabaseCount('site_font_manifests', 1);
        $this->assertDatabaseCount('site_font_families', 0);
        Http::assertNothingSent();
    }
}
