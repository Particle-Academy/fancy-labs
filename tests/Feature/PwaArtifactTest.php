<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Pwa\PwaFixture;
use App\Lab\Pwa\PwaPackages;
use App\Lab\Pwa\PwaUsage;
use App\Lab\Records\CliSurfaces;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class PwaArtifactTest extends TestCase
{
    private string $root;

    private array $candidate;

    public function test_the_run_surface_rejects_unknown_fixture_files(): void
    {
        foreach (['pwa-result.json', 'fixture/package-lock.json', 'fixture/build-a/assets/index-proof.js', 'fixture/build-b/sw.js'] as $path) {
            $this->assertNotNull(CliSurfaces::classify('kit-run', $path), $path);
        }
        $this->assertNull(CliSurfaces::classify('kit-run', 'fixture/unregistered-report.json'));
        $this->assertFalse(CliSurfaces::recognisesName('lighthouse-report.json'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/pwa-proof-'.bin2hex(random_bytes(5)));
        config(['lab.pwa.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json']);
        $files = ['dist/index.js' => 'export const candidate=true;', 'dist/vite.js' => 'export const plugin=true;', 'dist/sw.js' => 'export const worker=true;', 'dist/helper.js' => 'export const helper=true;'];
        $pack = NpmPackFixture::make($this->root.'/candidates/candidate.tgz', PwaPackages::NAME, '0.2.0', $files);
        $this->candidate = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => PwaPackages::NAME, 'version' => '0.2.0',
            'commit' => str_repeat('a', 40), 'tarball' => $this->root.'/candidates/candidate.tgz', 'integrity' => $pack['integrity']];
        $this->candidate['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->candidate);
        File::put($this->root.'/state.json', json_encode([PwaPackages::REPO => $this->candidate]));
        $package = $this->root.'/consumer/node_modules/'.PwaPackages::NAME;
        foreach ($files as $relative => $bytes) {
            File::ensureDirectoryExists(dirname($package.'/'.$relative));
            File::put($package.'/'.$relative, $bytes);
        }
        File::put($package.'/package.json', json_encode(['name' => PwaPackages::NAME, 'version' => '0.2.0']));
        File::put($this->root.'/consumer/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.PwaPackages::NAME => ['version' => '0.2.0', 'integrity' => $pack['integrity']]]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_exact_artifact_selection_and_installed_modules_agree(): void
    {
        $this->assertSame($this->candidate, PwaFixture::selected());
        $this->assertCount(4, PwaFixture::modules($this->root.'/consumer', $this->candidate));
    }

    public static function tampering(): array
    {
        return ['changed module' => ['module'], 'removed packed helper' => ['missing'], 'rewritten exports' => ['manifest'], 'changed installed integrity' => ['integrity']];
    }

    #[DataProvider('tampering')]
    public function test_no_changed_or_missing_installed_bytes_can_earn_credit(string $mode): void
    {
        $package = $this->root.'/consumer/node_modules/'.PwaPackages::NAME;
        if ($mode === 'module') {
            File::append($package.'/dist/index.js', 'changed');
        }
        if ($mode === 'missing') {
            File::delete($package.'/dist/helper.js');
        }
        if ($mode === 'manifest') {
            File::put($package.'/package.json', json_encode(['name' => PwaPackages::NAME, 'version' => '0.2.0', 'exports' => './other.js']));
        }
        if ($mode === 'integrity') {
            File::put($this->root.'/consumer/node_modules/.package-lock.json', '{"packages":{}}');
        }
        $this->expectException(RuntimeException::class);
        PwaFixture::modules($this->root.'/consumer', $this->candidate);
    }

    public function test_tampered_browser_bundle_cannot_reuse_a_plausible_success_receipt(): void
    {
        foreach (['build-a', 'build-b'] as $build) {
            File::ensureDirectoryExists($this->root.'/consumer/'.$build.'/assets');
            File::put($this->root.'/consumer/'.$build.'/index.html', '<script src="assets/app.js"></script>');
            File::put($this->root.'/consumer/'.$build.'/assets/app.js', 'original browser code '.$build);
            File::put($this->root.'/consumer/'.$build.'/sw.js', 'original worker '.$build);
            File::put($this->root.'/consumer/'.$build.'/manifest.webmanifest', '{"name":"fixture"}');
        }
        $fixture = ['dir' => $this->root.'/consumer', 'candidate' => $this->candidate,
            'modules' => PwaFixture::modules($this->root.'/consumer', $this->candidate),
            'bundles' => PwaFixture::bundles($this->root.'/consumer')];
        File::ensureDirectoryExists($this->root.'/run');
        File::put($this->root.'/run/pwa-fixture.json', json_encode($fixture));
        File::put($this->root.'/run/pwa-result.json', json_encode(PwaLifecycleTest::good()));
        $summary = ['structural' => ['outcome' => 'pass'], 'run_dir' => $this->root.'/run', 'pwa_fixture' => $fixture, 'driver_exit' => 0];
        $this->assertSame(str_repeat('a', 40), PwaUsage::collect($summary)[0]['reference']);
        File::put($this->root.'/consumer/build-b/assets/app.js', 'different browser code');
        $this->expectException(RuntimeException::class);
        PwaUsage::collect($summary);
    }
}
