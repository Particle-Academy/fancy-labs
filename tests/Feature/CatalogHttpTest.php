<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CatalogHttp\CatalogChecks;
use App\Lab\CatalogHttp\CatalogRunner;
use App\Lab\CatalogHttp\CatalogUsage;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CertifiedPackages;
use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CatalogHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_packages_have_their_own_applicable_zero_paid_consumer(): void
    {
        foreach (['fancy-catalog-js' => ['npm', '@particle-academy/fancy-catalog', 'catalog-node-v1'], 'laravel-catalog' => ['packagist', 'particle-academy/laravel-catalog', 'catalog-laravel-v1']] as $repo => [$eco, $name, $slug]) {
            $this->assertSame(['ecosystem' => $eco, 'name' => $name, 'repo' => $repo], (new CandidateInstaller)->resolve($repo));
            $this->assertSame('writer', CertifiedPackages::find($repo)['role']);
            $test = (new LabTests)->findBySlug($slug);
            $this->assertNotNull($test);
            $this->assertSame('awaiting_approval', $test['status']);
            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertCount(1, $lanes);
            $this->assertSame(['php', 'reference', null, $slug], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
            $this->assertContains($slug, LaneCatalog::ZERO_PAID_REFERENCES);
            (new LabTests)->approveAsAgent($test['id'], 'consumer-review', 'Zero-paid catalog HTTP consumer');
            $plan = (new LabCertification)->plan($repo);
            $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
            $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
        }
    }

    public function test_real_http_observations_pass_but_partial_hosts_fail(): void
    {
        $this->assertSame([], CatalogChecks::evaluate(self::good(), 0)['failures']);
        $this->assertNotEmpty(CatalogChecks::evaluate([], 0)['failures']);
        $this->assertNotEmpty(CatalogChecks::evaluate(self::good(), 1)['failures']);
    }

    public function test_the_cashier_host_reads_only_its_known_customer_before_each_checkout(): void
    {
        $capture = self::good();
        foreach (['subscription', 'payment'] as $phase) {
            array_unshift($capture['requests'][$phase], ['method' => 'GET', 'path' => '/v1/customers/cus_example', 'body' => []]);
        }
        $this->assertSame([], CatalogChecks::evaluate($capture, 0, 'php')['failures']);
        $this->assertNotEmpty(CatalogChecks::evaluate($capture, 0, 'node')['failures']);
        $capture['requests']['subscription'][0]['path'] = '/v1/customers/other';
        $this->assertNotEmpty(CatalogChecks::evaluate($capture, 0, 'php')['failures']);
    }

    public static function defects(): array
    {
        return [
            'resync archives' => [['requests', 'resync', 1, 'body', 'active'], 'false'],
            'resync creates' => [['requests', 'resync', 1, 'path'], '/v1/prices'],
            'resync drops stored string' => [['price', 'stored_amount'], 1999],
            'resync churns id' => [['price', 'resynced'], 'price_9'],
            'lost cent' => [['money', 'usd'], 1998],
            'wrong JPY' => [['money', 'jpy'], 100000],
            'wrong KWD' => [['money', 'kwd'], 100],
            'rounded precision' => [['money', 'precision_refused'], false],
            'wrong replacement' => [['price', 'replacement'], 'price_1'],
            'no archive' => [['requests', 'reprice', 1, 'body', 'active'], 'true'],
            'lookup key not transferred' => [['requests', 'reprice', 2, 'body', 'transfer_lookup_key'], 'false'],
            'wrong lookup key' => [['requests', 'reprice', 2, 'body', 'lookup_key'], 'other'],
            'tiered sent as free' => [['requests', 'tiered', 0, 'body', 'unit_amount'], '0'],
            'wrong subscription' => [['requests', 'subscription', 0, 'body', 'mode'], 'payment'],
            'wrong payment' => [['requests', 'payment', 0, 'body', 'mode'], 'subscription'],
            'wrong quantity' => [['requests', 'payment', 0, 'body', 'line_items', 0, 'quantity'], '1'],
            'no invoice' => [['requests', 'payment', 0, 'body', 'invoice_creation', 'enabled'], 'false'],
            'stand-in not stopped' => [['stripe_stopped'], false],
            'child not stopped' => [['child_stopped'], false],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_observed_defect_fails(array $path, mixed $value): void
    {
        $capture = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertNotEmpty(CatalogChecks::evaluate($capture, 0)['failures']);
    }

    public function test_no_model_or_other_reference_can_enter_the_consumer(): void
    {
        foreach (CatalogRunner::REFERENCES as $kind => $reference) {
            $definition = ['lab' => 'sites', 'kind' => $kind, 'slug' => $reference];
            $valid = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => $reference];
            $this->assertSame([], LaneCatalog::errors($valid, $definition));
            foreach ([['model' => 'provider-model'], ['runtime' => 'node'], ['reference' => 'other']] as $change) {
                $this->assertNotEmpty(LaneCatalog::errors(array_replace($valid, $change), $definition));
            }
        }
    }

    public function test_failed_behavior_never_earns_credit_and_missing_execution_cannot_be_claimed(): void
    {
        $this->assertSame([], CatalogUsage::collect(['structural' => ['outcome' => 'fail']]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no named runtime');
        CatalogUsage::collect(['structural' => ['outcome' => 'pass']]);
    }

    public static function good(): array
    {
        $call = static fn (string $method, string $path, array $body): array => compact('method', 'path', 'body');

        return ['schema' => 'flabs.catalog-http.v1', 'errors' => [], 'stripe_stopped' => true, 'child_stopped' => true, 'child_exit' => 0,
            'money' => ['usd' => 1999, 'jpy' => 1000, 'kwd' => 1005, 'precision_refused' => true],
            'price' => ['initial' => 'price_1', 'stored_amount' => '1999', 'resynced' => 'price_1', 'replacement' => 'price_2'],
            'checkout' => ['subscription' => 'https://checkout.example.com/session_1', 'payment' => 'https://checkout.example.com/session_2'],
            'requests' => [
                'initial' => [$call('POST', '/v1/products', ['name' => 'Example plan']), $call('POST', '/v1/prices', ['unit_amount' => '1999', 'currency' => 'usd'])],
                'resync' => [$call('GET', '/v1/prices/price_1', []), $call('POST', '/v1/prices/price_1', ['active' => 'true'])],
                'reprice' => [$call('GET', '/v1/prices/price_1', []), $call('POST', '/v1/prices/price_1', ['active' => 'false']), $call('POST', '/v1/prices', ['unit_amount' => '2999', 'lookup_key' => 'example-monthly', 'transfer_lookup_key' => 'true'])],
                'tiered' => [$call('POST', '/v1/prices', ['billing_scheme' => 'tiered', 'tiers' => [['up_to' => 'inf', 'unit_amount' => '80']]])],
                'subscription' => [$call('POST', '/v1/checkout/sessions', ['mode' => 'subscription', 'line_items' => [['price' => 'price_2', 'quantity' => '1']]])],
                'payment' => [$call('POST', '/v1/checkout/sessions', ['mode' => 'payment', 'line_items' => [['price' => 'price_3', 'quantity' => '2']], 'invoice_creation' => ['enabled' => 'true']])],
            ]];
    }
}
