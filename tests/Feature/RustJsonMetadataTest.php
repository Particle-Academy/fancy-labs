<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Lanes\RustJsonHost;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\RustHostFixture;
use Tests\TestCase;

final class RustJsonMetadataTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/rust-metadata-'.bin2hex(random_bytes(5)));
        $path = $this->root.'/candidates/source';
        File::ensureDirectoryExists($path.'/src');
        File::put($path.'/Cargo.toml', "[package]\nname = \"fancy-json\"\nversion = \"0.1.2\"\n");
        File::put($path.'/src/lib.rs', 'pub fn parse() {}');
        $entry = ['name' => 'fancy-json', 'version' => '0.1.2', 'ecosystem' => 'crates', 'kind' => 'rust-source', 'commit' => str_repeat('b', 40), 'path' => $path];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);
        config(['lab.rust_candidates.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json']);
        File::put($this->root.'/state.json', json_encode(['fancy-json-rs' => $entry], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_both_dependency_edges_must_resolve_to_the_retained_crate_manifest(): void
    {
        $selected = RustJsonHost::selected();
        RustJsonHost::assertMetadata($this->metadata($selected), $selected);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('badMetadata')]
    public function test_another_crate_source_dependency_edge_or_workspace_cannot_be_used(string $fault): void
    {
        $selected = RustJsonHost::selected();
        $metadata = $this->metadata($selected);
        match ($fault) {
            'missing direct edge' => $metadata['resolve']['nodes'][0]['dependencies'] = ['flow'],
            'missing engine edge' => $metadata['resolve']['nodes'][1]['dependencies'] = [],
            'released source' => $metadata['packages'][2]['source'] = 'git+https://example.com/released#'.str_repeat('c', 40),
            'another manifest' => $metadata['packages'][2]['manifest_path'] = base_path('lanes/rust/Cargo.toml'),
            'another engine' => $metadata['packages'][1]['source'] = 'git+https://example.com/flow#'.str_repeat('d', 40),
            'another workspace' => $metadata['workspace_root'] = base_path('lanes/rust'),
            'engine as root' => $metadata['resolve']['root'] = 'flow',
            'new dependency' => $metadata['packages'][] = ['name' => 'an-unapproved-crate', 'id' => 'extra'],
        };
        $this->expectException(RuntimeException::class);
        RustJsonHost::assertMetadata($metadata, $selected);
    }

    public static function badMetadata(): array
    {
        return array_map(static fn ($case) => [$case], ['missing direct edge', 'missing engine edge', 'released source', 'another manifest', 'another engine', 'another workspace', 'engine as root', 'new dependency']);
    }

    private function metadata(array $selected): array
    {
        $dir = dirname(dirname($selected['path'])).'/hosts/'.RustJsonHost::key($selected);
        File::ensureDirectoryExists($dir);
        File::put($dir.'/Cargo.toml', '[package]');
        $engine = RustHostFixture::engine();

        return ['workspace_root' => $dir, 'packages' => [
            ['id' => 'lane', 'name' => 'flabs-flow-lane', 'manifest_path' => $dir.'/Cargo.toml'],
            ['id' => 'flow', 'name' => 'fancy-flow', ...$engine],
            ['id' => 'json', 'name' => 'fancy-json', 'version' => $selected['version'], 'source' => null, 'manifest_path' => $selected['path'].'/Cargo.toml'],
        ], 'resolve' => ['root' => 'lane', 'nodes' => [
            ['id' => 'lane', 'dependencies' => ['flow', 'json']],
            ['id' => 'flow', 'dependencies' => ['json']],
            ['id' => 'json', 'dependencies' => []],
        ]]];
    }
}
