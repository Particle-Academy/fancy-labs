<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Audio\AudioFixture;
use App\Lab\Audio\AudioPackages;
use App\Lab\Audio\AudioUsage;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Records\CliSurfaces;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class AudioArtifactTest extends TestCase
{
    private string $root;

    private array $candidate;

    public function test_the_artifact_view_classifies_original_browser_and_execution_receipts(): void
    {
        foreach (['audio-result.json', 'audio-fixture.json', 'audio-job.json', 'audio-server.log', 'audio-network.log', 'audio-coverage.json', 'fixture/package-lock.json'] as $file) {
            $this->assertNotNull(CliSurfaces::classify('kit-run', $file), $file);
        }
        $this->assertNull(CliSurfaces::classify('kit-run', 'unregistered-output.json'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/audio-'.bin2hex(random_bytes(5)));
        config(['lab.audio.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json']);
        $files = ['dist/index.js' => 'export function server(){}', 'dist/analysis.js' => 'console.error("ready");', 'dist/shared.js' => 'export const helper=1;', 'dist/modulate.js' => 'export const helper=1;', 'dist/worklet.js' => 'registerProcessor;'];
        $pack = NpmPackFixture::make($this->root.'/candidates/candidate.tgz', AudioPackages::NAME, '0.2.0', $files);
        $this->candidate = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => AudioPackages::NAME, 'version' => '0.2.0',
            'commit' => str_repeat('a', 40), 'tarball' => $this->root.'/candidates/candidate.tgz', 'integrity' => $pack['integrity']];
        $this->candidate['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->candidate);
        File::put($this->root.'/state.json', json_encode([AudioPackages::REPO => $this->candidate]));
        $package = $this->root.'/consumer/node_modules/'.AudioPackages::NAME;
        File::ensureDirectoryExists($package.'/dist');
        foreach ($files as $path => $bytes) {
            File::put($package.'/'.$path, $bytes);
        }
        File::put($package.'/package.json', json_encode(['name' => AudioPackages::NAME, 'version' => '0.2.0']));
        File::put($this->root.'/consumer/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.AudioPackages::NAME => ['version' => '0.2.0', 'integrity' => $pack['integrity']]]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_exact_installed_bytes_with_original_browser_execution_receipts_earn_only_the_selected_commit(): void
    {
        $summary = $this->receipt();
        $this->assertSame($this->candidate, AudioFixture::selected());
        $this->assertCount(5, AudioFixture::modules($this->root.'/consumer', $this->candidate));
        $this->assertSame([['repo' => AudioPackages::REPO, 'name' => AudioPackages::NAME, 'ecosystem' => 'npm', 'version' => '0.2.0', 'reference' => str_repeat('a', 40)]], AudioUsage::collect($summary));
        $this->assertSame([], AudioUsage::collect(array_replace($summary, ['structural' => ['outcome' => 'fail']])));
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
        $package = $this->root.'/consumer/node_modules/'.AudioPackages::NAME;
        match ($mode) {
            'module' => File::append($package.'/dist/index.js', 'changed'),
            'missing' => File::delete($package.'/dist/shared.js'),
            'manifest' => File::put($package.'/package.json', '{}'),
            'integrity' => File::put($this->root.'/consumer/node_modules/.package-lock.json', '{"packages":{}}'),
            'coverage' => File::delete($this->root.'/run/audio-coverage.json'),
            'never-executed' => File::put($this->root.'/run/audio-coverage.json', json_encode(['result' => []])),
            'result' => File::put($this->root.'/run/audio-result.json', '{}'),
            'candidate' => File::put($this->root.'/state.json', '{}'),
            'host-app' => File::append($this->root.'/consumer/page.mjs', 'changed'),
        };
        $this->expectException(RuntimeException::class);
        AudioUsage::collect($summary);
    }

    private function receipt(): array
    {
        File::ensureDirectoryExists($this->root.'/run/coverage');
        File::put($this->root.'/consumer/page.mjs', 'fixture-app');
        $fixture = ['page_sha256' => hash_file('sha256', $this->root.'/consumer/page.mjs'), 'dir' => $this->root.'/consumer', 'candidate' => $this->candidate,
            'modules' => AudioFixture::modules($this->root.'/consumer', $this->candidate)];
        File::put($this->root.'/run/audio-fixture.json', json_encode($fixture));
        $capture = AudioConsumerTest::good();
        $capture['origin'] = 'http://127.0.0.1:12345';
        $capture['requests'] = array_map(static fn ($file, $hash) => ['path' => '/'.$file, 'sha256' => $hash], array_keys($fixture['modules']), array_values($fixture['modules']));
        File::put($this->root.'/run/audio-result.json', json_encode($capture));
        $url = 'http://127.0.0.1:12345/dist/index.js';
        File::put($this->root.'/run/audio-coverage.json', json_encode(['result' => [['url' => $url,
            'functions' => array_map(static fn ($name) => ['functionName' => $name, 'ranges' => [['startOffset' => 0, 'endOffset' => 26, 'count' => 1]]], ['analyseBuffer', 'AudioInput', 'start', 'stop', 'evaluate'])]]]));

        return ['structural' => ['outcome' => 'pass'], 'run_dir' => $this->root.'/run', 'audio_fixture' => $fixture, 'driver_exit' => 0];
    }
}
