<?php

declare(strict_types=1);

namespace App\Flow\Nodes;

use FancyFlow\Contracts\NodeExecutor;
use FancyFlow\Runtime\ExecutionContext;

/**
 * `lab_fixture` — a reproducible data source with no network.
 *
 * The `empty` fixture earns its place: a lab that only ever tests the happy
 * path never discovers what a downstream node does with zero rows, and "zero
 * rows" is the input that separates a node handling absence from one that
 * merely has not met it.
 */
final class LabFixtureExecutor implements NodeExecutor
{
    private const FIXTURES = [
        'customers' => [
            ['id' => 1, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'tier' => 'pro'],
            ['id' => 2, 'name' => 'Grace Hopper', 'email' => 'grace@example.test', 'tier' => 'pro'],
            ['id' => 3, 'name' => 'Alan Turing', 'email' => 'alan@example.test', 'tier' => 'free'],
            ['id' => 4, 'name' => 'Katherine Johnson', 'email' => 'katherine@example.test', 'tier' => 'free'],
            // A row with a NULL field, on purpose. `null` and "absent" are
            // different, and the whole `tryResolvePath` change exists because
            // one runtime after another collapsed them.
            ['id' => 5, 'name' => 'Margaret Hamilton', 'email' => null, 'tier' => 'pro'],
        ],
        'empty' => [],
    ];

    public function execute(ExecutionContext $ctx): mixed
    {
        $name = (string) $ctx->option('fixture', 'customers');
        $rows = self::FIXTURES[$name] ?? self::orders($name);

        return ['rows' => $rows, 'count' => count($rows), 'fixture' => $name];
    }

    /** @return list<array<string,mixed>> */
    private static function orders(string $name): array
    {
        if ($name !== 'orders') {
            return [];
        }

        $rows = [];
        for ($i = 1; $i <= 12; $i++) {
            $rows[] = [
                'id' => $i,
                'customer_id' => (($i - 1) % 5) + 1,
                // Minor units, not floats. A lab that seeds money as a float is
                // teaching every flow built on it to be wrong about money.
                'total_cents' => 1000 * $i,
                'status' => $i % 3 === 0 ? 'refunded' : 'paid',
            ];
        }

        return $rows;
    }
}
