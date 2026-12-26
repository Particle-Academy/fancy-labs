<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitServerLog;
use App\Lab\KitSite\KitSiteServer;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

final class KitServerStartupErrorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/kit-startup-error-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab.kit_site.root' => $this->root, 'lab.kit_site.server_log_max_bytes' => 4096]);
    }

    protected function tearDown(): void
    {
        if (! $this->status()->isFailure() && ! $this->status()->isError()) {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        }
        parent::tearDown();
    }

    public function test_startup_failure_names_the_saved_log_and_uses_the_configured_unicode_tail(): void
    {
        config(['lab.kit_site.server_error_tail_chars' => 64]);
        $server = new KitSiteServer($this->root, $this->root);
        $process = new Process([PHP_BINARY, '-r', 'exit(0);']); // Never started: no process or port is needed.
        $log = new KitServerLog($this->root.'/ssr-server.log', 4096);
        $log->append(Process::ERR, 'FIRST_NATIVE_ERROR'.str_repeat('🙂 noisy ', 12000).'FINAL_NATIVE_ERROR');
        (new ReflectionProperty($server, 'ssr'))->setValue($server, $process);
        (new ReflectionProperty($server, 'ssrLog'))->setValue($server, $log);
        $failure = null;
        try {
            (new ReflectionMethod($server, 'waitFor'))->invoke($server, 'http://127.0.0.1:1/unused', $process, 'the SSR server');
        } catch (Throwable $error) {
            $failure = $error;
        }
        self::assertInstanceOf(RuntimeException::class, $failure);
        self::assertStringContainsString('ssr-server.log', $failure->getMessage());
        self::assertStringContainsString('FINAL_NATIVE_ERROR', $failure->getMessage());
        self::assertLessThanOrEqual(64 + 120, mb_strlen($failure->getMessage(), 'UTF-8'), 'The error column must not contain the full snapshot.');
        self::assertTrue(mb_check_encoding($failure->getMessage(), 'UTF-8'));
        self::assertFileExists($this->root.'/ssr-server.log');
        self::assertStringContainsString('FIRST_NATIVE_ERROR', File::get($this->root.'/ssr-server.log'));
        self::assertStringContainsString('FINAL_NATIVE_ERROR', File::get($this->root.'/ssr-server.log'));
    }

    public function test_the_error_tail_limit_must_be_positive(): void
    {
        config(['lab.kit_site.server_error_tail_chars' => 0]);
        $this->expectException(InvalidArgumentException::class);
        new KitSiteServer($this->root, $this->root);
    }
}
