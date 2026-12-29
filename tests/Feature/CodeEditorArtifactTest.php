<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CodeEditor\CodeEditorFixture;
use App\Lab\CodeEditor\CodeEditorRunner;
use App\Lab\CodeEditor\CodeEditorUsage;
use App\Lab\KitSite\SiteCandidateHistory;
use App\Lab\Records\CliSurfaces;
use App\Lab\Records\KitRunArtifacts;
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

    public function test_a_selected_tarball_changed_after_recording_is_refused(): void
    {
        $this->assertSame($this->candidate, CodeEditorFixture::selected());
        File::append($this->candidate['tarball'], 'changed after recording');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Select an exact fancy-code candidate');
        CodeEditorFixture::selected();
    }

    public function test_a_bundle_cannot_load_a_module_with_different_package_bytes(): void
    {
        $directory = $this->root.'/consumer';
        $modules = CodeEditorFixture::modules($directory, $this->candidate);
        File::ensureDirectoryExists($directory.'/dist');
        File::put($directory.'/dist/code-editor-modules.json', json_encode(['dist/index.js' => str_repeat('0', 64)]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the verified candidate bytes');
        CodeEditorFixture::loadedModules($directory, $modules);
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

    private function receipt(): array
    {
        $dir = $this->root.'/consumer';
        File::ensureDirectoryExists($dir.'/dist/assets');
        File::put($dir.'/dist/index.html', '<script src="assets/app.js"></script>');
        File::put($dir.'/dist/assets/app.js', 'original browser code');
        $modules = CodeEditorFixture::modules($dir, $this->candidate);
        File::put($dir.'/dist/code-editor-modules.json', json_encode($modules));
        $fixture = ['dir' => $dir, 'candidate' => $this->candidate, 'modules' => $modules, 'bundles' => CodeEditorFixture::bundles($dir)];
        $capture = CodeEditorBrowserTest::good() + ['nonce' => str_repeat('c', 48), 'candidate' => $this->candidate,
            'driver_sha256' => hash_file('sha256', base_path('lanes/code-editor/driver.mjs'))];
        $run = $this->root.'/run';
        File::ensureDirectoryExists($run);
        File::put($run.'/code-editor-fixture.json', json_encode($fixture));
        File::put($run.'/code-editor-result.json', json_encode($capture));
        File::put($run.'/code-editor-job.json', json_encode(['nonce' => str_repeat('c', 48), 'fixture' => $fixture,
            'driver_sha256' => $capture['driver_sha256']]));
        File::put($run.'/code-editor-exit.json', json_encode(['exit' => 0, 'pid' => 42]));

        return ['structural' => ['outcome' => 'pass'], 'run_dir' => $run, 'code_editor_fixture' => $fixture, 'driver_exit' => 0];
    }

    public function test_tampered_browser_bundle_cannot_reuse_a_plausible_success_receipt(): void
    {
        $summary = $this->receipt();
        $this->assertSame(str_repeat('a', 40), CodeEditorUsage::collect($summary)[0]['reference']);
        File::put($this->root.'/consumer/dist/assets/app.js', 'different browser code');
        $this->expectException(RuntimeException::class);
        CodeEditorUsage::collect($summary);
    }

    public function test_a_failed_run_with_an_intact_capture_earns_no_credit(): void
    {
        $summary = $this->receipt();
        $this->assertCount(1, CodeEditorUsage::collect($summary));
        $summary['structural']['outcome'] = 'fail';
        $this->assertSame([], CodeEditorUsage::collect($summary));
    }

    public function test_a_failing_capture_labelled_as_a_pass_cannot_earn_credit(): void
    {
        $summary = $this->receipt();
        $this->assertCount(1, CodeEditorUsage::collect($summary));
        $file = $this->root.'/run/code-editor-result.json';
        $capture = json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR);
        $capture['browsers']['chromium']['edits']['enter']['undo']['text'] = 'wrong undo text';
        File::put($file, json_encode($capture));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no complete execution');
        CodeEditorUsage::collect($summary);
    }

    public function test_browser_host_dependencies_stay_outside_the_public_run_artifact_directory(): void
    {
        $host = $this->root.'/built-host';
        foreach (CodeEditorRunner::FIXTURE_RECEIPTS as $relative) {
            File::ensureDirectoryExists(dirname($host.'/'.$relative));
            File::put($host.'/'.$relative, 'Synthetic public receipt');
        }
        File::ensureDirectoryExists($host.'/node_modules');
        File::put($host.'/node_modules/private.txt', 'Not a run artifact');
        $run = CodeEditorRunner::directory(42);
        CodeEditorRunner::publishFixture(['dir' => $host], $run);
        File::put($run.'/code-editor-result.json', '{}');
        $listing = KitRunArtifacts::dir(42)->listing();
        $this->assertContains('code-editor-result.json', array_column($listing['files'], 'path'));
        $this->assertSame([], $listing['unclassified']);
        $this->assertFileDoesNotExist($run.'/fixture/node_modules/private.txt');
    }

    public static function staleReceipts(): array
    {
        return [['nonce'], ['candidate'], ['driver'], ['exit'], ['missing-job']];
    }

    #[DataProvider('staleReceipts')]
    public function test_a_success_from_another_job_driver_or_unfinished_process_cannot_earn_credit(string $fault): void
    {
        $summary = $this->receipt();
        $file = $this->root.'/run/code-editor-result.json';
        $capture = json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR);
        match ($fault) {
            'nonce' => $capture['nonce'] = str_repeat('d', 48),
            'candidate' => $capture['candidate']['commit'] = str_repeat('d', 40),
            'driver' => $capture['driver_sha256'] = str_repeat('0', 64),
            'exit' => File::put($this->root.'/run/code-editor-exit.json', '{"exit":7,"pid":42}'),
            'missing-job' => File::delete($this->root.'/run/code-editor-job.json'),
        };
        File::put($file, json_encode($capture));
        $this->expectException(RuntimeException::class);
        CodeEditorUsage::collect($summary);
    }
}
