<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Lanes\ProcessFlowRuntime;
use App\Lab\Lanes\RustJsonHost;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\Support\RustHostFixture;
use Tests\TestCase;

final class CoreCandidateHistoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/core-history-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab.cowork.root' => $this->root.'/cowork', 'lab.rust_candidates.root' => $this->root.'/rust', 'lab.certify.candidates' => $this->root.'/state.json']);
        Process::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    #[DataProvider('packages')]
    public function test_nested_restore_recovers_exact_entries_bytes_and_the_other_selections(string $repo): void
    {
        [$old, $history] = $this->entry($repo, 'a', null);
        $this->state($repo, $old);
        $baseline = File::get($this->root.'/state.json');
        $oldArtifact = $history->snapshot($old);
        [$middle] = $this->entry($repo, 'b', $old);
        [$next] = $this->entry($repo, 'c', $middle);
        $this->state($repo, $next);
        $installer = new CandidateInstaller($this->root);
        $installer->restore($repo);
        $this->assertSame($middle, $installer->state()[$repo]);
        $installer->restore($repo);
        $this->assertSame($old, $installer->state()[$repo]);
        $this->assertSame($baseline, File::get($this->root.'/state.json'));
        $this->assertSame($oldArtifact, $history->snapshot($old));
        $this->assertSame(['commit' => str_repeat('f', 40)], $installer->state()['another-package']);
        Process::assertNothingRan();
    }

    #[DataProvider('packages')]
    public function test_a_changed_predecessor_refuses_without_modifying_state_or_reinstalling(string $repo): void
    {
        [$old] = $this->entry($repo, 'a', null);
        [$next] = $this->entry($repo, 'b', $old);
        $this->state($repo, $next);
        $before = File::get($this->root.'/state.json');
        File::append($old['tarball'] ?? $old['path'].'/src/lib.rs', 'changed old bytes');
        try {
            (new CandidateInstaller($this->root))->restore($repo);
            $this->fail('A changed predecessor was restored');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('previous candidate bytes', $error->getMessage());
        }
        $this->assertSame($before, File::get($this->root.'/state.json'));
        Process::assertNothingRan();
    }

    public static function packages(): array
    {
        return [['fancy-sockets'], ['fancy-ws'], ['fancy-json-rs']];
    }

    private function entry(string $repo, string $letter, ?array $previous): array
    {
        $rust = $repo === 'fancy-json-rs';
        $root = $this->root.($rust ? '/rust' : '/cowork').'/candidates';
        $name = $rust ? 'fancy-json' : '@particle-academy/'.$repo;
        $entry = ['ecosystem' => $rust ? 'crates' : 'npm', 'name' => $name, 'version' => '0.2.0', 'commit' => str_repeat($letter, 40),
            'owner_metadata' => ['weight' => 1.0, 'note' => 'keep exactly']];
        if ($rust) {
            $entry += ['kind' => 'rust-source', 'path' => $root.'/'.$letter];
            File::ensureDirectoryExists($entry['path'].'/src');
            File::put($entry['path'].'/Cargo.toml', "[package]\nname = \"fancy-json\"\nversion = \"0.2.0\"\n");
            File::put($entry['path'].'/src/lib.rs', "pub fn parse() {}\r\n// ".$letter);
        } else {
            $entry += ['kind' => 'fixture-tarball', 'tarball' => $root.'/'.$letter.'.tgz'];
            $pack = NpmPackFixture::make($entry['tarball'], $name, '0.2.0', ['dist/index.js' => 'export const ownBytes = "'.$letter.'";']);
            $entry['integrity'] = $pack['integrity'];
        }
        $history = new FixtureCandidateHistory($root, $this->root);
        $entry['artifact'] = $history->snapshot($entry);
        $entry['restore'] = $history->remember($previous);
        if ($rust) {
            $entry = RustHostFixture::prepare($entry);
        }

        return [$entry, $history];
    }

    public function test_a_changed_retained_rust_binary_refuses_exact_restore(): void
    {
        [$old] = $this->entry('fancy-json-rs', 'a', null);
        [$next] = $this->entry('fancy-json-rs', 'b', $old);
        $this->state('fancy-json-rs', $next);
        $before = File::get($this->root.'/state.json');
        File::append($old['runtime']['binary'], 'substituted bytes');
        try {
            (new CandidateInstaller($this->root))->restore('fancy-json-rs');
            $this->fail('A changed predecessor binary was restored');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('runtime bytes changed', $error->getMessage());
        }
        $this->assertSame($before, File::get($this->root.'/state.json'));
        Process::assertNothingRan();
    }

    public function test_a_changed_rust_cache_record_cannot_replace_the_registry_checkpoint(): void
    {
        [$entry] = $this->entry('fancy-json-rs', 'a', null);
        $dir = dirname(dirname(dirname($entry['runtime']['binary'])));
        $record = json_decode(File::get($dir.'/.built.json'), true);
        $record['binary_sha256'] = str_repeat('0', 64);
        File::put($dir.'/.built.json', json_encode($record));
        $this->expectException(RuntimeException::class);
        RustJsonHost::verifySnapshot($entry);
    }

    public function test_a_substituted_selected_binary_never_falls_back_to_the_shared_rust_driver(): void
    {
        [$entry] = $this->entry('fancy-json-rs', 'a', null);
        $this->state('fancy-json-rs', $entry);
        File::append($entry['runtime']['binary'], 'different binary');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no shared driver fallback');
        ProcessFlowRuntime::rust();
    }

    private function state(string $repo, array $entry): void
    {
        File::put($this->root.'/state.json', json_encode([$repo => $entry, 'another-package' => ['commit' => str_repeat('f', 40)]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");
    }
}
