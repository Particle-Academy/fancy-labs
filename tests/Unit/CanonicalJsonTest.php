<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Certify\CanonicalJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CanonicalJsonTest extends TestCase
{
    public static function forms(): array
    {
        return [
            'sort recursively' => ['{"z":2,"a":{"b":1,"a":true}}', '{"a":{"a":true,"b":1e0},"z":2e0}'],
            'list order retained' => ['[2,1,{"b":2,"a":1}]', '[2e0,1e0,{"a":1e0,"b":2e0}]'],
            'empty types retained' => ['{"o":{},"a":[]}', '{"a":[],"o":{}}'],
            'numeric object keys stay keys' => ['{"10":1,"2":2,"01":3}', '{"01":3e0,"10":1e0,"2":2e0}'],
            'numbers exact decimal form' => ['[1,1.0,10e-1,1.2300,100,-0,-0.0,0e9,1e-20]', '[1e0,1e0,1e0,123e-2,1e2,0,0,0,1e-20]'],
            'large integer not rounded' => ['9223372036854775809', '9223372036854775809e0'],
            'fixed strings and escapes' => ['{"s":"a\\/b\\u00e9\\n"}', '{"s":"a/bé\\n"}'],
            'null boolean and string distinct' => ['[null,false,true,"1"]', '[null,false,true,"1"]'],
        ];
    }

    #[DataProvider('forms')]
    public function test_defined_canonical_form_is_stable(string $input, string $expected): void
    {
        self::assertSame($expected, CanonicalJson::fromJson($input));
        self::assertSame($expected, CanonicalJson::fromJson($expected));
        self::assertSame(hash('sha256', $expected), CanonicalJson::hashJson($input));
    }

    public static function invalid(): array
    {
        return [
            'duplicate keys' => ['{"a":1,"a":2}'],
            'escape duplicate keys' => ['{"a":1,"\\u0061":2}'],
            'trailing data' => ['{} true'],
            'trailing object comma' => ['{"a":1,}'],
            'trailing array comma' => ['[1,]'],
            'leading zero' => ['01'],
            'nonfinite spelling' => ['NaN'],
            'nonfinite exponent bound' => ['1e9999999999999999'],
            'control character' => ["\"a\x01b\""],
            'unpaired surrogate' => ['"\\ud800"'],
            'truncated value' => ['{"a":'],
            'invalid utf8' => ["\"\xff\""],
        ];
    }

    #[DataProvider('invalid')]
    public function test_ambiguous_or_malformed_input_refuses(string $input): void
    {
        $this->expectException(RuntimeException::class);
        CanonicalJson::fromJson($input);
    }

    public function test_php_decode_and_encoding_settings_cannot_change_safe_values(): void
    {
        $raw = '{"z":0.1,"a":[1.0,{},[],"x/y"]}';
        $precision = ini_get('serialize_precision');
        try {
            ini_set('serialize_precision', '8');
            self::assertSame(CanonicalJson::fromJson($raw), CanonicalJson::fromValue(json_decode($raw, false, flags: JSON_THROW_ON_ERROR)));
            self::assertSame('8', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }
        self::assertNotSame(CanonicalJson::hashJson('{}'), CanonicalJson::hashJson('[]'));
        self::assertNotSame(CanonicalJson::hashJson('[1,2]'), CanonicalJson::hashJson('[2,1]'));
        self::assertNotSame(CanonicalJson::hashJson('1'), CanonicalJson::hashJson('"1"'));
    }

    public function test_a_lossy_php_decode_is_detectable_instead_of_rebinding_the_number(): void
    {
        $raw = '9223372036854775809';
        self::assertNotSame(CanonicalJson::fromJson($raw), CanonicalJson::fromValue(json_decode($raw, false, flags: JSON_THROW_ON_ERROR)));
    }

    public function test_php_value_encoding_never_invokes_application_serializers(): void
    {
        $called = false;
        $object = new class(function () use (&$called): void {
            $called = true;
        }) implements \JsonSerializable
        {

            public function __construct(private \Closure $callback) {}

            public function jsonSerialize(): mixed
            {
                ($this->callback)();

                return [];
            }
        };
        $refused = false;
        try {
            CanonicalJson::fromValue((object) ['nested' => $object]);
        } catch (RuntimeException) {
            $refused = true;
        }
        self::assertFalse($called);
        self::assertTrue($refused);
    }

    public function test_work_is_bounded_by_size_depth_and_number_length(): void
    {
        foreach ([str_repeat('[', 130).'0'.str_repeat(']', 130), '"'.str_repeat('a', 8388608).'"', str_repeat('9', 1025)] as $raw) {
            try {
                CanonicalJson::fromJson($raw);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);

                continue;
            }
            self::fail('Oversized canonical input was accepted.');
        }
    }

    public function test_flat_documents_and_php_values_have_a_node_budget(): void
    {
        $values = array_fill(0, 10001, null);
        foreach (['raw', 'php'] as $transport) {
            $refused = false;
            try {
                $transport === 'raw'
                    ? CanonicalJson::fromJson(json_encode($values, JSON_THROW_ON_ERROR))
                    : CanonicalJson::fromValue($values);
            } catch (RuntimeException) {
                $refused = true;
            }
            self::assertTrue($refused, $transport);
        }
    }
}
