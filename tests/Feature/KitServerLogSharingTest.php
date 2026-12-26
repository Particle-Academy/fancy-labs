<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitServerLog;
use App\Lab\KitSite\KitSiteServer;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

/** Real Windows delete-sharing denial; no service, model or package candidate. */
final class KitServerLogSharingTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/kit-log-sharing-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        if ($this->status()->isFailure() || $this->status()->isError()) {
            fwrite(STDERR, 'Retained native log sharing fixture: '.$this->root.PHP_EOL);
        } else {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        }
        parent::tearDown();
    }

    public static function targets(): array
    {
        return [['log'], ['meta']];
    }

    public function test_a_non_sharing_storage_error_is_never_deferred(): void
    {
        $path = $this->root.'/directory';
        File::ensureDirectoryExists($path);
        $log = new KitServerLog($path, 1024);
        $failure = null;
        try {
            $log->flush();
        } catch (Throwable $error) {
            $failure = $error;
        }
        self::assertNotNull($failure, 'A permanent storage failure cannot be treated as transient.');
        self::assertSame(0, $log->snapshot()['meta']['deferred_writes']);
        self::assertSame([], glob($this->root.'/*.tmp') ?: []);
    }

    public function test_publication_restores_the_callers_error_handler(): void
    {
        $sentinel = static fn (): bool => false;
        $probe = static fn (): bool => false;
        set_error_handler($sentinel);
        try {
            $log = new KitServerLog($this->root.'/handler.log', 1024);
            $log->append(Process::OUT, 'observed');
            $log->flush();
            $actual = set_error_handler($probe);
            restore_error_handler();
            self::assertSame($sentinel, $actual, 'The caller must retain its own error policy.');
        } finally {
            // Unwind at most the two publication handlers and our sentinel,
            // so the missing-restore mutation is an assertion failure only.
            for ($i = 0; $i < 3; $i++) {
                $active = set_error_handler($probe);
                restore_error_handler();
                restore_error_handler();
                if ($active === $sentinel) {
                    break;
                }
            }
        }
    }

    #[DataProvider('targets')]
    public function test_a_windows_reader_cannot_abort_live_log_collection_or_leak_retry_files(string $target): void
    {
        [$log, $reader] = $this->held($target);
        $failure = null;
        try {
            for ($i = 0; $i < 5; $i++) {
                $log->append(Process::OUT, 'later-'.$i);
                try {
                    $log->flush();
                } catch (Throwable $error) {
                    $failure = $error;
                    break;
                }
                self::assertLessThanOrEqual(1, count(glob($this->root.'/*.tmp') ?: []), 'A held destination must reuse one staging file.');
            }
        } finally {
            $this->release($reader);
        }
        $log->flush();
        $published = json_decode(File::get($this->root.'/held.log.meta.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($log->snapshot()['meta']['seen_bytes'], $published['seen_bytes'], 'A normal pump must publish the retained dirty data after release.');
        $log->flush(true);
        self::assertNull($failure, 'A native reader must not interrupt the consumer: '.($failure?->getMessage() ?? ''));
        self::assertSame([], glob($this->root.'/*.tmp') ?: [], 'Successful retry must consume its owned temporary files.');
        $snapshot = $log->snapshot();
        foreach (['first', 'later-0', 'later-4'] as $marker) {
            self::assertStringContainsString($marker, File::get($this->root.'/held.log'));
        }
        self::assertTrue($snapshot['meta']['complete']);
        self::assertFalse($snapshot['meta']['write_pending']);
        self::assertGreaterThan(0, $snapshot['meta']['deferred_writes']);
        self::assertSame(0, $snapshot['meta']['consecutive_write_failures']);
    }

    #[DataProvider('targets')]
    public function test_a_final_flush_refuses_loudly_if_the_reader_still_prevents_publication(string $target): void
    {
        [$log, $reader] = $this->held($target);
        $failure = null;
        try {
            $log->append(Process::ERR, 'final error');
            try {
                $log->flush(true);
            } catch (Throwable $error) {
                $failure = $error;
            }
        } finally {
            $this->release($reader);
        }
        $log->flush(true);
        self::assertInstanceOf(RuntimeException::class, $failure);
        self::assertStringContainsString('persist', $failure->getMessage());
        self::assertStringContainsString('final error', File::get($this->root.'/held.log'));
        self::assertSame([], glob($this->root.'/*.tmp') ?: []);
    }

    #[DataProvider('targets')]
    public function test_sharing_denial_fails_loudly_at_the_configured_attempt_bound(string $target): void
    {
        [$log, $reader] = $this->held($target, 2);
        $failure = null;
        $failures = null;
        try {
            $log->append(Process::ERR, 'bounded failure');
            $log->flush();
            try {
                $log->flush();
            } catch (Throwable $error) {
                $failure = $error;
            }
            $failures = $log->snapshot()['meta']['consecutive_write_failures'] ?? null;
        } finally {
            $this->release($reader);
        }
        self::assertInstanceOf(RuntimeException::class, $failure, 'A sharing denial cannot be retried without a bound.');
        self::assertStringContainsString('2 attempts', $failure->getMessage());
        self::assertSame(2, $failures);
        self::assertSame(2, $log->snapshot()['meta']['consecutive_write_failures']);
        self::assertSame(2, $log->snapshot()['meta']['write_attempts']);
        $this->expectException(RuntimeException::class);
        $log->flush(true);
    }

    #[DataProvider('targets')]
    public function test_final_publication_records_its_actual_exception_before_refusing(string $target): void
    {
        [$log, $reader] = $this->held($target);
        config(['lab.kit_site.root' => $this->root]);
        $server = new KitSiteServer($this->root, $this->root);
        (new ReflectionProperty($server, 'ssrLog'))->setValue($server, $log);
        $log->append(Process::ERR, 'final publication failure');
        $failure = null;
        try {
            try {
                $server->stop();
            } catch (Throwable $error) {
                $failure = $error;
            }
        } finally {
            $this->release($reader);
        }
        $log->flush(true);
        self::assertInstanceOf(RuntimeException::class, $failure);
        self::assertFileExists($this->root.'/server-pump-error.json');
        $artifact = json_decode(File::get($this->root.'/server-pump-error.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('final-log-publication', $artifact['phase']);
        self::assertSame($failure::class, $artifact['class']);
        self::assertSame($failure->getMessage(), $artifact['message']);
    }

    #[DataProvider('targets')]
    public function test_a_failed_final_only_write_stays_pending_until_it_is_published(string $target): void
    {
        [$log, $reader] = $this->held($target);
        $failure = null;
        try {
            try {
                $log->flush(true);
            } catch (Throwable $error) {
                $failure = $error;
            }
        } finally {
            $this->release($reader);
        }
        $log->flush(true);
        self::assertInstanceOf(RuntimeException::class, $failure);
        $published = json_decode(File::get($this->root.'/held.log.meta.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($published['complete'], 'A failed final-only write must not be mistaken for an already published snapshot.');
        self::assertFalse($log->snapshot()['meta']['write_pending']);
        self::assertSame([], glob($this->root.'/*.tmp') ?: []);
    }

    #[DataProvider('targets')]
    public function test_exhaustion_cannot_be_bypassed_by_calling_flush_again(string $target): void
    {
        [$log, $reader] = $this->held($target, 1);
        $log->append(Process::OUT, 'exhausted');
        $first = $again = null;
        try {
            try {
                $log->flush();
            } catch (Throwable $error) {
                $first = $error;
            }
        } finally {
            $this->release($reader);
        }
        try {
            $log->flush(true);
        } catch (Throwable $error) {
            $again = $error;
        }
        self::assertInstanceOf(RuntimeException::class, $first);
        self::assertInstanceOf(RuntimeException::class, $again, 'Teardown must not start an extra publication after the attempt bound.');
        self::assertSame(1, $log->snapshot()['meta']['consecutive_write_failures']);
        self::assertTrue($log->snapshot()['meta']['write_pending']);
    }

    /** @return array{KitServerLog,Process} */
    private function held(string $target, int $attempts = 8): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Windows delete-sharing semantics; the native control runs on Windows.');
        }
        $timeoutMs = filter_var(getenv('FLABS_TEST_KIT_READER_TIMEOUT_MS') ?: 10000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($timeoutMs === false) {
            throw new RuntimeException('FLABS_TEST_KIT_READER_TIMEOUT_MS must be positive.');
        }
        $log = new KitServerLog($this->root.'/held.log', 4096, $attempts);
        $log->append(Process::OUT, 'first');
        $log->flush();
        $python = (new ExecutableFinder)->find(getenv('FLABS_TEST_WINDOWS_PYTHON') ?: 'python');
        if ($python === null) {
            self::markTestSkipped('Windows native reader needs stdlib Python; set FLABS_TEST_WINDOWS_PYTHON.');
        }
        $reader = new Process([$python, '-I', '-S', '-B', base_path('tests/Fixtures/kit-log-reader.py'), $this->root, $target, (string) $timeoutMs],
            base_path(), KitProcessEnv::make($this->root.'/unused.sqlite'), null, $timeoutMs / 1000);
        try {
            $reader->start();
            $end = microtime(true) + $timeoutMs / 1000;
            while (! is_file($this->root.'/reader-ready') && $reader->isRunning() && microtime(true) < $end) {
                usleep(10000);
            }
            self::assertFileExists($this->root.'/reader-ready', $reader->getOutput().$reader->getErrorOutput());
        } catch (Throwable $error) {
            $this->release($reader);
            throw $error;
        }

        return [$log, $reader];
    }

    private function release(Process $reader): void
    {
        File::put($this->root.'/reader-release', 'released');
        try {
            if ($reader->isStarted()) {
                $reader->wait();
                self::assertSame(0, $reader->getExitCode(), $reader->getOutput().$reader->getErrorOutput());
            }
        } finally {
            $reader->stop(0);
        }
    }
}
