<?php

declare(strict_types=1);

namespace App\Lab\CatalogHttp;

use App\Lab\LaravelHost\StepBook;

/** Decisions come from original HTTP observations, not consumer pass flags. */
final class CatalogChecks
{
    public const STEPS = ['host', 'money', 'initial-sync', 'unchanged-resync', 'reprice', 'tiered', 'checkout'];

    public static function evaluate(array $capture, int $exit, string $runtime = 'node'): array
    {
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        foreach (['schema' => 'flabs.catalog-http.v1', 'errors' => [], 'stripe_stopped' => true, 'child_stopped' => true, 'child_exit' => 0] as $key => $want) {
            $book->is('host', $key, $capture[$key] ?? null, $want, 'complete finite HTTP and consumer evidence is required');
        }
        $book->is('host', 'driver exit', $exit, 0, 'nonzero or partial drivers cannot pass');
        $book->is('host', 'runtime', in_array($runtime, ['node', 'php'], true), true, 'only a named installed consumer is judged');
        foreach (['usd' => 1999, 'jpy' => 1000, 'kwd' => 1005, 'precision_refused' => true] as $key => $want) {
            $book->is('money', $key, $capture['money'][$key] ?? null, $want, 'decimal strings keep their exact currency units');
        }
        $requests = $capture['requests'] ?? [];
        $call = static function (string $step, string $phase, int $index, string $method, string $path, array $body) use ($book, $requests): void {
            $actual = $requests[$phase][$index] ?? [];
            $book->is($step, $phase.' method '.$index, $actual['method'] ?? null, $method, 'inspect the request crossing the HTTP boundary');
            $book->is($step, $phase.' path '.$index, $actual['path'] ?? null, $path, 'inspect the actual Stripe resource');
            foreach ($body as $key => $want) {
                $book->is($step, $phase.' '.$key, $actual['body'][$key] ?? null, $want, 'form values are retained as strings from the actual wire');
            }
        };
        $book->is('initial-sync', 'count', count($requests['initial'] ?? []), 2, 'create exactly one product and price');
        $call('initial-sync', 'initial', 0, 'POST', '/v1/products', ['name' => 'Example plan']);
        $call('initial-sync', 'initial', 1, 'POST', '/v1/prices', ['unit_amount' => '1999', 'currency' => 'usd']);
        $book->is('initial-sync', 'remote id', $capture['price']['initial'] ?? null, 'price_1', 'persist the remote price id');
        $book->is('unchanged-resync', 'stored amount', $capture['price']['stored_amount'] ?? null, '1999', 'exercise a numeric string rather than silently using an integer');
        $book->is('unchanged-resync', 'id', $capture['price']['resynced'] ?? null, 'price_1', 'an unchanged amount never churns a price');
        $book->is('unchanged-resync', 'count', count($requests['resync'] ?? []), 2, 'retrieve and update only; no archive or create');
        $call('unchanged-resync', 'resync', 0, 'GET', '/v1/prices/price_1', []);
        $call('unchanged-resync', 'resync', 1, 'POST', '/v1/prices/price_1', ['active' => 'true']);
        $book->is('reprice', 'id', $capture['price']['replacement'] ?? null, 'price_2', 'changed money replaces the remote price');
        $book->is('reprice', 'count', count($requests['reprice'] ?? []), 3, 'retrieve, archive, then replace');
        $call('reprice', 'reprice', 0, 'GET', '/v1/prices/price_1', []);
        $call('reprice', 'reprice', 1, 'POST', '/v1/prices/price_1', ['active' => 'false']);
        $call('reprice', 'reprice', 2, 'POST', '/v1/prices', ['unit_amount' => '2999', 'lookup_key' => 'example-monthly', 'transfer_lookup_key' => 'true']);
        $book->is('tiered', 'count', count($requests['tiered'] ?? []), 1, 'create one tiered price');
        $call('tiered', 'tiered', 0, 'POST', '/v1/prices', ['billing_scheme' => 'tiered', 'tiers' => [['up_to' => 'inf', 'unit_amount' => '80']]]);
        $book->is('tiered', 'no unit amount', array_key_exists('unit_amount', $requests['tiered'][0]['body'] ?? []), false, 'nullable tiered money is omitted, never zero');
        foreach (['subscription' => ['subscription', 'price_2', '1'], 'payment' => ['payment', 'price_3', '2']] as $phase => [$mode, $price, $quantity]) {
            $index = $runtime === 'php' ? 1 : 0;
            $book->is('checkout', $phase.' count', count($requests[$phase] ?? []), $index + 1, 'one checkout, plus only the declared Cashier customer read when applicable');
            if ($runtime === 'php') {
                $call('checkout', $phase, 0, 'GET', '/v1/customers/cus_example', []);
            }
            $call('checkout', $phase, $index, 'POST', '/v1/checkout/sessions', ['mode' => $mode, 'line_items' => [['price' => $price, 'quantity' => $quantity]]]);
            $book->is('checkout', $phase.' url', $capture['checkout'][$phase] ?? null, 'https://checkout.example.com/session_'.($phase === 'subscription' ? '1' : '2'), 'return the actual HTTP reply');
        }
        $book->is('checkout', 'invoice', $requests['payment'][$runtime === 'php' ? 1 : 0]['body']['invoice_creation']['enabled'] ?? null, 'true', 'one-time checkout requests an invoice');

        return $book->result((array) ($capture['errors'] ?? []));
    }
}
