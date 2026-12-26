<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class KitConsumerDeadlineTest extends TestCase
{
    public static function deadlineModes(): array
    {
        return [['total', 500_000], ['idle', 100_000], ['overrun', 10_000]];
    }

    #[DataProvider('deadlineModes')]
    public function test_configured_deadlines_bound_the_native_wait_and_survive_a_scheduling_overrun(string $mode, int $maxMicros): void
    {
        $process = new Process([PHP_BINARY, base_path('tests/Fixtures/kit-consumer-deadline.php'), $mode], base_path(), null, null, 10);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($mode, $result['mode']);
        self::assertTrue($result['fixture_only']);
        self::assertFalse($result['running']);
        self::assertTrue($result['timed_out'], 'An already expired budget must survive refreshing an exited child.');
        self::assertSame($mode === 'idle', $result['idle_timeout']);
        self::assertNotEmpty($result['requested_micros'], 'The native wait observation must actually execute.');
        foreach ($result['requested_micros'] as $micros) {
            self::assertLessThanOrEqual($maxMicros, $micros, 'Measure the requested OS wait, independent of host scheduling speed.');
        }
    }
}
