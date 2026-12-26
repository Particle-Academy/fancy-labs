<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontWoff2;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FontWoff2Test extends TestCase
{
    /** A header-only technical fixture. It does NOT assert that Chromium can decode these bytes. */
    private static function fixture(array $patch = []): string
    {
        $f = [...['length' => 56, 'tables' => 1, 'reserved' => 0, 'sfnt' => 64, 'compressed' => 4, 'metaOffset' => 0, 'metaLength' => 0, 'metaOriginal' => 0, 'privOffset' => 0, 'privLength' => 0], ...$patch];

        return 'wOF2'.pack('N', 0x00010000).pack('NnnNNnnNNNNN', $f['length'], $f['tables'], $f['reserved'], $f['sfnt'], $f['compressed'], 1, 0, $f['metaOffset'], $f['metaLength'], $f['metaOriginal'], $f['privOffset'], $f['privLength']).str_repeat("\0", 8);
    }

    public function test_header_checks_do_not_claim_font_decode_or_sanitization(): void
    {
        self::assertSame(['bytes' => 56, 'totalSfntSize' => 64, 'tables' => 1], FontWoff2::inspect(self::fixture()));
    }

    public static function malformed(): iterable
    {
        yield [''];
        yield ['wOF2'];
        yield [str_replace('wOF2', 'wOFF', self::fixture())];
        foreach ([['length' => 100], ['tables' => 0], ['tables' => 4096], ['reserved' => 1], ['sfnt' => 1], ['sfnt' => 67108865], ['compressed' => 0], ['compressed' => 57], ['metaOffset' => 100, 'metaLength' => 1, 'metaOriginal' => 1], ['metaOffset' => 0, 'metaLength' => 1], ['privOffset' => 100, 'privLength' => 1]] as $patch) {
            yield [self::fixture($patch)];
        }
        yield 'overlapping metadata and private blocks' => [self::fixture(['metaOffset' => 48, 'metaLength' => 6, 'metaOriginal' => 6, 'privOffset' => 52, 'privLength' => 4])];
        yield 'metadata begins inside header' => [self::fixture(['metaOffset' => 47, 'metaLength' => 1, 'metaOriginal' => 1])];
        yield 'size cap with correct declared length' => [self::fixture(['length' => FontWoff2::MAX_BYTES + 1]).str_repeat('a', FontWoff2::MAX_BYTES + 1 - 56)];
    }

    #[DataProvider('malformed')]
    public function test_bad_or_oversized_headers_refuse_before_storage(string $bytes): void
    {
        $this->expectException(FontImportRefused::class);
        FontWoff2::inspect($bytes);
    }
}
