<?php

declare(strict_types=1);

namespace App\Lab\CatalogPython;

use App\Lab\LaravelHost\StepBook;

final class CatalogChecks
{
    public const STEPS = ['host', 'money', 'product-sync', 'immutable-prices', 'checkout', 'tiered-price', 'refusals'];

    public static function evaluate(array $capture, int $exit): array
    {
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        foreach (['schema' => 'flabs.catalog-python.v1', 'errors' => [], 'stripe_stopped' => true] as $key => $want) {
            $book->is('host', $key, $capture[$key] ?? null, $want, 'a complete finite Python host is required');
        }
        $book->is('host', 'driver exit', $exit, 0, 'a failed or partial driver never passes');
        foreach (['usd' => 1999, 'jpy' => 1000, 'kwd' => 1005, 'negative' => '-0.07', 'float_error' => 'TypeError', 'precision_error' => 'MoneyPrecisionError'] as $key => $want) {
            $book->is('money', $key, $capture['money'][$key] ?? null, $want, 'decimal strings preserve exact minor units without silent rounding');
        }
        $requests = (array) ($capture['requests'] ?? []);
        $request = static fn (string $phase, int $index): array => (array) ($requests[$phase][$index] ?? []);
        $expect = static function (string $step, string $phase, int $index, string $method, string $path, array $body) use ($book, $request): void {
            $row = $request($phase, $index);
            $book->is($step, $phase.' method '.$index, $row['method'] ?? null, $method, 'the injected client must cross the real HTTP boundary');
            $book->is($step, $phase.' path '.$index, $row['path'] ?? null, $path, 'the intended Stripe resource is addressed');
            foreach ($body as $key => $want) {
                $book->is($step, $phase.' '.$key, $row['body'][$key] ?? null, $want, 'judge the actual outgoing request payload');
            }
        };
        $book->is('product-sync', 'product id', $capture['product']['external_id'] ?? null, 'prod_1', 'save the real HTTP result in the local product');
        $book->is('product-sync', 'sync stamp', $capture['product']['synced'] ?? null, true, 'successful product-and-prices synchronization is recorded');
        $book->is('product-sync', 'initial requests', count($requests['initial'] ?? []), 2, 'create exactly one product and one price');
        $expect('product-sync', 'initial', 0, 'POST', '/v1/products', ['name' => 'Example plan']);
        $book->is('product-sync', 'product metadata', $request('initial', 0)['body']['metadata']['product_id'] ?? null, 'local-product', 'keep the local product identity');
        $expect('product-sync', 'initial', 1, 'POST', '/v1/prices', ['product' => 'prod_1', 'currency' => 'usd', 'unit_amount' => 1999]);
        foreach (['initial' => 'price_1', 'replacement' => 'price_2', 'after_metadata' => 'price_2'] as $key => $want) {
            $book->is('immutable-prices', $key, $capture['price'][$key] ?? null, $want, 'repricing replaces the remote price; metadata alone does not');
        }
        $book->is('immutable-prices', 'reprice request count', count($requests['reprice'] ?? []), 3, 'retrieve, archive, then create');
        $expect('immutable-prices', 'reprice', 0, 'GET', '/v1/prices/price_1', []);
        $expect('immutable-prices', 'reprice', 1, 'POST', '/v1/prices/price_1', ['active' => false]);
        $expect('immutable-prices', 'reprice', 2, 'POST', '/v1/prices', ['unit_amount' => 2999, 'lookup_key' => 'example-monthly', 'transfer_lookup_key' => true]);
        $book->is('immutable-prices', 'stable price metadata', $request('reprice', 2)['body']['metadata']['price_id'] ?? null, 'local-price', 'the replacement remains linked to the original local price');
        $book->is('immutable-prices', 'metadata request count', count($requests['metadata'] ?? []), 2, 'metadata does not archive or create a price');
        $expect('immutable-prices', 'metadata', 0, 'GET', '/v1/prices/price_2', []);
        $expect('immutable-prices', 'metadata', 1, 'POST', '/v1/prices/price_2', ['transfer_lookup_key' => true]);
        $book->is('immutable-prices', 'metadata changed', $request('metadata', 1)['body']['metadata']['note'] ?? null, 'edited', 'write the requested metadata');
        foreach (['subscription' => ['subscription', 'price_2', 1], 'one-time' => ['payment', 'price_3', 2]] as $phase => [$mode, $price, $quantity]) {
            $book->is('checkout', $phase.' count', count($requests[$phase] ?? []), 1, 'one checkout call is made');
            $expect('checkout', $phase, 0, 'POST', '/v1/checkout/sessions', ['mode' => $mode, 'line_items' => [['price' => $price, 'quantity' => $quantity]]]);
        }
        $book->is('checkout', 'customer', $request('subscription', 0)['body']['customer'] ?? null, 'cus_example', 'the selected customer reaches checkout');
        $book->is('checkout', 'invoice creation', $request('one-time', 0)['body']['invoice_creation']['enabled'] ?? null, true, 'one-time purchases remain auditable');
        foreach (['subscription_url' => 'https://checkout.example.com/session_1', 'one_time_url' => 'https://checkout.example.com/session_2'] as $key => $want) {
            $book->is('checkout', $key, $capture['checkout'][$key] ?? null, $want, 'return the URL actually received over HTTP');
        }
        $amount = array_key_exists('unit_amount', $capture['tiered'] ?? []) ? $capture['tiered']['unit_amount'] : 'missing';
        $book->is('tiered-price', 'nullable amount', $amount, null, 'tiered money is carried by its tiers');
        $book->is('tiered-price', 'tiered request count', count($requests['tiered'] ?? []), 1, 'create the new tiered price');
        $expect('tiered-price', 'tiered', 0, 'POST', '/v1/prices', ['billing_scheme' => 'tiered', 'tiers' => [['up_to' => 'inf', 'unit_amount' => 80]]]);
        $book->is('tiered-price', 'unit amount omitted', array_key_exists('unit_amount', $request('tiered', 0)['body'] ?? []), false, 'null is omitted rather than sent as free or invalid');
        foreach (['unsynced', 'wrong_checkout_type'] as $key) {
            $book->is('refusals', $key, $capture['refusals'][$key] ?? null, 'ValueError', 'invalid checkout inputs refuse before HTTP');
        }
        $book->is('refusals', 'no outgoing checkout', $requests['refusals'] ?? [], [], 'invalid checkout never reaches HTTP');

        return $book->result((array) ($capture['errors'] ?? []));
    }
}
