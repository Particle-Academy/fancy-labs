<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Cowork\SocketServer;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class CoreCandidateRoutesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/core-candidates-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
        config([
            'lab.certify.candidates' => $this->root.'/candidates.json',
            'lab.cowork.root' => $this->root.'/cowork',
            'lab.cowork.sockets.server' => SocketServer::FANCY_SOCKETS,
            'lab.cowork.sockets.commit' => str_repeat('a', 40),
            'lab.rust_candidates.root' => $this->root.'/rust',
        ]);
        File::put($this->root.'/candidates.json', '{}');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    #[DataProvider('packages')]
    public function test_required_infrastructure_packages_have_a_candidate_install_route(string $repo, string $ecosystem, string $name): void
    {
        $this->assertSame(['ecosystem' => $ecosystem, 'name' => $name, 'repo' => $repo], (new CandidateInstaller($this->root))->resolve($repo));
    }

    public static function packages(): array
    {
        return [
            'socket server' => ['fancy-sockets', 'npm', '@particle-academy/fancy-sockets'],
            'WebSocket bridge' => ['fancy-ws', 'npm', '@particle-academy/fancy-ws'],
            'Rust JSON' => ['fancy-json-rs', 'crates', 'fancy-json'],
        ];
    }

    #[DataProvider('socketPackages')]
    public function test_each_selected_socket_artifact_changes_the_server_cache_identity(string $repo): void
    {
        $plain = SocketServer::fromConfig()->dir();
        $this->select($repo);

        $this->assertNotSame($plain, SocketServer::fromConfig()->dir(), 'A selected artifact must not reuse the configured released server.');
    }

    public static function socketPackages(): array
    {
        return [['fancy-sockets'], ['fancy-ws']];
    }

    public function test_a_tampered_selected_socket_artifact_refuses_before_release_fallback(): void
    {
        $entry = $this->select('fancy-sockets');
        File::append($entry['tarball'], 'tampered');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('candidate');
        SocketServer::fromConfig();
    }

    public function test_no_selection_keeps_the_original_configured_server_directory(): void
    {
        $this->assertSame($this->root.'/cowork/sockets/'.str_repeat('a', 40), SocketServer::fromConfig()->dir());
    }

    private function select(string $repo): array
    {
        $dir = $this->root.'/cowork/candidates/'.$repo;
        $name = '@particle-academy/'.$repo;
        $pack = NpmPackFixture::make($dir.'/candidate.tgz', $name, '0.2.0', ['dist/index.js' => 'export const candidate = true;'], ['main' => './dist/index.js']);
        $entry = ['ecosystem' => 'npm', 'name' => $name, 'commit' => str_repeat('b', 40), 'kind' => 'fixture-tarball',
            'version' => '0.2.0', 'tarball' => $dir.'/candidate.tgz', 'integrity' => $pack['integrity']];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/cowork/candidates'))->snapshot($entry);
        File::put($this->root.'/candidates.json', json_encode([$repo => $entry], JSON_THROW_ON_ERROR));

        return $entry;
    }
}
