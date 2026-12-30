<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class CertifyWorkerInventoryTest extends TestCase
{
    private ?string $root = null;

    private ?Process $child = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('The bounded CIM process inventory is Windows-only.');
        }
        $this->root = storage_path('framework/testing/certify-cleanup-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
        File::put($this->root.'/sentinel', 'retain until descendants are proved gone');
    }

    protected function tearDown(): void
    {
        $this->child?->stop();
        if ($this->root !== null) {
            if ($this->status()->isFailure() || $this->status()->isError()) {
                fwrite(STDERR, 'Retained inventory fixture: '.$this->root.PHP_EOL);
            } else {
                $root = realpath($this->root);
                $testing = realpath(storage_path('framework/testing'));
                if ($root !== false && $testing !== false
                    && str_starts_with(str_replace('\\', '/', $root), str_replace('\\', '/', $testing).'/certify-cleanup-')) {
                    File::deleteDirectory($root);
                }
            }
        }
        parent::tearDown();
    }

    public function test_an_inventory_slower_than_one_second_can_complete_within_the_cleanup_budget(): void
    {
        $process = $this->reaper(<<<'PS'
function Get-CimInstance {
 param([string]$ClassName, [uint32]$OperationTimeoutSec)
 # Model a slow provider while still reading the real process inventory.
 if ($OperationTimeoutSec -lt 2) { throw 'The inventory requires more than one second.' }
 Start-Sleep -Milliseconds 1200
 CimCmdlets\Get-CimInstance -ClassName $ClassName -OperationTimeoutSec $OperationTimeoutSec
}
PS);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $report = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['safe_to_delete']);
        $this->assertSame([], $report['remaining']);
        $this->assertFileExists($this->root.'/sentinel');
    }

    public function test_a_real_descendant_that_survives_stopping_never_authorizes_deletion(): void
    {
        File::put($this->root.'/sleeper.php', '<?php sleep(30);');
        $this->child = new Process([PHP_BINARY, $this->root.'/sleeper.php'], $this->root, timeout: 35);
        $this->child->start();
        $id = $this->child->getPid();
        $this->assertNotNull($id);
        $this->assertTrue($this->child->isRunning());
        // Only this child PowerShell process ignores the signal. The real PHP
        // descendant stays alive, and the test's finally/teardown stops its PID.
        $process = $this->reaper(<<<'PS'
function Stop-Process { param([int]$Id, [switch]$Force, [string]$ErrorAction) }
PS);
        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $report = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['safe_to_delete']);
        $this->assertContains($id, $report['remaining']);
        $this->assertContains($id, array_column($report['seen'], 'pid'));
        $this->assertTrue($this->child->isRunning());
        $this->assertFileExists($this->root.'/sentinel');
    }

    public function test_an_incomplete_inventory_is_a_hard_failure(): void
    {
        $process = $this->reaper(<<<'PS'
function Get-CimInstance { throw 'The process inventory failed.' }
PS);
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('The process inventory failed.', $process->getErrorOutput());
        $this->assertStringNotContainsString('"safe_to_delete":true', $process->getOutput());
        $this->assertFileExists($this->root.'/sentinel');
    }

    public function test_a_query_error_after_a_real_survivor_keeps_the_refusal_report(): void
    {
        File::put($this->root.'/sleeper.php', '<?php sleep(30);');
        $this->child = new Process([PHP_BINARY, $this->root.'/sleeper.php'], $this->root, timeout: 35);
        $this->child->start();
        $id = $this->child->getPid();
        $this->assertNotNull($id);
        $this->assertTrue($this->child->isRunning());
        $process = $this->reaper(<<<'PS'
function Stop-Process { param([int]$Id, [switch]$Force, [string]$ErrorAction) }
$script:inventories = 0
function Get-CimInstance {
 param([string]$ClassName, [uint32]$OperationTimeoutSec)
 $script:inventories++
 if ($script:inventories -gt 1) { throw 'The follow-up inventory timed out.' }
 CimCmdlets\Get-CimInstance -ClassName $ClassName -OperationTimeoutSec $OperationTimeoutSec
}
PS);
        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $report = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['safe_to_delete']);
        $this->assertContains($id, $report['remaining']);
        $this->assertContains($id, array_column($report['seen'], 'pid'));
        $this->assertStringContainsString('The follow-up inventory timed out.', $process->getErrorOutput());
        $this->assertTrue($this->child->isRunning());
        $this->assertFileExists($this->root.'/sentinel');
    }

    public function test_a_second_empty_inventory_returned_after_the_deadline_never_authorizes_deletion(): void
    {
        $process = $this->reaper(<<<'PS'
$script:inventories = 0
function Get-CimInstance {
 param([string]$ClassName, [uint32]$OperationTimeoutSec)
 $script:inventories++
 if ($script:inventories -eq 2) {
  # A deliberately non-cooperative provider ignores its requested timeout.
  # The first empty snapshot was timely; this second result arrives too late.
  Start-Sleep -Milliseconds 11000
 }
}
PS, timeout: 20);
        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        $report = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['safe_to_delete']);
        $this->assertSame([], $report['seen']);
        $this->assertSame([], $report['remaining']);
        $this->assertFileExists($this->root.'/sentinel');
    }

    private function reaper(string $shim, float $timeout = 13): Process
    {
        File::put($this->root.'/inventory.ps1', <<<'PS'
param([string]$Reaper, [string]$Root, [int]$PestParent)
PS
            .PHP_EOL.$shim.PHP_EOL.'. $Reaper -Root $Root -PestParent $PestParent -Wrappers ""'.PHP_EOL.'exit $LASTEXITCODE'.PHP_EOL);
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-WindowStyle', 'Hidden',
            '-ExecutionPolicy', 'Bypass', '-File', $this->root.'/inventory.ps1',
            '-Reaper', base_path('tests/Support/reap-certify-workers.ps1'),
            '-Root', $this->root, '-PestParent', (string) getmypid()], base_path(), timeout: $timeout);
        // The production caller retains its own unchanged ten-second outer
        // timeout. This direct script monitor also reads the refusal JSON even
        // when a deliberately non-cooperative provider returns after that limit.
        $process->run();
        File::put($this->root.'/reaper.stdout', $process->getOutput());
        File::put($this->root.'/reaper.stderr', $process->getErrorOutput());

        return $process;
    }
}
