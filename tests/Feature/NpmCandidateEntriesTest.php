<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\NpmCandidateEntries;
use Illuminate\Support\Facades\File;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class NpmCandidateEntriesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/packed-entries-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function entries(): array
    {
        return [
            'main' => [['main' => './dist/index.js']],
            'module' => [['module' => './dist/index.js']],
            'types' => [['types' => './dist/index.d.ts']],
            'typings' => [['typings' => './dist/index.d.ts']],
            'bin' => [['bin' => './dist/cli.js']],
            'named-bin' => [['bin' => ['cli' => './dist/cli.js']]],
            'browser' => [['browser' => './dist/browser.js']],
            'browser-map' => [['browser' => ['./dist/index.js' => './dist/browser.js', 'fs' => false, 'stream' => 'stream-browserify']]],
            'conditional-export' => [['exports' => ['.' => ['types' => './dist/index.d.ts', 'import' => './dist/index.js', 'require' => './dist/index.cjs']]]],
            'subpath-export' => [['exports' => ['./dist/index.js', './dist/index.cjs']]],
            'wildcard-export' => [['exports' => ['./feature/*' => './dist/features/*.js']]],
            'legacy-directory' => [['main' => './dist']],
            'legacy-directory-slash' => [['main' => './dist/']],
        ];
    }

    #[DataProvider('entries')]
    public function test_every_declared_entry_must_be_in_the_artifact(array $manifest): void
    {
        $pack = $this->pack($manifest, []);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is missing its');
        NpmCandidateEntries::assertPacked($this->root, $pack, 'entry-canary');
    }

    #[DataProvider('entries')]
    public function test_valid_entries_are_accepted_without_rewriting_the_original_archive(array $manifest): void
    {
        $pack = $this->pack($manifest, ['dist/index.js', 'dist/index.cjs', 'dist/index.d.ts', 'dist/cli.js', 'dist/browser.js', 'dist/features/one.js']);
        $before = File::get($this->root.'/'.$pack['filename']);
        NpmCandidateEntries::assertPacked($this->root, $pack, 'entry-canary');
        $this->assertSame($before, File::get($this->root.'/'.$pack['filename']));
    }

    public function test_blocked_exports_and_external_browser_remaps_need_no_file(): void
    {
        $pack = $this->pack(['exports' => ['./private' => null], 'browser' => ['fs' => false, 'stream' => 'stream-browserify']], []);
        NpmCandidateEntries::assertPacked($this->root, $pack, 'entry-canary');
        $this->assertFileExists($this->root.'/'.$pack['filename']);
    }

    public static function escapingEntries(): array
    {
        return [['../outside.js'], ['/outside.js'], ['C:/outside.js'], ['./dist/../outside.js'], ['file:///outside.js'], ["./dist/\0bad.js"], ['.\\dist\\index.js']];
    }

    #[DataProvider('escapingEntries')]
    public function test_entries_cannot_escape_or_ask_the_host_to_resolve_a_url(string $target): void
    {
        $pack = $this->pack(['main' => $target], ['dist/index.js']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not a package-local file');
        NpmCandidateEntries::assertPacked($this->root, $pack, 'entry-canary');
    }

    public function test_an_entry_present_in_source_but_excluded_from_the_pack_is_refused(): void
    {
        File::ensureDirectoryExists($this->root.'/dist');
        File::put($this->root.'/dist/index.js', 'built but excluded by files or npmignore');
        $pack = $this->pack(['main' => './dist/index.js'], []);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dist/index.js');
        NpmCandidateEntries::assertPacked($this->root, $pack, 'entry-canary');
    }

    public function test_a_pack_cannot_point_outside_its_private_destination(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsafe candidate filename');
        NpmCandidateEntries::assertPacked($this->root, ['filename' => '../package.tar'], 'entry-canary');
    }

    public function test_an_altered_tarball_is_refused_even_if_the_entry_exists(): void
    {
        $pack = $this->pack(['main' => './dist/index.js'], ['dist/index.js']);
        $pack['integrity'] = 'sha512-not-the-archive';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('differs from its reported integrity');
        NpmCandidateEntries::assertPacked($this->root, $pack, 'entry-canary');
    }

    public function test_packed_identity_must_match_the_selected_package(): void
    {
        $pack = $this->pack([], []);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('name/version differs');
        NpmCandidateEntries::assertPacked($this->root, $pack, 'a-different-package');
    }

    public function test_a_main_field_cannot_use_an_export_pattern_in_place_of_a_real_file(): void
    {
        $pack = $this->pack(['main' => './dist/*.js'], ['dist/index.js']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is missing its main entry file');
        NpmCandidateEntries::assertPacked($this->root, $pack, 'entry-canary');
    }

    private function pack(array $manifest, array $files): array
    {
        $tar = $this->root.'/package.tar';
        $archive = new PharData($tar);
        $archive->addFromString('package/package.json', json_encode(['name' => 'entry-canary', 'version' => '1.0.0'] + $manifest));
        foreach ($files as $file) {
            $archive->addFromString('package/'.$file, 'fixture bytes');
        }
        unset($archive);

        return ['name' => 'entry-canary', 'version' => '1.0.0', 'filename' => 'package.tar',
            'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $tar, true))];
    }
}
