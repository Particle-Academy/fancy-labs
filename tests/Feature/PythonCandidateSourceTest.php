<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\PythonCandidateGit;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Lanes\ProcessDocRuntime;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PythonCandidateSourceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = SafePaths::norm(storage_path('framework/testing/source-protocol-367-'.bin2hex(random_bytes(6))));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            $removed = (new SafePaths(dirname($this->root)))->delete($this->root);
            $this->assertTrue($removed['ok'], $removed['error'] ?? 'Owned proof cleanup failed.');
        }
        parent::tearDown();
    }

    public function test_native_source_and_launcher_boundaries(): void
    {
        $process = new Process([(string) config('lab.lanes.python'), '-I', '-S', '-B', base_path('tests/python/test_candidate_source_367.py')],
            base_path(), KitProcessEnv::make(':memory:'), null, (float) config('lab.testing.python_source_timeout', 120));
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('Ran 12 tests', $process->getErrorOutput());
    }

    private function plan(): array
    {
        return PythonCandidateGit::prepare($this->root, 'not-executed', 'environment', 'review-package', 'review-package', str_repeat('a', 40),
            fn () => json_encode(['schema' => 'flabs.python-source-plan.v2', 'repo' => 'review-package', 'name' => 'review-package',
                'commit' => str_repeat('a', 40), 'tree' => ['fixture.py' => str_repeat('a', 40)], 'launchers' => [], 'source_date_epoch' => '315532800']));
    }

    public function test_changed_frozen_expectations_refuse_without_running_a_verifier(): void
    {
        $plan = $this->plan();
        File::append($plan['path'], ' ');
        $called = false;
        $caught = null;
        try {
            PythonCandidateGit::verify($plan, 'not-executed', 'environment', 'review-package', 'review-package', str_repeat('a', 40), function () use (&$called) {
                $called = true;

                return '{}';
            });
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertStringContainsString('changed during installation', $caught->getMessage());
        $this->assertFalse($called);
    }

    public function test_a_wrong_report_commit_cannot_pass_the_php_boundary(): void
    {
        $plan = $this->plan();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not prove');
        PythonCandidateGit::verify($plan, 'not-executed', 'environment', 'review-package', 'review-package', str_repeat('a', 40),
            fn () => json_encode(['schema' => 'flabs.python-source.v2', 'repo' => 'review-package', 'name' => 'review-package',
                'commit' => str_repeat('b', 40), 'files' => [['installed' => 'fixture.py']], 'launchers' => [], 'bytecode_files' => 0]));
    }

    public function test_existing_evidence_is_not_reused_or_removed(): void
    {
        File::ensureDirectoryExists($this->root);
        File::put($this->root.'/sentinel', 'Prior evidence');
        $called = false;
        $caught = null;
        try {
            PythonCandidateGit::prepare($this->root, 'not-executed', 'environment', 'review-package', 'review-package', str_repeat('a', 40), function () use (&$called) {
                $called = true;

                return '{}';
            });
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertFalse($called);
        $this->assertSame('Prior evidence', File::get($this->root.'/sentinel'));
    }

    public function test_a_failed_child_cleans_only_its_new_partial_bare_clone(): void
    {
        $caught = null;
        try {
            PythonCandidateGit::prepare($this->root, 'not-executed', 'environment', 'review-package', 'review-package', str_repeat('a', 40), function () {
                File::ensureDirectoryExists($this->root.'/source.git/objects');
                File::put($this->root.'/source.git/objects/partial', 'Partial child output');
                chmod($this->root.'/source.git/objects/partial', 0444);
                throw new RuntimeException('Controlled child failure');
            });
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Controlled child failure', $caught->getMessage());
        $this->assertDirectoryDoesNotExist($this->root.'/source.git');
    }

    public function test_the_product_metadata_readback_does_not_initialise_candidate_pth_files(): void
    {
        File::ensureDirectoryExists($this->root);
        $venv = $this->root.'/venv';
        $create = new Process([(string) config('lab.lanes.python'), '-I', '-B', '-m', 'venv', '--without-pip', $venv],
            $this->root, KitProcessEnv::make(':memory:'), null, (float) config('lab.testing.python_source_timeout', 120));
        $create->run();
        $this->assertSame(0, $create->getExitCode(), $create->getErrorOutput());
        $sites = array_merge(glob($venv.'/Lib/site-packages') ?: [], glob($venv.'/lib/python*/site-packages') ?: []);
        $this->assertCount(1, $sites);
        $site = $sites[0];
        $metadata = $site.'/review_package-1.0.dist-info';
        File::ensureDirectoryExists($metadata);
        File::put($metadata.'/METADATA', "Name: review-package\nVersion: 1.0\n");
        File::put($metadata.'/direct_url.json', json_encode(['vcs_info' => ['commit_id' => str_repeat('a', 40)]]));
        $canary = $this->root.'/must-not-exist';
        File::put($site.'/candidate.pth', 'import pathlib; pathlib.Path('.json_encode($canary, JSON_UNESCAPED_SLASHES).').touch()'."\n");
        $command = PythonCandidateGit::readbackCommand(ProcessDocRuntime::venvPython($venv), $venv, 'review-package');
        $process = new Process($command,
            $this->root, KitProcessEnv::make(':memory:'), null, (float) config('lab.testing.python_control_timeout', 30));
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame(['commit' => str_repeat('a', 40), 'version' => '1.0'], json_decode($process->getOutput(), true));
        $this->assertFileDoesNotExist($canary);
        // The fixture must demonstrably trip if site initialisation is enabled.
        $unsafe = new Process(array_values(array_filter($command, static fn (string $part): bool => $part !== '-S')),
            $this->root, KitProcessEnv::make(':memory:'), null, (float) config('lab.testing.python_control_timeout', 30));
        $unsafe->run();
        $this->assertSame(0, $unsafe->getExitCode(), $unsafe->getErrorOutput());
        $this->assertFileExists($canary, 'A negative canary alone is not proof; this same fixture must fire with site enabled.');
    }
}
