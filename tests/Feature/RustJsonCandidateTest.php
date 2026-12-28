<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Lanes\RustJsonHost;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class RustJsonCandidateTest extends TestCase
{
    private string $root;

    private array $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/rust-json-'.bin2hex(random_bytes(5)));
        $source = $this->root.'/candidates/selected';
        File::ensureDirectoryExists($source.'/src');
        File::put($source.'/Cargo.toml', "[package]\nname = \"fancy-json\"\nversion = \"0.1.2\"\n");
        File::put($source.'/src/lib.rs', 'pub fn parser() {}');
        $this->entry = ['ecosystem' => 'crates', 'kind' => 'rust-source', 'name' => 'fancy-json',
            'version' => '0.1.2', 'commit' => str_repeat('b', 40), 'path' => $source];
        $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry);
        config(['lab.rust_candidates.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json']);
        File::put($this->root.'/state.json', json_encode(['fancy-json-rs' => $this->entry], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_the_retained_crate_has_exact_source_provenance_and_never_changes_the_shared_cargo_files(): void
    {
        $before = hash_file('sha256', base_path('lanes/rust/Cargo.lock'));
        $selected = RustJsonHost::selected();
        $this->assertSame($this->entry['commit'], $selected['commit']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $selected['source_sha256']);
        $this->assertSame($before, hash_file('sha256', base_path('lanes/rust/Cargo.lock')));
    }

    public function test_changed_source_is_refused_even_when_the_manifest_and_commit_still_match(): void
    {
        File::append($this->entry['path'].'/src/lib.rs', 'changed');
        $this->expectException(RuntimeException::class);
        RustJsonHost::selected();
    }

    public function test_a_run_credits_the_crate_only_after_both_real_operations_at_the_selected_identity(): void
    {
        $selected = RustJsonHost::selected();
        $used = RustJsonHost::verifyIdentity($selected, $this->identity($selected));
        $this->assertSame('fancy-json-rs', $used['repo']);
        $this->assertSame($this->entry['commit'], $used['reference']);
    }

    #[DataProvider('badProofs')]
    public function test_released_missing_or_unexecuted_crate_proofs_are_refused(string $fault): void
    {
        $selected = RustJsonHost::selected();
        $identity = $this->identity($selected);
        match ($fault) {
            'released commit' => $identity['commit'] = str_repeat('c', 40),
            'released version' => $identity['version'] = '0.1.1',
            'wrong source bytes' => $identity['source_sha256'] = str_repeat('0', 64),
            'wrong host' => $identity['host_key'] = str_repeat('0', 64),
            'only loaded' => $identity['calls'] = ['parse' => 0, 'serialize' => 0],
            'parser not called' => $identity['calls']['parse'] = 0,
            'serializer not called' => $identity['calls']['serialize'] = 0,
            'missing' => $identity = [],
        };
        $this->expectException(RuntimeException::class);
        RustJsonHost::verifyIdentity($selected, $identity);
    }

    public static function badProofs(): array
    {
        return array_map(static fn ($fault) => [$fault], ['released commit', 'released version', 'wrong source bytes', 'wrong host', 'only loaded', 'parser not called', 'serializer not called', 'missing']);
    }

    private function identity(array $selected): array
    {
        return ['schema' => 'rust-json-execution.v1', 'name' => 'fancy-json', 'version' => $selected['version'],
            'commit' => $selected['commit'], 'source_sha256' => $selected['source_sha256'],
            'host_key' => RustJsonHost::key($selected), 'calls' => ['parse' => 1, 'serialize' => 1]];
    }
}
