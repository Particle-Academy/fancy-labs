<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Devtools\DevtoolsFixture;
use App\Lab\Devtools\DevtoolsPackages;
use App\Lab\Devtools\DevtoolsUsage;
use App\Lab\Records\CliSurfaces;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class DevtoolsArtifactTest extends TestCase
{
    private string $root;

    private array $candidate;

    public function test_the_run_surface_rejects_unknown_fixture_files(): void
    {
        foreach (['devtools-result.json', 'fixture/package-lock.json', 'fixture/dist/assets/index-proof.js'] as $path) {
            $this->assertNotNull(CliSurfaces::classify('kit-run', $path), $path);
        }
        $this->assertNull(CliSurfaces::classify('kit-run', 'fixture/unregistered-report.json'));
        $this->assertFalse(CliSurfaces::recognisesName('lighthouse-report.json'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/devtools-proof-'.bin2hex(random_bytes(5)));
        config(['lab.devtools.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json']);
        $files = ['dist/index.js' => 'export const candidate=true;', 'dist/styles.css' => '.panel{color:red}', 'dist/helper.js' => 'export const helper=true;'];
        $pack = NpmPackFixture::make($this->root.'/candidates/candidate.tgz', DevtoolsPackages::NAME, '0.2.0', $files);
        $this->candidate = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => DevtoolsPackages::NAME, 'version' => '0.2.0',
            'commit' => str_repeat('a', 40), 'tarball' => $this->root.'/candidates/candidate.tgz', 'integrity' => $pack['integrity']];
        $this->candidate['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->candidate);
        File::put($this->root.'/state.json', json_encode([DevtoolsPackages::REPO => $this->candidate]));
        $package = $this->root.'/consumer/node_modules/'.DevtoolsPackages::NAME;
        foreach ($files as $relative => $bytes) {
            File::ensureDirectoryExists(dirname($package.'/'.$relative));
            File::put($package.'/'.$relative, $bytes);
        }
        File::put($package.'/package.json', json_encode(['name' => DevtoolsPackages::NAME, 'version' => '0.2.0']));
        File::put($this->root.'/consumer/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.DevtoolsPackages::NAME => ['version' => '0.2.0', 'integrity' => $pack['integrity']]]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_exact_artifact_selection_and_installed_modules_agree(): void
    {
        $this->assertSame($this->candidate, DevtoolsFixture::selected());
        $this->assertCount(3, DevtoolsFixture::modules($this->root.'/consumer', $this->candidate));
    }

    public static function tampering(): array
    {
        return ['changed module' => ['module'], 'removed packed helper' => ['missing'], 'rewritten exports' => ['manifest'], 'changed installed integrity' => ['integrity']];
    }

    #[DataProvider('tampering')]
    public function test_no_changed_or_missing_installed_bytes_can_earn_credit(string $mode): void
    {
        $package = $this->root.'/consumer/node_modules/'.DevtoolsPackages::NAME;
        if ($mode === 'module') {
            File::append($package.'/dist/index.js', 'changed');
        }
        if ($mode === 'missing') {
            File::delete($package.'/dist/helper.js');
        }
        if ($mode === 'manifest') {
            File::put($package.'/package.json', json_encode(['name' => DevtoolsPackages::NAME, 'version' => '0.2.0', 'exports' => './other.js']));
        }
        if ($mode === 'integrity') {
            File::put($this->root.'/consumer/node_modules/.package-lock.json', '{"packages":{}}');
        }
        $this->expectException(RuntimeException::class);
        DevtoolsFixture::modules($this->root.'/consumer', $this->candidate);
    }

    public function test_tampered_browser_bundle_cannot_reuse_a_plausible_success_receipt(): void
    {
        File::ensureDirectoryExists($this->root.'/consumer/dist/assets');
        File::put($this->root.'/consumer/dist/index.html', '<script src="assets/app.js"></script>');
        File::put($this->root.'/consumer/dist/assets/app.js', 'original browser code');
        $fixture = ['dir' => $this->root.'/consumer', 'candidate' => $this->candidate,
            'modules' => DevtoolsFixture::modules($this->root.'/consumer', $this->candidate),
            'bundles' => ['assets/app.js' => hash_file('sha256', $this->root.'/consumer/dist/assets/app.js'), 'index.html' => hash_file('sha256', $this->root.'/consumer/dist/index.html')]];
        File::ensureDirectoryExists($this->root.'/run');
        File::put($this->root.'/run/devtools-fixture.json', json_encode($fixture));
        File::put($this->root.'/run/devtools-result.json', json_encode(DevtoolsPanelTest::good()));
        $summary = ['structural' => ['outcome' => 'pass'], 'run_dir' => $this->root.'/run', 'devtools_fixture' => $fixture, 'driver_exit' => 0];
        $this->assertSame(str_repeat('a', 40), DevtoolsUsage::collect($summary)[0]['reference']);
        File::put($this->root.'/consumer/dist/assets/app.js', 'different browser code');
        $this->expectException(RuntimeException::class);
        DevtoolsUsage::collect($summary);
    }
}
