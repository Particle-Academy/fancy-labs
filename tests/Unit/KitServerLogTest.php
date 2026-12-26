<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\KitSite\KitServerLog;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class KitServerLogTest extends TestCase
{
    public function test_untruncated_utf8_survives_a_head_tail_storage_boundary(): void
    {
        $log = new KitServerLog('unused', 512);
        $message = str_repeat('a', 63).'🧪'.str_repeat('b', 7);
        foreach (str_split($message, 5) as $chunk) {
            $log->append(Process::OUT, $chunk);
        }
        $snapshot = $log->snapshot();
        self::assertStringContainsString($message, $snapshot['text']);
        self::assertSame(strlen($message), $snapshot['meta']['seen_bytes']);
        self::assertSame(0, $snapshot['meta']['omitted_bytes']);
        self::assertSame(0, $snapshot['meta']['encoding_repaired_parts']);
        self::assertFalse($snapshot['meta']['truncated']);
    }

    public function test_both_native_streams_keep_their_first_and_last_errors_with_bounded_storage(): void
    {
        $log = new KitServerLog('unused', 1024);
        foreach ([Process::OUT, Process::ERR] as $stream) {
            $log->append($stream, $stream.'-first:'.str_repeat('x', 1024 * 1024).$stream.'-last');
        }
        $snapshot = $log->snapshot();
        self::assertLessThan(2048, strlen(serialize($log)), 'The sink itself must not retain the complete megabyte chunks.');
        foreach (['out-first:', 'out-last', 'err-first:', 'err-last'] as $marker) {
            self::assertStringContainsString($marker, $snapshot['text']);
        }
        self::assertLessThanOrEqual(1024, strlen($snapshot['text']));
        self::assertTrue($snapshot['meta']['truncated']);
        self::assertGreaterThan(2 * 1024 * 1024, $snapshot['meta']['seen_bytes']);
        self::assertGreaterThan(0, $snapshot['meta']['omitted_bytes']);
        self::assertSame(strlen($snapshot['text']), $snapshot['meta']['file_bytes']);
        self::assertFalse($snapshot['meta']['complete']);
    }

    public function test_tiny_limits_and_invalid_encoding_still_produce_bounded_json_safe_evidence(): void
    {
        $log = new KitServerLog('unused', 1);
        $log->append(Process::ERR, "\xFF");
        $snapshot = $log->snapshot();
        self::assertLessThanOrEqual(1, strlen($snapshot['text']));
        self::assertTrue($snapshot['meta']['truncated']);
        self::assertSame(1, $snapshot['meta']['omitted_bytes']);
        self::assertIsString(json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    public function test_invalid_limits_are_refused_before_any_process_or_file_is_created(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new KitServerLog('unused', 0);
    }

    public function test_encoding_expansion_cannot_hide_a_second_truncation(): void
    {
        $previous = mb_substitute_character();
        try {
            mb_substitute_character(0xFFFD);
            $log = new KitServerLog('unused', 512);
            $log->append(Process::ERR, str_repeat("\xFF", 100));
            $snapshot = $log->snapshot();
        } finally {
            mb_substitute_character($previous);
        }
        self::assertGreaterThan(0, $snapshot['meta']['encoding_omitted_bytes'] ?? 0);
        self::assertTrue($snapshot['meta']['truncated']);
        self::assertSame(100, $snapshot['meta']['seen_bytes']);
        self::assertLessThanOrEqual(512, strlen($snapshot['text']));
        self::assertIsString(json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
}
