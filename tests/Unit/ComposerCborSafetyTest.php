<?php

declare(strict_types=1);

namespace Tests\Unit;

use CBOR\Decoder;
use CBOR\MapObject;
use CBOR\StringStream;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComposerCborSafetyTest extends TestCase
{
    public static function multidimensionalTags(): array
    {
        return [
            'row-major' => ['d828'],
            'column-major' => ['d90410'],
        ];
    }

    #[DataProvider('multidimensionalTags')]
    public function test_the_registration_decoder_refuses_excessive_dimensions_in_a_map_key(string $tag): void
    {
        // The WebAuthn serializer uses this default decoder before validating
        // attestation. Only 65 one-element dimensions are needed to test its
        // bound: this fixture builds at most 65 arrays on the vulnerable code.
        $payload = hex2bin('a1'.$tag.'829841'.str_repeat('01', 65).'810000');
        self::assertIsString($payload);

        $this->expectException(InvalidArgumentException::class);

        Decoder::create()->decode(StringStream::create($payload));
    }

    #[DataProvider('multidimensionalTags')]
    public function test_the_registration_decoder_still_accepts_a_small_multidimensional_map_key(string $tag): void
    {
        $payload = hex2bin('a1'.$tag.'82820101810000');
        self::assertIsString($payload);

        self::assertInstanceOf(MapObject::class, Decoder::create()->decode(StringStream::create($payload)));
    }
}
