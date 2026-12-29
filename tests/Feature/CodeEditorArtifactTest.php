<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\SiteCandidateHistory;
use App\Lab\CodeEditor\CodeEditorFixture;
use App\Lab\CodeEditor\CodeEditorUsage;
use App\Lab\Records\CliSurfaces;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class CodeEditorArtifactTest extends TestCase
{
    private string $root;

    private array $candidate;

    public function test_the_run_surface_rejects_unknown_fixture_files(): void
    {
        foreach (['code-editor-result.json', 'fixture/package-lock.json', 'fixture/dist/assets/index-proof.js'] as $path) {
            $this->assertNotNull(CliSurfaces::classify('kit-run', $path), $path);
        }
        $this->assertNull(CliSurfaces::classify('kit-run', 'fixture/unregistered-report.json'));
        $this->assertFalse(CliSurfaces::recognisesName('lighthouse-report.json'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/code-editor-proof-'.bin2hex(random_bytes(5)));
        config(['lab.code_editor.root' => $this->root, 'lab.kit_site.root' => $this->root]);
        $files = ['dist/index.js' => 'export const candidate=true;', 'dist/styles.css' => '.panel{color:red}', 'dist/helper.js' => 'export const helper=true;'];
        $pack = NpmPackFixture::make($this->root.'/candidates/candidate.tgz', CodeEditorFixture::NAME, '0.2.0', $files);
        $this->candidate = ['ecosystem' => 'npm', 'kind' => 'npm', 'name' => CodeEditorFixture::NAME, 'version' => '0.2.0',
            'commit' => str_repeat('a', 40), 'tarball' => $this->root.'/candidates/candidate.tgz', 'integrity' => $pack['integrity']];
        (new SiteCandidateHistory($this->root))->snapshot($this->candidate);
        File::put($this->root.'/candidates.json', json_encode([CodeEditorFixture::REPO => $this->candidate]));
        $package = $this->root.'/consumer/node_modules/'.CodeEditorFixture::NAME;
        foreach ($files as $relative => $bytes) {
            File::ensureDirectoryExists(dirname($package.'/'.$relative));
            File::put($package.'/'.$relative, $bytes);
        }
        File::put($package.'/package.json', json_encode(['name' => CodeEditorFixture::NAME, 'version' => '0.2.0']));
        File::put($this->root.'/consumer/node_modules/.package-lock.json', json_encode(['packages' => ['node_modules/'.CodeEditorFixture::NAME => ['version' => '0.2.0', 'integrity' => $pack['integrity']]]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_exact_artifact_selection_and_installed_modules_agree(): void
    {
        $this->assertSame($this->candidate, CodeEditorFixture::selected());
        $this->assertCount(3, CodeEditorFixture::modules($this->root.'/consumer', $this->candidate));
    }

    public static function tampering(): array
    {
        return ['changed module' => ['module'], 'removed packed helper' => ['missing'], 'rewritten exports' => ['manifest'], 'changed installed integrity' => ['integrity']];
    }

    #[DataProvider('tampering')]
    public function test_no_changed_or_missing_installed_bytes_can_earn_credit(string $mode): void
    {
        $package = $this->root.'/consumer/node_modules/'.CodeEditorFixture::NAME;
        if ($mode === 'module') {
            File::append($package.'/dist/index.js', 'changed');
        }
        if ($mode === 'missing') {
            File::delete($package.'/dist/helper.js');
        }
        if ($mode === 'manifest') {
            File::put($package.'/package.json', json_encode(['name' => CodeEditorFixture::NAME, 'version' => '0.2.0', 'exports' => './other.js']));
        }
        if ($mode === 'integrity') {
            File::put($this->root.'/consumer/node_modules/.package-lock.json', '{"packages":{}}');
        }
        $this->expectException(RuntimeException::class);
        CodeEditorFixture::modules($this->root.'/consumer', $this->candidate);
    }

    public function test_tampered_browser_bundle_cannot_reuse_a_plausible_success_receipt(): void
    {
        File::ensureDirectoryExists($this->root.'/consumer/dist/assets');
        File::put($this->root.'/consumer/dist/index.html', '<script src="assets/app.js"></script>');
        File::put($this->root.'/consumer/dist/assets/app.js', 'original browser code');
        File::put($this->root.'/consumer/dist/code-editor-modules.json', json_encode(CodeEditorFixture::modules($this->root.'/consumer', $this->candidate)));
        $fixture = ['dir' => $this->root.'/consumer', 'candidate' => $this->candidate,
            'modules' => CodeEditorFixture::modules($this->root.'/consumer', $this->candidate),
            'bundles' => CodeEditorFixture::bundles($this->root.'/consumer')];
        File::ensureDirectoryExists($this->root.'/run');
        File::put($this->root.'/run/code-editor-fixture.json', json_encode($fixture));
        File::put($this->root.'/run/code-editor-result.json', json_encode(CodeEditorBrowserTest::good()));
        $summary = ['structural' => ['outcome' => 'pass'], 'run_dir' => $this->root.'/run', 'code_editor_fixture' => $fixture, 'driver_exit' => 0];
        $this->assertSame(str_repeat('a', 40), CodeEditorUsage::collect($summary)[0]['reference']);
        File::put($this->root.'/consumer/dist/assets/app.js', 'different browser code');
        $this->expectException(RuntimeException::class);
        CodeEditorUsage::collect($summary);
    }
}
