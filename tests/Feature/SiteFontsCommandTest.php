<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\SiteBundledFonts;
use App\Lab\Sites\Fonts\SiteFontManifest;
use App\Lab\Sites\Fonts\SiteFontStore;
use FancyCms\Render\BundledFonts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class SiteFontsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_bundled_preparation_retains_exact_published_bytes_licence_notice_and_never_activates(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $sha = app(SiteBundledFonts::class)->prepareInter();
        $store = new SiteFontStore;
        $asset = (new SiteFontManifest($store))->asset($sha);
        $this->assertSame(array_column(BundledFonts::interFiles(), 'sha256'), array_column($asset['faces'], 'sha256'));
        $this->assertSame($sha, app(SiteBundledFonts::class)->prepareInter());
        $this->assertNull($store->active('bundled', 'Inter'));
        $manifest = $store->manifest($sha);
        $root = dirname(BundledFonts::interFiles()[0]['path']);
        $this->assertSame(file_get_contents($root.'/OFL.txt'), $store->object('licence', $manifest['licence']['sha256']));
        $this->assertSame(file_get_contents($root.'/NOTICE'), $store->object('notice', $manifest['notice']['sha256']));
        Http::assertNothingSent();
    }

    public function test_operator_command_stages_the_bundle_and_refuses_unknown_actions_without_network(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->artisan('sites:fonts', ['action' => 'bundle'])->assertExitCode(0);
        $this->assertDatabaseCount('site_font_manifests', 1);
        $this->assertDatabaseCount('site_font_families', 0);
        $this->artisan('sites:fonts', ['action' => 'unknown'])->assertExitCode(1);
        Http::assertNothingSent();
    }
}
