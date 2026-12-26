<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontProviderHttp;
use App\Lab\Sites\Fonts\GoogleFontCatalogue;
use App\Lab\Sites\Fonts\SiteFontStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FontProviderFixtures as F;
use Tests\TestCase;

final class GoogleFontCatalogueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function catalogue(): GoogleFontCatalogue
    {
        return new GoogleFontCatalogue(new FontProviderHttp(Http::getFacadeRoot()), new SiteFontStore);
    }

    public function test_keyless_refresh_verifies_metadata_blob_identity_and_licence_path_before_activation(): void
    {
        Http::fake(F::responses());
        $hash = $this->catalogue()->refresh();
        $snapshot = (new SiteFontStore)->catalogue($hash);
        $this->assertTrue($snapshot['complete']);
        $this->assertSame(F::REVISION, $snapshot['sourceRevision']);
        $this->assertSame(['Fixture Serif'], array_keys($snapshot['families']));
        $entry = $this->catalogue()->entry('Fixture Serif');
        $this->assertSame(hash('sha256', F::metadata()), $entry['metadataSha256']);
        $this->assertSame(F::gitBlob(F::licence()), $entry['licenceGitSha1']);
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'fonts.googleapis.com') || str_contains($r->url(), 'fonts.gstatic.com'));
    }

    public function test_an_explicit_directory_scope_is_labelled_incomplete_and_fetches_only_selected_metadata(): void
    {
        Http::fake(F::responses(['ofl/fixtureserif' => F::metadata(), 'ofl/other' => F::metadata('Other Serif')]));
        $hash = $this->catalogue()->refresh(['ofl/fixtureserif']);
        $snapshot = (new SiteFontStore)->catalogue($hash);
        $this->assertFalse($snapshot['complete']);
        $this->assertSame(['ofl/fixtureserif'], $snapshot['scope']);
        $this->assertSame(['Fixture Serif'], array_keys($snapshot['families']));
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/ofl/other/METADATA.pb'));
    }

    public function test_failed_refresh_retains_the_complete_previous_pointer_and_catalogue_bytes(): void
    {
        Http::fake(F::responses());
        $catalogue = $this->catalogue();
        $old = $catalogue->refresh();
        $before = (new SiteFontStore)->catalogue();
        $responses = F::responses();
        $responses['https://raw.githubusercontent.com/google/fonts/'.F::REVISION.'/ofl/fixtureserif/METADATA.pb'] = Http::response(F::metadata().'# changed bytes', 200, ['Content-Type' => 'text/plain']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake($responses);
        try {
            $this->catalogue()->refresh();
            $this->fail('Mismatched metadata activated.');
        } catch (FontImportRefused $error) {
            $this->assertSame('font_catalogue_refused', $error->reason);
        }
        $this->assertSame($before, (new SiteFontStore)->catalogue());
        $this->assertSame($before, (new SiteFontStore)->catalogue($old));
        $this->assertSame(1, DB::table('site_font_catalogues')->count());
    }

    public function test_unknown_families_do_not_trigger_an_implicit_fetch(): void
    {
        Http::fake(F::responses());
        $this->catalogue()->refresh();
        Http::fake();
        try {
            $this->catalogue()->entry('Unknown Family');
            $this->fail('Unknown family accepted.');
        } catch (FontImportRefused $error) {
            $this->assertSame('font_unknown_family', $error->reason);
        }
        Http::assertNothingSent();
    }

    public function test_truncated_full_trees_are_not_called_a_complete_catalogue(): void
    {
        $responses = F::responses();
        $tree = F::tree(['ofl/fixtureserif' => F::metadata()]);
        $tree['truncated'] = true;
        $responses['https://api.github.com/repos/google/fonts/git/trees/'.F::TREE.'?recursive=1'] = Http::response($tree, 200, ['Content-Type' => 'application/json']);
        Http::fake($responses);
        $this->expectException(FontImportRefused::class);
        $this->catalogue()->refresh();
    }

    public function test_foreign_paths_cannot_be_an_operator_scope(): void
    {
        Http::fake();
        $this->expectException(FontImportRefused::class);
        try {
            $this->catalogue()->refresh(['https://evil.test/font']);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_regular_git_blobs_with_executable_mode_remain_inert_catalogue_data(): void
    {
        $responses = F::responses();
        $tree = F::tree(['ofl/fixtureserif' => F::metadata()]);
        foreach ($tree['tree'] as &$file) {
            $file['mode'] = '100755';
        }unset($file);
        $responses['https://api.github.com/repos/google/fonts/git/trees/'.F::TREE.'?recursive=1'] = Http::response($tree, 200, ['Content-Type' => 'application/json']);
        Http::fake($responses);
        $sha = $this->catalogue()->refresh();
        $this->assertSame(['Fixture Serif'], array_keys((new SiteFontStore)->catalogue($sha)['families']));
    }

    public function test_git_symlinks_are_never_accepted_as_catalogue_data(): void
    {
        $responses = F::responses();
        $tree = F::tree(['ofl/fixtureserif' => F::metadata()]);
        $tree['tree'][0]['mode'] = '120000';
        $responses['https://api.github.com/repos/google/fonts/git/trees/'.F::TREE.'?recursive=1'] = Http::response($tree, 200, ['Content-Type' => 'application/json']);
        Http::fake($responses);
        $this->expectException(FontImportRefused::class);
        $this->catalogue()->refresh();
    }
}
