<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ConnectorForwardFixtureBytesTest extends TestCase
{
    private function canonical(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            $object = is_object($value);
            $items = (array) $value;
            if ($object) {
                ksort($items, SORT_STRING);
            }
            $parts = [];
            foreach ($items as $key => $item) {
                $parts[] = ($object ? json_encode((string) $key, JSON_THROW_ON_ERROR).':' : '').$this->canonical($item);
            }

            return ($object ? '{' : '[').implode(',', $parts).($object ? '}' : ']');
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
    }

    public function test_transformed_capture_values_keep_exact_canonical_hashes_and_byte_counts(): void
    {
        $count = 0;
        foreach (glob(dirname(__DIR__).'/Fixtures/connector-forward/*.json') as $file) {
            $capture = json_decode(file_get_contents($file), false, flags: JSON_THROW_ON_ERROR);
            foreach ($capture->twins as $twin) {
                foreach ($twin->results as $scenario => $result) {
                    foreach (['record', 'forward'] as $part) {
                        if (! property_exists($result, $part)) {
                            continue;
                        }
                        $bytes = $this->canonical($result->$part);
                        self::assertSame(hash('sha256', $bytes), $result->{$part.'_sha256'}, basename($file).':'.$scenario.':'.$part);
                        self::assertSame(strlen($bytes), $result->{$part.'_bytes'});
                        $count++;
                    }
                }
            }
        }
        self::assertGreaterThan(100, $count, 'The capture inventory must not become an empty check.');
    }
}
