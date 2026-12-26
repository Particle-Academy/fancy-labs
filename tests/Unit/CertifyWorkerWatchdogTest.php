<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\Support\CertifyWorkerWatchdog;

final class CertifyWorkerWatchdogTest extends TestCase
{
    private float $now = 0.0;

    private int $sequence = 0;

    private const NONCE = '0123456789abcdef0123456789abcdef';

    private function watchdog(bool $pause = false): CertifyWorkerWatchdog
    {
        return new CertifyWorkerWatchdog('2.11.1', self::NONCE, fn (): float => $this->now, $pause);
    }

    private function send(CertifyWorkerWatchdog $watchdog, string $event, float $at, array $data = []): void
    {
        $this->now = $at;
        $watchdog->ingest(['nonce' => self::NONCE, 'worker' => '2.11.1', 'sequence' => ++$this->sequence, 'at' => $at, 'event' => $event, 'data' => $data]);
    }

    private function acquire(CertifyWorkerWatchdog $watchdog): void
    {
        $this->send($watchdog, 'ready', 1.0, ['pid' => 123]);
        $this->send($watchdog, 'lock-request', 3.3);
        $this->send($watchdog, 'lock-contended', 3.3);
        $this->send($watchdog, 'lock-acquired', 18.5);
    }

    public function test_exact_run_nine_shape_is_rejected_by_the_old_real_process_deadline(): void
    {
        // Exercise Symfony's actual old deadline logic without a31.85s sleep.
        $legacy = new Process([PHP_BINARY, '-r', 'usleep(5000000);'], timeout: 30);
        $legacy->start();
        try {
            (new ReflectionProperty(Process::class, 'starttime'))->setValue($legacy, microtime(true) - (3.3 + 15.2 + 13.35));
            try {
                $legacy->checkTimeout();
                self::fail('The original encompassing30s guard must reject this captured shape.');
            } catch (ProcessTimedOutException $exception) {
                self::assertTrue($exception->isGeneralTimeout());
                self::assertFalse($legacy->isRunning());
            }
        } finally {
            $legacy->stop(0);
        }
    }

    public function test_exact_run_nine_shape_allows_thirteen_point_three_five_seconds_of_own_work(): void
    {
        $watchdog = $this->watchdog();
        $this->acquire($watchdog);
        $this->send($watchdog, 'git-start', 19.0, ['operation' => 'push']);
        $this->send($watchdog, 'git-finish', 22.0, ['operation' => 'push', 'code' => 0]);
        $this->send($watchdog, 'lock-released', 31.85);
        $this->send($watchdog, 'command-exit', 31.85, ['code' => 0]);
        $watchdog->finish(0);
        self::assertEqualsWithDelta(13.35, $watchdog->snapshot()['own_work_seconds'], 0.00001);
        self::assertSame('completed', $watchdog->snapshot()['phase']);
    }

    public function test_own_work_above_thirty_seconds_still_refuses_after_a_legitimate_wait(): void
    {
        $watchdog = $this->watchdog();
        $this->acquire($watchdog);
        $this->now = 48.501;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('own-work');
        $watchdog->assertWithinBudget();
    }

    public function test_deliberate_staged_hold_is_excluded_but_never_unbounded(): void
    {
        $watchdog = $this->watchdog(true);
        $this->acquire($watchdog);
        $this->send($watchdog, 'paused', 20.0);
        $this->now = 30.0;
        $watchdog->assertWithinBudget();
        $watchdog->releaseHold();
        $this->send($watchdog, 'resumed', 30.1);
        $this->send($watchdog, 'lock-released', 40.0);
        $this->send($watchdog, 'command-exit', 40.0, ['code' => 0]);
        $watchdog->finish(0);
        self::assertEqualsWithDelta(11.5, $watchdog->snapshot()['own_work_seconds'], 0.00001);
    }

    public function test_boot_and_staging_have_separate_ten_second_guards(): void
    {
        $watchdog = $this->watchdog(true);
        $this->send($watchdog, 'ready', 9.0, ['pid' => 123]);
        $this->send($watchdog, 'lock-request', 9.1);
        $this->send($watchdog, 'lock-acquired', 9.1);
        $this->send($watchdog, 'paused', 13.1);
        self::assertSame('paused', $watchdog->snapshot()['phase']);
        self::assertEqualsWithDelta(4.0, $watchdog->snapshot()['own_work_seconds'], 0.00001);
    }

    public static function stalledPhases(): array
    {
        return ['readiness' => [[], 10.001, 'readiness'], 'preparation' => [[['ready', 1.0, ['pid' => 123]]], 11.001, 'preparation'], 'lock-wait' => [[['ready', 1.0, ['pid' => 123]], ['lock-request', 2.0]], 32.001, 'lock-wait'], 'initial-staging' => [[['ready', 1.0, ['pid' => 123]], ['lock-request', 2.0], ['lock-acquired', 2.0]], 12.001, 'staging'], 'fixture-hold' => [[['ready', 1.0, ['pid' => 123]], ['lock-request', 2.0], ['lock-acquired', 2.0], ['paused', 3.0]], 18.001, 'fixture-hold']];
    }

    #[DataProvider('stalledPhases')]
    public function test_stalled_phase_is_named_and_refused(array $events, float $late, string $phase): void
    {
        $watchdog = $this->watchdog(true);
        foreach ($events as $record) {
            $this->send($watchdog, $record[0], $record[1], $record[2] ?? []);
        }
        $this->now = $late;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($phase);
        $watchdog->assertWithinBudget();
    }

    public static function invalidMessages(): array
    {
        return ['wrong nonce' => [['nonce' => str_repeat('f', 32)]], 'wrong worker' => [['worker' => '2.11.0']], 'missing event' => [['event' => null]], 'wrong sequence' => [['sequence' => 2]], 'unknown event' => [['event' => 'heartbeat']], 'future timestamp' => [['at' => 1.0]], 'extra secret field' => [['secret' => 'never accept complete config']]];
    }

    #[DataProvider('invalidMessages')]
    public function test_untrusted_or_out_of_order_protocol_cannot_reset_deadlines(array $changes): void
    {
        $watchdog = $this->watchdog();
        $record = ['nonce' => self::NONCE, 'worker' => '2.11.1', 'sequence' => 1, 'at' => 0.0, 'event' => 'ready', 'data' => ['pid' => 123]];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protocol');
        $watchdog->ingest(array_replace($record, $changes));
    }

    public function test_duplicate_progress_and_reordered_acquisition_refuse(): void
    {
        $watchdog = $this->watchdog();
        $this->send($watchdog, 'ready', 1.0, ['pid' => 123]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protocol');
        $this->send($watchdog, 'lock-acquired', 2.0);
    }

    public function test_git_progress_cannot_refresh_the_cumulative_own_work_clock(): void
    {
        $watchdog = $this->watchdog();
        $this->acquire($watchdog);
        $this->send($watchdog, 'git-start', 45.0, ['operation' => 'fetch']);
        $this->send($watchdog, 'git-finish', 48.0, ['operation' => 'fetch', 'code' => 0]);
        $this->now = 48.501;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('own-work');
        $watchdog->assertWithinBudget();
    }

    public function test_early_exit_or_missing_readback_cannot_be_success(): void
    {
        $watchdog = $this->watchdog();
        $this->acquire($watchdog);
        $this->now = 19.0;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('complete');
        $watchdog->finish(0);
    }

    public function test_replayed_message_sequence_refuses(): void
    {
        $watchdog = $this->watchdog();
        $this->send($watchdog, 'ready', 1.0, ['pid' => 123]);
        $this->now = 2.0;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protocol');
        $watchdog->ingest(['nonce' => self::NONCE, 'worker' => '2.11.1', 'sequence' => 1, 'at' => 2.0, 'event' => 'ready', 'data' => ['pid' => 123]]);
    }

    public function test_git_finish_without_an_actual_start_refuses(): void
    {
        $watchdog = $this->watchdog();
        $this->acquire($watchdog);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protocol');
        $this->send($watchdog, 'git-finish', 19.0, ['operation' => 'push', 'code' => 0]);
    }

    public function test_git_finish_cannot_name_another_operation(): void
    {
        $watchdog = $this->watchdog();
        $this->acquire($watchdog);
        $this->send($watchdog, 'git-start', 19.0, ['operation' => 'fetch']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protocol');
        $this->send($watchdog, 'git-finish', 20.0, ['operation' => 'push', 'code' => 0]);
    }

    public function test_messages_after_command_exit_cannot_change_the_completion_proof(): void
    {
        $watchdog = $this->watchdog();
        $this->acquire($watchdog);
        $this->send($watchdog, 'lock-released', 20.0);
        $this->send($watchdog, 'command-exit', 20.0, ['code' => 0]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protocol');
        $this->send($watchdog, 'git-start', 21.0, ['operation' => 'fetch']);
    }

    public function test_staged_worker_cannot_complete_without_ever_reaching_its_barrier(): void
    {
        $watchdog = $this->watchdog(true);
        $this->acquire($watchdog);
        $this->send($watchdog, 'lock-released', 20.0);
        $this->send($watchdog, 'command-exit', 20.0, ['code' => 0]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('complete');
        $watchdog->finish(0);
    }

    public function test_staged_worker_cannot_release_without_acknowledging_parent_resume(): void
    {
        $watchdog = $this->watchdog(true);
        $this->acquire($watchdog);
        $this->send($watchdog, 'paused', 20.0);
        $this->now = 21.0;
        $watchdog->releaseHold();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('protocol');
        $this->send($watchdog, 'lock-released', 22.0);
    }
}
