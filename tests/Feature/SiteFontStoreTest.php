<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\SiteFontStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class SiteFontStoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_objects_are_content_addressed_and_duplicate_bytes_do_not_change_the_object(): void
    {
        $store = new SiteFontStore;
        $bytes = file_get_contents(base_path('vendor/particle-academy/fancy-cms/fonts/inter-4.1/InterVariable.woff2'));
        $first = $store->putObject('woff2', $bytes);
        $second = $store->putObject('woff2', $bytes);
        $this->assertSame($first, $second);
        $this->assertSame(hash('sha256', $bytes), $first['sha256']);
        $this->assertSame(strlen($bytes), $first['bytes']);
        $this->assertSame($bytes, $store->object('woff2', $first['sha256']));
    }

    public function test_corrupt_existing_objects_are_refused_without_overwriting_them(): void
    {
        $store = new SiteFontStore;
        $record = $store->putObject('licence', 'synthetic licence bytes');
        Storage::disk('local')->put('site-fonts/objects/licence/'.$record['sha256'].'.txt', 'corrupt');
        try {
            $store->putObject('licence', 'synthetic licence bytes');
            $this->fail('A corrupt content address was overwritten.');
        } catch (FontImportRefused $error) {
            $this->assertSame('font_storage_refused', $error->reason);
        }
        $this->assertSame('corrupt', Storage::disk('local')->get('site-fonts/objects/licence/'.$record['sha256'].'.txt'));
    }

    public function test_catalogue_activation_is_atomic_and_old_revisions_remain_readable(): void
    {
        $store = new SiteFontStore;
        $first = ['schema' => 1, 'sourceRevision' => str_repeat('a', 40), 'complete' => false, 'families' => ['Fixture Serif' => ['family' => 'Fixture Serif']]];
        $a = $store->activateCatalogue($first);
        $this->assertSame($first, $store->catalogue());
        $second = [...$first, 'sourceRevision' => str_repeat('b', 40)];
        $b = $store->activateCatalogue($second);
        $this->assertNotSame($a, $b);
        $this->assertSame($first, $store->catalogue($a));
        $this->assertSame($second, $store->catalogue());
        $this->assertSame(2, DB::table('site_font_catalogues')->count());
    }

    public function test_a_staged_manifest_is_immutable_and_is_not_an_active_family(): void
    {
        $store = new SiteFontStore;
        $manifest = ['schema' => 1, 'family' => 'Fixture Serif', 'source' => 'google', 'faces' => [], 'licence' => []];
        $sha = $store->stageManifest($manifest);
        $this->assertSame($manifest, $store->manifest($sha));
        $this->assertSame($sha, $store->stageManifest($manifest));
        $this->assertNull($store->active('google', 'Fixture Serif'));
        $this->assertNull(DB::table('site_font_manifests')->where('sha256', $sha)->value('verified_at'));
    }

    public function test_hashes_kinds_and_missing_objects_cannot_be_paths(): void
    {
        $this->expectException(FontImportRefused::class);
        (new SiteFontStore)->object('woff2', '../../private');
    }

    public function test_unknown_object_kinds_are_refused(): void
    {
        $this->expectException(FontImportRefused::class);
        (new SiteFontStore)->putObject('../private', 'not a font');
    }

    public function test_storage_never_accepts_over_limit_licence_objects(): void
    {
        $this->expectException(FontImportRefused::class);
        (new SiteFontStore)->putObject('licence', str_repeat('a', 65537));
    }
}
