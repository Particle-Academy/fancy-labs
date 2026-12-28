<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Cowork\SocketCandidates;
use App\Lab\Cowork\SocketServer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class SocketCandidateUsageTest extends TestCase
{
    private string $root;

    private string $host;

    private array $entries = [];

    private array $measurement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/socket-usage-'.bin2hex(random_bytes(5)));
        $this->host = $this->root.'/host';
        config(['lab.cowork.root' => $this->root.'/cowork', 'lab.certify.candidates' => $this->root.'/state.json']);
        $lock = ['lockfileVersion' => 3, 'packages' => []];
        $sources = [];
        foreach (SocketCandidates::PACKAGES as $repo => $name) {
            $code = 'export function request() { return "a real effect"; }';
            $tar = $this->root.'/cowork/candidates/'.$repo.'/package.tgz';
            $pack = NpmPackFixture::make($tar, $name, '0.2.0', ['dist/index.js' => $code]);
            $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $name, 'version' => '0.2.0',
                'commit' => str_repeat($repo === 'fancy-sockets' ? 'b' : 'c', 40), 'tarball' => $tar, 'integrity' => $pack['integrity']];
            $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/cowork/candidates'))->snapshot($entry);
            $this->entries[$repo] = $entry;
            $package = $this->host.'/node_modules/'.$name;
            File::ensureDirectoryExists($package.'/dist');
            File::put($package.'/package.json', (new \PharData($tar))['package/package.json']->getContent());
            File::put($package.'/dist/index.js', $code);
            $lock['packages']['node_modules/'.$name] = ['version' => '0.2.0', 'resolved' => 'file:'.$tar, 'integrity' => $pack['integrity']];
            $sources[] = ['package' => $name, 'package_root' => realpath($package), 'path' => realpath($package.'/dist/index.js'),
                'sha256' => hash('sha256', $code), 'functions' => [['name' => 'request', 'start' => 7, 'end' => strlen($code), 'count' => 1]]];
        }
        File::put($this->host.'/package.json', '{"private":true}');
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            File::put($this->host.'/'.$file, json_encode($lock, JSON_THROW_ON_ERROR));
        }
        File::put($this->root.'/state.json', json_encode($this->entries, JSON_THROW_ON_ERROR));
        File::put($this->host.'/lab-candidates.json', json_encode($this->entries, JSON_THROW_ON_ERROR));
        $this->measurement = ['schema' => 'v8-functions-v2', 'phase' => 'sockets', 'files' => 2,
            'packages' => array_values(SocketCandidates::PACKAGES), 'sources' => $sources];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_request_functions_from_the_selected_installed_bytes_record_the_exact_commits(): void
    {
        $used = $this->usage();
        $this->assertSame(['fancy-sockets' => str_repeat('b', 40), 'fancy-ws' => str_repeat('c', 40)], array_column($used, 'reference', 'repo'));
    }

    public function test_module_evaluation_without_a_called_function_earns_no_candidate_credit(): void
    {
        $this->measurement['sources'][0]['functions'] = [['name' => '', 'start' => 0,
            'end' => filesize($this->measurement['sources'][0]['path']), 'count' => 1]];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('never executed');
        $this->usage();
    }

    #[DataProvider('badEvidence')]
    public function test_imports_missing_functions_wrong_files_and_hashes_refuse_credit(string $fault): void
    {
        match ($fault) {
            'import only' => $this->measurement['sources'][0]['functions'] = [],
            'wrong hash' => $this->measurement['sources'][0]['sha256'] = str_repeat('0', 64),
            'wrong root' => $this->measurement['sources'][0]['package_root'] = $this->root,
            'no package' => $this->measurement['packages'] = [],
            'no sources' => $this->measurement['sources'] = [],
        };
        $this->expectException(RuntimeException::class);
        $this->usage();
    }

    public static function badEvidence(): array
    {
        return array_map(static fn (string $case): array => [$case], ['import only', 'wrong hash', 'wrong root', 'no package', 'no sources']);
    }

    #[DataProvider('ledgers')]
    public function test_a_nested_released_copy_in_either_ledger_cannot_be_selected(string $file): void
    {
        $lock = json_decode(File::get($this->host.'/'.$file), true);
        $lock['packages']['node_modules/another/node_modules/@particle-academy/fancy-ws'] = ['version' => '0.1.0', 'integrity' => 'released'];
        File::put($this->host.'/'.$file, json_encode($lock));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('released or nested');
        $this->usage();
    }

    public static function ledgers(): array
    {
        return [['package-lock.json'], ['node_modules/.package-lock.json']];
    }

    public function test_changed_installed_bytes_refuse_even_when_the_ledgers_and_version_still_match(): void
    {
        File::append($this->measurement['sources'][0]['path'], 'changed');
        $this->expectException(RuntimeException::class);
        $this->usage();
    }

    public function test_a_usage_ledger_naming_another_commit_does_not_count(): void
    {
        $this->entries['fancy-ws']['commit'] = str_repeat('d', 40);
        File::put($this->host.'/lab-candidates.json', json_encode($this->entries));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('selected candidate commit');
        $this->usage();
    }

    public function test_genie_mode_cannot_persist_socket_package_credit(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Genie socket mode');
        SocketCandidates::verifyReceipt(['used_packages' => [['repo' => 'fancy-ws']]], ['sockets' => 'genie']);
    }

    public function test_a_removed_selection_cannot_persist_an_earlier_socket_receipt(): void
    {
        $selection = SocketCandidates::fingerprint(SocketCandidates::selected());
        File::put($this->root.'/state.json', '{}');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('selection changed');
        SocketCandidates::verifyReceipt(['used_packages' => [], 'socket_receipt' => [
            'selection' => $selection, 'host' => $this->host,
            'server_commit' => str_repeat('b', 40), 'measurement' => $this->measurement,
        ]], ['sockets' => 'fancy-sockets']);
    }

    public function test_a_missing_host_is_not_built_while_persisting_socket_usage(): void
    {
        config(['lab.cowork.sockets.server' => 'fancy-sockets']);
        $server = SocketServer::fromConfig();
        Process::fake()->preventStrayProcesses();
        try {
            SocketCandidates::verifyReceipt(['used_packages' => [], 'socket_receipt' => [
                'selection' => SocketCandidates::fingerprint(SocketCandidates::selected()),
                'host' => $server->dir(), 'server_commit' => str_repeat('b', 40),
                'measurement' => $this->measurement,
            ]], ['sockets' => 'fancy-sockets']);
            $this->fail('A missing host was accepted');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('no install or rebuild', $error->getMessage());
        }
        Process::assertNothingRan();
    }

    private function usage(): array
    {
        return SocketCandidates::usage($this->host, SocketCandidates::selected(), $this->measurement);
    }
}
