<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\TradingCore\TradingCoreChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TradingCoreChecksTest extends TestCase
{
    public function test_the_hand_computed_consumer_observations_cover_exactly_seven_checks(): void
    {
        $result = TradingCoreChecks::evaluate(self::capture(), 0);
        $this->assertCount(7, $result['steps']);
        $this->assertSame([], $result['failures']);
    }

    #[DataProvider('faults')]
    public function test_each_missing_or_broken_observation_fails_its_own_check(string $path, mixed $value, string $check): void
    {
        $capture = self::capture();
        data_set($capture, $path, $value);
        $result = TradingCoreChecks::evaluate($capture, 0);
        $this->assertSame([$check], array_column($result['failures'], 'check'));
    }

    public static function faults(): array
    {
        return [
            ['complete', false, 'candidate'],
            ['measurement.sources', [], 'candidate'],
            ['decimal.sum', '0.3', 'decimal'],
            ['decimal.float_error', null, 'decimal'],
            ['decimal.scale_error', null, 'decimal'],
            ['approval.no_approval', null, 'approval'],
            ['approval.wrong_order', null, 'approval'],
            ['orders.states.3.cum', '6', 'lifecycle'],
            ['orders.reconnect.cum', '0', 'lifecycle'],
            ['orders.wrong_id', null, 'lifecycle'],
            ['orders.illegal_transition', null, 'lifecycle'],
            ['timestamps.again', 120, 'reconciliation'],
            ['timestamps.weighted', '16.66', 'reconciliation'],
            ['timestamps.mismatch', false, 'reconciliation'],
            ['positions.fifo.realised', '20.00', 'cost-basis'],
            ['precision.average', '0.00', 'cost-basis'],
            ['inverse.average', '0.33333333', 'cost-basis'],
            ['display.average6', '16.666666', 'cost-basis'],
            ['flip.average.qty', '1', 'flip'],
            ['flip.fifo.unrealised', '-5.00', 'flip'],
        ];
    }

    public function test_a_nonzero_or_partial_driver_cannot_pass(): void
    {
        $this->assertSame(['candidate'], array_column(TradingCoreChecks::evaluate(self::capture(), 1)['failures'], 'check'));
        $this->assertCount(7, TradingCoreChecks::evaluate([], 0)['failures']);
    }

    public function test_independent_selected_byte_refusal_is_visible_in_the_candidate_check(): void
    {
        $result = TradingCoreChecks::evaluate(self::capture(), 0, 'Installed bytes are not the selected candidate');
        $this->assertCount(7, $result['steps']);
        $this->assertSame(['candidate'], array_column($result['failures'], 'check'));
        $this->assertStringContainsString('not the selected candidate', $result['failures'][0]['detail']);
    }

    /** Written from the public decimal/order/position contract; never generated from a run. */
    public static function capture(): array
    {
        return [
            'schema' => 'flabs.trading-core.v1', 'complete' => true, 'errors' => [], 'network_attempts' => [],
            'measurement' => ['schema' => 'v8-functions-v2', 'phase' => 'trading-core',
                'packages' => ['@particle-academy/fancy-trading'], 'files' => 1,
                'sources' => [['package' => '@particle-academy/fancy-trading', 'functions' => [['name' => 'applyFill', 'count' => 1, 'start' => 1, 'end' => 10]]]]],
            'decimal' => ['round_trip' => '19.99', 'sum' => '0.30', 'float_error' => 'TypeError', 'scale_error' => 'RangeError'],
            'approval' => ['human' => 'order-1', 'no_approval' => 'ApprovalRequired', 'wrong_order' => 'ApprovalRequired', 'approved' => 'order-1'],
            'orders' => ['states' => [
                ['status' => 'pendingNew', 'cum' => '0', 'leaves' => '3', 'average' => '0.00'],
                ['status' => 'new', 'cum' => '0', 'leaves' => '3', 'average' => '0.00'],
                ['status' => 'partiallyFilled', 'cum' => '1', 'leaves' => '2', 'average' => '10.00'],
                ['status' => 'filled', 'cum' => '3', 'leaves' => '0', 'average' => '11.00'],
            ], 'reconnect' => ['status' => 'partiallyFilled', 'cum' => '9', 'leaves' => '1', 'average' => '11.00'],
                'wrong_id' => 'Error', 'illegal_transition' => 'IllegalTransition'],
            'timestamps' => ['before' => null, 'first' => 110, 'again' => 110, 'received' => 100, 'updated' => 103,
                'weighted' => '16.67', 'agreement' => false, 'mismatch' => true],
            'positions' => [
                'fifo' => ['realised' => '40.00', 'qty' => '2', 'average' => '20.00'],
                'average' => ['realised' => '30.00', 'qty' => '2', 'average' => '15.00'],
                'lifo' => ['realised' => '20.00', 'qty' => '2', 'average' => '10.00'],
            ],
            'precision' => ['fifo' => '10.00', 'average' => '10.00', 'lifo' => '10.00'],
            'inverse' => ['fifo' => '0.50000000', 'average' => '0.50000000', 'lifo' => '0.50000000'],
            'display' => ['average2' => '16.67', 'average6' => '16.666667'],
            'flip' => array_fill_keys(['fifo', 'average', 'lifo'], ['realised' => '20.00', 'qty' => '-1', 'average' => '20.00', 'unrealised' => '5.00']),
        ];
    }
}
