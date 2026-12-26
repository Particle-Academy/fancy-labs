<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Gc\SafePaths;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\PythonSourceFixture;
use Tests\TestCase;

final class PythonCandidateTransactionTest extends TestCase
{
    private string $root;

    private bool $preservedBeforePip = false;

    private bool $preparedBeforePip = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/python-transaction-367-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/lanes/python');
        File::ensureDirectoryExists($this->root.'/venv/Lib/site-packages');
        File::ensureDirectoryExists($this->root.'/venv/Scripts');
        File::put($this->root.'/venv/Scripts/python.exe', 'Never executed: process facade fixture.');
        File::put($this->root.'/venv/Lib/site-packages/prior.py', "VALUE = 'prior'\n");
        File::put($this->root.'/lanes/python/requirements.txt', "fancy-flow==0.29.0\n");
        File::put($this->root.'/state.json', '{ "fancy-flow-py": {"ecosystem":"pypi","name":"fancy-flow","commit":"'.str_repeat('b', 40).'","original":"==0.29.0"} }'."\n");
        config(['lab.lanes.python_venv' => $this->root.'/venv', 'lab.certify.candidates' => $this->root.'/state.json']);
    }

    protected function tearDown(): void
    {
        $deleted = (new SafePaths(dirname($this->root)))->delete($this->root);
        self::assertTrue($deleted['ok'], $deleted['error'] ?? 'Owned fixture cleanup failed.');
        parent::tearDown();
    }

    private function fake(string $failure): void
    {
        $prepared = false;
        Process::fake(function (PendingProcess $process) use ($failure, &$prepared) {
            $command = (array) $process->command;
            if (($response = PythonSourceFixture::response($process)) !== null) {
                $this->assertContains('-I', $command);
                $this->assertContains('-S', $command);
                $this->assertContains('-B', $command);
                if (in_array('prepare', $command, true)) {
                    $prepared = true;
                }

                return $failure === 'verification' && in_array('verify', $command, true)
                    ? Process::result('', 'controlled source failure', 1) : $response;
            }
            if (in_array('pip', $command, true)) {
                $this->preparedBeforePip = $prepared;
                $this->assertContains('--no-deps', $command);
                $this->assertContains('--no-cache-dir', $command);
                $this->assertSame('315532800', $process->environment['SOURCE_DATE_EPOCH'] ?? null);
                $this->preservedBeforePip = is_file($this->root.'/storage/app/python-candidate-history/pending.json');
                File::delete($this->root.'/venv/Lib/site-packages/prior.py');
                File::put($this->root.'/venv/Lib/site-packages/selected.py', 'partially installed');

                return Process::result('', $failure === 'pip' ? 'controlled pip failure' : '', $failure === 'pip' ? 1 : 0);
            }
            if (in_array('-c', $command, true)) {
                return Process::result(json_encode(['commit' => str_repeat($failure === 'readback' ? 'c' : 'a', 40)]));
            }

            return Process::result();
        });
    }

    #[DataProvider('failures')]
    public function test_failed_install_restores_exact_environment_and_registry(string $failure): void
    {
        $registry = File::get($this->root.'/state.json');
        $this->fake($failure);
        try {
            (new CandidateInstaller($this->root))->install('fancy-flow-py', str_repeat('a', 40));
            $this->fail('A failed install must refuse.');
        } catch (RuntimeException $error) {
            $this->assertNotSame('', $error->getMessage());
        }
        $this->assertFileExists($this->root.'/venv/Lib/site-packages/prior.py', 'Refused pip must recover the old installed tree.');
        $this->assertSame("VALUE = 'prior'\n", File::get($this->root.'/venv/Lib/site-packages/prior.py'));
        $this->assertFileDoesNotExist($this->root.'/venv/Lib/site-packages/selected.py');
        $this->assertSame($registry, File::get($this->root.'/state.json'));
        $this->assertTrue($this->preservedBeforePip);
        $this->assertTrue($this->preparedBeforePip);
        $this->assertFileDoesNotExist($this->root.'/storage/app/python-candidate-history/pending.json');
    }

    public static function failures(): array
    {
        return [['pip'], ['verification'], ['readback']];
    }

    public function test_success_restores_the_previous_candidate_without_reinstalling(): void
    {
        $registry = File::get($this->root.'/state.json');
        $this->fake('none');
        $installer = new CandidateInstaller($this->root);
        $installer->install('fancy-flow-py', str_repeat('a', 40));
        $this->assertSame('python-snapshot', $installer->state()['fancy-flow-py']['restore']['kind'] ?? null);
        Process::fake(fn () => throw new RuntimeException('Exact restore must not invoke any resolver.'));
        $installer->restore('fancy-flow-py');
        $this->assertSame($registry, File::get($this->root.'/state.json'));
        $this->assertSame("VALUE = 'prior'\n", File::get($this->root.'/venv/Lib/site-packages/prior.py'));
    }

    public function test_unfinished_python_recovery_blocks_other_candidate_operations(): void
    {
        // A complete Composer baseline proves the Python journal, rather than
        // an unrelated missing file, is what blocks this other ecosystem.
        File::ensureDirectoryExists($this->root.'/vendor/composer');
        File::put($this->root.'/composer.json', json_encode(['require' => ['particle-academy/holy-sheet' => '>=2.1 <3.0']]));
        File::put($this->root.'/composer.lock', '{"packages":[]}');
        File::put($this->root.'/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'particle-academy/holy-sheet', 'version' => 'v2.10.1', 'source' => ['reference' => str_repeat('c', 40)]],
        ]]));
        File::ensureDirectoryExists($this->root.'/storage/app/python-candidate-history');
        File::put($this->root.'/storage/app/python-candidate-history/pending.json', '{"preserved":true}');
        $registry = File::get($this->root.'/state.json');
        Process::fake(fn () => throw new RuntimeException('No package process may run while recovery is held.'));
        try {
            (new CandidateInstaller($this->root))->install('holy-sheet', str_repeat('a', 40));
            $this->fail('Pending recovery must block every ecosystem.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('unfinished Python transaction', $error->getMessage());
        }
        $this->assertSame($registry, File::get($this->root.'/state.json'));
        unlink($this->root.'/storage/app/python-candidate-history/pending.json');
        $caught = null;
        try {
            (new CandidateInstaller($this->root))->install('holy-sheet', str_repeat('a', 40));
        } catch (RuntimeException $error) {
            $caught = $error;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertStringContainsString('No package process may run', $caught->getMessage(), 'The same complete fixture must otherwise reach the package process.');
        $this->assertSame($registry, File::get($this->root.'/state.json'));
    }
}
