<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\FlowMcp\FlowMcpFixture;
use App\Lab\FlowMcp\FlowMcpPackages;
use App\Lab\FlowMcp\FlowMcpUsage;
use App\Lab\Records\CliSurfaces;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class FlowMcpArtifactTest extends TestCase
{
    private string $root;

    private array $candidate;

    public function test_the_artifact_view_classifies_original_protocol_and_execution_receipts(): void
    {
        foreach (['flow-mcp-result.json', 'flow-mcp-fixture.json', 'flow-mcp-job.json', 'flow-mcp-server.log', 'flow-mcp-network.log', 'coverage/coverage-native.json', 'fixture/package-lock.json'] as $file) {
            $this->assertNotNull(CliSurfaces::classify('kit-run', $file), $file);
        }
        $this->assertNull(CliSurfaces::classify('kit-run', 'unregistered-output.json'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/flow-mcp-'.bin2hex(random_bytes(5)));
        config(['lab.flow_mcp.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json']);
        $files = ['dist/index.js' => 'export function server(){}', 'dist/stdio.js' => 'console.error("ready");', 'dist/shared.js' => 'export const helper=1;'];
        $pack = NpmPackFixture::make($this->root.'/candidates/candidate.tgz', FlowMcpPackages::NAME, '0.2.0', $files);
        $this->candidate = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => FlowMcpPackages::NAME, 'version' => '0.2.0',
            'commit' => str_repeat('a', 40), 'tarball' => $this->root.'/candidates/candidate.tgz', 'integrity' => $pack['integrity']];
        $this->candidate['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->candidate);
        File::put($this->root.'/state.json', json_encode([FlowMcpPackages::REPO => $this->candidate]));
        $package = $this->root.'/consumer/node_modules/'.FlowMcpPackages::NAME;
        File::ensureDirectoryExists($package.'/dist');
        foreach ($files as $path => $bytes) {
            File::put($package.'/'.$path, $bytes);
        }
        File::put($package.'/package.json', json_encode(['name' => FlowMcpPackages::NAME, 'version' => '0.2.0']));
        File::put($this->root.'/consumer/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.FlowMcpPackages::NAME => ['version' => '0.2.0', 'integrity' => $pack['integrity']]]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_exact_installed_bytes_with_original_execution_receipts_earn_only_the_selected_commit(): void
    {
        $summary = $this->receipt();
        $this->assertSame($this->candidate, FlowMcpFixture::selected());
        $this->assertCount(3, FlowMcpFixture::modules($this->root.'/consumer', $this->candidate));
        $this->assertSame([['repo' => FlowMcpPackages::REPO, 'name' => FlowMcpPackages::NAME, 'ecosystem' => 'npm', 'version' => '0.2.0', 'reference' => str_repeat('a', 40)]], FlowMcpUsage::collect($summary));
        $this->assertSame([], FlowMcpUsage::collect(array_replace($summary, ['structural' => ['outcome' => 'fail']])));
    }

    public static function defects(): array
    {
        return array_combine(['module', 'missing', 'manifest', 'integrity', 'coverage', 'never-executed', 'result', 'candidate'],
            array_map(static fn ($mode) => [$mode], ['module', 'missing', 'manifest', 'integrity', 'coverage', 'never-executed', 'result', 'candidate']));
    }

    #[DataProvider('defects')]
    public function test_tampering_or_no_own_execution_cannot_earn_credit(string $mode): void
    {
        $summary = $this->receipt();
        $package = $this->root.'/consumer/node_modules/'.FlowMcpPackages::NAME;
        match ($mode) {
            'module' => File::append($package.'/dist/index.js', 'changed'),
            'missing' => File::delete($package.'/dist/shared.js'),
            'manifest' => File::put($package.'/package.json', '{}'),
            'integrity' => File::put($this->root.'/consumer/node_modules/.package-lock.json', '{"packages":{}}'),
            'coverage' => File::delete($this->root.'/run/coverage/coverage-native.json'),
            'never-executed' => File::put($this->root.'/run/coverage/coverage-native.json', json_encode(['result' => []])),
            'result' => File::put($this->root.'/run/flow-mcp-result.json', '{}'),
            'candidate' => File::put($this->root.'/state.json', '{}'),
        };
        $this->expectException(RuntimeException::class);
        FlowMcpUsage::collect($summary);
    }

    private function receipt(): array
    {
        File::ensureDirectoryExists($this->root.'/run/coverage');
        $fixture = ['dir' => $this->root.'/consumer', 'candidate' => $this->candidate,
            'modules' => FlowMcpFixture::modules($this->root.'/consumer', $this->candidate)];
        File::put($this->root.'/run/flow-mcp-fixture.json', json_encode($fixture));
        File::put($this->root.'/run/flow-mcp-result.json', json_encode(FlowMcpTest::good()));
        $url = 'file:///'.ltrim(str_replace('\\', '/', $fixture['dir'].'/node_modules/'.FlowMcpPackages::NAME.'/dist/index.js'), '/');
        File::put($this->root.'/run/coverage/coverage-native.json', json_encode(['result' => [['url' => $url,
            'functions' => [['functionName' => 'server', 'ranges' => [['startOffset' => 0, 'endOffset' => 26, 'count' => 1]]]]]]]));

        return ['structural' => ['outcome' => 'pass'], 'run_dir' => $this->root.'/run', 'flow_mcp_fixture' => $fixture, 'driver_exit' => 0];
    }
}
