<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Terminal\TerminalRunner;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\TerminalTestProject;
use Tests\TestCase;

final class TerminalCaptureTest extends TestCase
{
    private string $root;

    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/terminal-capture-'.bin2hex(random_bytes(6)));
        $this->fixture = TerminalTestProject::make($this->root);
    }

    protected function tearDown(): void
    {
        $this->assertTrue(str_starts_with(realpath($this->root), realpath(storage_path('framework/testing')).DIRECTORY_SEPARATOR));
        $this->assertFalse(is_link($this->root));
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_native_exit_is_preserved_even_when_the_child_writes_plausible_json(): void
    {
        $runner = $this->runner('{"schema":"terminal-consumer-v1","failures":[]}', 7);
        $dir = $this->root.'/kit/runs/lane-99';
        $result = $runner->capture($this->fixture, $dir);
        $this->assertSame(7, $result['exit']);
        $this->assertSame([], $result['report']['failures']);
        $job = json_decode(File::get($dir.'/terminal-job.json'), true);
        $this->assertSame('pty', $job['focus']);
        $this->assertStringStartsWith($this->fixture['dir'], $runner->command[1]);
        $this->assertSame(realpath($dir.'/coverage'), realpath($runner->environment['NODE_V8_COVERAGE']));
        $this->assertFileExists($dir.'/.terminal-run.json');
        $this->assertStringContainsString('exit 7', File::get($dir.'/terminal-driver.log'));
    }

    public function test_existing_run_evidence_is_preserved_before_a_process_is_made(): void
    {
        $runner = $this->runner('{}', 0);
        $dir = $this->root.'/kit/runs/lane-100';
        File::ensureDirectoryExists($dir);
        File::put($dir.'/keep.log', 'keep exact evidence');
        try {
            $runner->capture($this->fixture, $dir);
            $this->fail('Existing terminal evidence was overwritten.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('preserved', $error->getMessage());
        }
        $this->assertSame([], $runner->command);
        $this->assertSame('keep exact evidence', File::get($dir.'/keep.log'));
    }

    public function test_output_exceeding_the_configured_bound_fails_and_keeps_its_receipt(): void
    {
        config(['lab.terminal.max_receipt_bytes' => 8]);
        $result = $this->runner(str_repeat('x', 9), 0)->capture($this->fixture, $this->root.'/kit/runs/lane-101');
        $this->assertSame(-1, $result['exit']);
        $this->assertSame([], $result['report']);
        $this->assertStringContainsString('bound', File::get($this->root.'/kit/runs/lane-101/terminal-driver.log'));
    }

    private function runner(string $output, int $exit): TerminalRunner
    {
        return new class($output, $exit) extends TerminalRunner
        {
            public array $command = [];

            public array $environment = [];

            public function __construct(private readonly string $output, private readonly int $exit)
            {
                parent::__construct();
            }

            protected function process(array $command, string $cwd, array $environment, float $timeout): Process
            {
                $this->command = $command;
                $this->environment = $environment;

                return new class($this->output, $this->exit) extends Process
                {
                    public function __construct(private readonly string $output, private readonly int $exit)
                    {
                        parent::__construct([PHP_BINARY]);
                    }

                    public function run(?callable $callback = null, array $env = []): int
                    {
                        $callback(self::OUT, $this->output);

                        return $this->exit;
                    }

                    public function getExitCode(): ?int
                    {
                        return $this->exit;
                    }

                    public function isRunning(): bool
                    {
                        return false;
                    }
                };
            }
        };
    }
}
