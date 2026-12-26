<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Records\CliSurfaces;
use App\Lab\Tui\TuiFixture;
use App\Lab\Tui\TuiPackages;
use App\Lab\Tui\TuiUsage;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class TuiArtifactTest extends TestCase
{
    private string $root;

    private array $candidate;

    public function test_the_artifact_view_classifies_original_terminal_protocol_and_execution_receipts(): void
    {
        foreach (['tui-result.json', 'tui-fixture.json', 'tui-job.json', 'tui-server.log', 'tui-network.log', 'coverage/coverage-native.json', 'fixture/package-lock.json'] as $file) {
            $this->assertNotNull(CliSurfaces::classify('kit-run', $file), $file);
        }
        $this->assertNull(CliSurfaces::classify('kit-run', 'unregistered-output.json'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/tui-'.bin2hex(random_bytes(5)));
        config(['lab.tui.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json']);
        $files = ['dist/index.mjs' => 'export function server(){}', 'dist/keyboard.mjs' => 'console.error("ready");', 'dist/shared.mjs' => 'export const helper=1;'];
        $pack = NpmPackFixture::make($this->root.'/candidates/candidate.tgz', TuiPackages::NAME, '0.2.0', $files);
        $this->candidate = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => TuiPackages::NAME, 'version' => '0.2.0',
            'commit' => str_repeat('a', 40), 'tarball' => $this->root.'/candidates/candidate.tgz', 'integrity' => $pack['integrity']];
        $this->candidate['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->candidate);
        File::put($this->root.'/state.json', json_encode([TuiPackages::REPO => $this->candidate]));
        $package = $this->root.'/consumer/node_modules/'.TuiPackages::NAME;
        File::ensureDirectoryExists($package.'/dist');
        foreach ($files as $path => $bytes) {
            File::put($package.'/'.$path, $bytes);
        }
        File::put($package.'/package.json', json_encode(['name' => TuiPackages::NAME, 'version' => '0.2.0']));
        File::put($this->root.'/consumer/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.TuiPackages::NAME => ['version' => '0.2.0', 'integrity' => $pack['integrity']]]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_exact_installed_bytes_with_original_execution_receipts_earn_only_the_selected_commit(): void
    {
        $summary = $this->receipt();
        $this->assertSame($this->candidate, TuiFixture::selected());
        $this->assertCount(3, TuiFixture::modules($this->root.'/consumer', $this->candidate));
        $this->assertSame([['repo' => TuiPackages::REPO, 'name' => TuiPackages::NAME, 'ecosystem' => 'npm', 'version' => '0.2.0', 'reference' => str_repeat('a', 40)]], TuiUsage::collect($summary));
        $this->assertSame([], TuiUsage::collect(array_replace($summary, ['structural' => ['outcome' => 'fail']])));
    }

    public static function defects(): array
    {
        return array_combine(['module', 'missing', 'manifest', 'integrity', 'coverage', 'never-executed', 'result', 'candidate', 'host-app'],
            array_map(static fn ($mode) => [$mode], ['module', 'missing', 'manifest', 'integrity', 'coverage', 'never-executed', 'result', 'candidate', 'host-app']));
    }

    #[DataProvider('defects')]
    public function test_tampering_or_no_own_execution_cannot_earn_credit(string $mode): void
    {
        $summary = $this->receipt();
        $package = $this->root.'/consumer/node_modules/'.TuiPackages::NAME;
        match ($mode) {
            'module' => File::append($package.'/dist/index.mjs', 'changed'),
            'missing' => File::delete($package.'/dist/shared.mjs'),
            'manifest' => File::put($package.'/package.json', '{}'),
            'integrity' => File::put($this->root.'/consumer/node_modules/.package-lock.json', '{"packages":{}}'),
            'coverage' => File::delete($this->root.'/run/coverage/coverage-native.json'),
            'never-executed' => File::put($this->root.'/run/coverage/coverage-native.json', json_encode(['result' => []])),
            'result' => File::put($this->root.'/run/tui-result.json', '{}'),
            'candidate' => File::put($this->root.'/state.json', '{}'),
            'host-app' => File::append($this->root.'/consumer/app.mjs', 'changed'),
        };
        $this->expectException(RuntimeException::class);
        TuiUsage::collect($summary);
    }

    private function receipt(): array
    {
        File::ensureDirectoryExists($this->root.'/run/coverage');
        File::put($this->root.'/consumer/app.mjs', 'fixture-app');
        $fixture = ['app_sha256' => hash_file('sha256', $this->root.'/consumer/app.mjs'), 'dir' => $this->root.'/consumer', 'candidate' => $this->candidate,
            'modules' => TuiFixture::modules($this->root.'/consumer', $this->candidate)];
        File::put($this->root.'/run/tui-fixture.json', json_encode($fixture));
        File::put($this->root.'/run/tui-result.json', json_encode(TuiConsumerTest::good()));
        $url = 'file:///'.ltrim(str_replace('\\', '/', $fixture['dir'].'/node_modules/'.TuiPackages::NAME.'/dist/index.mjs'), '/');
        File::put($this->root.'/run/coverage/coverage-native.json', json_encode(['result' => [['url' => $url,
            'functions' => array_map(static fn ($name) => ['functionName' => $name, 'ranges' => [['startOffset' => 0, 'endOffset' => 26, 'count' => 1]]], ['FancyTuiProvider', 'MultilineInput', 'Pillbox', 'StaticList', 'createTuiSurfaceRegistry'])]]]));

        return ['structural' => ['outcome' => 'pass'], 'run_dir' => $this->root.'/run', 'tui_fixture' => $fixture, 'driver_exit' => 0];
    }
}
