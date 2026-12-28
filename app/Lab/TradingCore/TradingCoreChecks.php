<?php

declare(strict_types=1);

namespace App\Lab\TradingCore;

use App\Lab\LaravelHost\StepBook;

/** Hand-computed expectations, independent of the consumer's return values. */
final class TradingCoreChecks
{
    public const STEPS = ['candidate', 'decimal', 'approval', 'lifecycle', 'reconciliation', 'cost-basis', 'flip'];

    public static function evaluate(array $capture, int $exit, ?string $identityError = null): array
    {
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        foreach (['schema' => 'flabs.trading-core.v1', 'complete' => true, 'network_attempts' => [], 'errors' => []] as $key => $want) {
            $book->is('candidate', $key, $capture[$key] ?? null, $want, 'a complete finite offline consumer is required');
        }
        $book->is('candidate', 'driver exit', $exit, 0, 'partial and non-zero drivers fail');
        $measurement = $capture['measurement'] ?? [];
        $sources = $measurement['sources'] ?? [];
        $book->is('candidate', 'measurement schema', $measurement['schema'] ?? null, 'v8-functions-v2', 'native run-window evidence is required');
        $book->is('candidate', 'measurement phase', $measurement['phase'] ?? null, 'trading-core', 'startup is outside the measured window');
        $book->is('candidate', 'measured package', $measurement['packages'] ?? null, ['@particle-academy/fancy-trading'], 'only the public trading root is credited');
        $book->is('candidate', 'measured sources', is_array($sources) && $sources !== [] && ($measurement['files'] ?? null) === count($sources), true, 'import-only metadata earns no credit');
        $own = false;
        foreach (is_array($sources) ? $sources : [] as $source) {
            foreach ($source['functions'] ?? [] as $function) {
                $own = $own || (($source['package'] ?? null) === '@particle-academy/fancy-trading'
                    && is_string($function['name'] ?? null) && $function['name'] !== ''
                    && is_int($function['count'] ?? null) && $function['count'] > 0
                    && is_int($function['start'] ?? null) && is_int($function['end'] ?? null) && $function['end'] > $function['start']);
            }
        }
        $book->is('candidate', 'own function executed', $own, true, 'a dependency closure or module evaluation is not execution');
        if ($identityError !== null) {
            $book->problem('candidate', $identityError);
        }

        self::fields($book, 'decimal', $capture['decimal'] ?? [], [
            'round_trip' => '19.99', 'sum' => '0.30', 'float_error' => 'TypeError', 'scale_error' => 'RangeError',
        ]);
        self::fields($book, 'approval', $capture['approval'] ?? [], [
            'human' => 'order-1', 'no_approval' => 'ApprovalRequired', 'wrong_order' => 'ApprovalRequired', 'approved' => 'order-1',
        ]);
        self::fields($book, 'lifecycle', $capture['orders'] ?? [], [
            'states' => [
                ['status' => 'pendingNew', 'cum' => '0', 'leaves' => '3', 'average' => '0.00'],
                ['status' => 'new', 'cum' => '0', 'leaves' => '3', 'average' => '0.00'],
                ['status' => 'partiallyFilled', 'cum' => '1', 'leaves' => '2', 'average' => '10.00'],
                ['status' => 'filled', 'cum' => '3', 'leaves' => '0', 'average' => '11.00'],
            ],
            'reconnect' => ['status' => 'partiallyFilled', 'cum' => '9', 'leaves' => '1', 'average' => '11.00'],
            'wrong_id' => 'Error', 'illegal_transition' => 'IllegalTransition',
        ]);
        self::fields($book, 'reconciliation', $capture['timestamps'] ?? [], [
            'before' => null, 'first' => 110, 'again' => 110, 'received' => 100, 'updated' => 103,
            'weighted' => '16.67', 'agreement' => false, 'mismatch' => true,
        ]);
        self::fields($book, 'cost-basis', $capture['positions'] ?? [], [
            'fifo' => ['realised' => '40.00', 'qty' => '2', 'average' => '20.00'],
            'average' => ['realised' => '30.00', 'qty' => '2', 'average' => '15.00'],
            'lifo' => ['realised' => '20.00', 'qty' => '2', 'average' => '10.00'],
        ]);
        self::fields($book, 'cost-basis', $capture['precision'] ?? [], array_fill_keys(['fifo', 'average', 'lifo'], '10.00'));
        self::fields($book, 'cost-basis', $capture['inverse'] ?? [], array_fill_keys(['fifo', 'average', 'lifo'], '0.50000000'));
        self::fields($book, 'cost-basis', $capture['display'] ?? [], ['average2' => '16.67', 'average6' => '16.666667']);
        self::fields($book, 'flip', $capture['flip'] ?? [], array_fill_keys(['fifo', 'average', 'lifo'], [
            'realised' => '20.00', 'qty' => '-1', 'average' => '20.00', 'unrealised' => '5.00',
        ]));

        return $book->result([]);
    }

    private static function fields(StepBook $book, string $step, array $got, array $expected): void
    {
        foreach ($expected as $key => $value) {
            $book->is($step, $key.' present', array_key_exists($key, $got), true, 'every observation must be present');
            $book->is($step, $key, $got[$key] ?? null, $value, 'the public contract must give the independently computed result');
        }
    }
}
