<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\CatalogPython\CatalogChecks;
use App\Lab\CatalogPython\CatalogRunner;
use App\Lab\CatalogPython\CatalogUsage;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\PythonBehaviourFixture;
use Tests\TestCase;

final class CatalogPythonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_consumer_adapter_crosses_http_and_refuses_external_targets_with_only_stdlib(): void
    {
        $process = new Process([(string) config('lab.lanes.python'), '-I', '-S', '-B', '-m', 'unittest', 'discover',
            '-s', base_path('tests/python'), '-p', 'test_catalog_transport.py'], base_path(), KitProcessEnv::make(':memory:'), null, 30);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('OK', $process->getErrorOutput());
    }

    public function test_the_selected_python_candidate_has_only_its_zero_paid_consumer_lane(): void
    {
        $this->assertSame(['ecosystem' => 'pypi', 'name' => 'fancy-catalog', 'repo' => 'fancy-catalog-py'], (new CandidateInstaller)->resolve('fancy-catalog-py'));
        $tests = new LabTests;
        $test = $tests->findBySlug(CatalogRunner::REFERENCE);
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, CatalogRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains(CatalogRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $tests->approveAsAgent($test['id'], 'test', 'Zero-paid Python catalog consumer');
        $plan = (new LabCertification)->plan('fancy-catalog-py');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
    }

    public function test_real_money_and_http_boundary_observations_pass(): void
    {
        $this->assertSame([], CatalogChecks::evaluate(self::good(), 0)['failures']);
    }

    public static function defects(): array
    {
        return [
            'lost cent' => [['money', 'usd'], 1998],
            'wrong currency exponent' => [['money', 'jpy'], 100000],
            'rounded precision' => [['money', 'precision_error'], null],
            'float accepted' => [['money', 'float_error'], null],
            'price not replaced' => [['price', 'replacement'], 'price_1'],
            'metadata replaced price' => [['price', 'after_metadata'], 'price_3'],
            'tiered is free instead of nullable' => [['tiered', 'unit_amount'], 0],
            'no HTTP requests' => [['requests', 'initial'], []],
            'old price not archived' => [['requests', 'reprice', 1, 'body', 'active'], true],
            'lookup key not transferred' => [['requests', 'reprice', 2, 'body', 'transfer_lookup_key'], false],
            'wrong checkout mode' => [['requests', 'subscription', 0, 'body', 'mode'], 'payment'],
            'one-off invoice disabled' => [['requests', 'one-time', 0, 'body', 'invoice_creation', 'enabled'], false],
            'checkout URL not returned' => [['checkout', 'subscription_url'], ''],
            'invalid checkout reached HTTP' => [['requests', 'refusals'], [['method' => 'POST']]],
            'unsynced checkout accepted' => [['refusals', 'unsynced'], null],
            'HTTP stand-in not stopped' => [['stripe_stopped'], false],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_defect_turns_the_consumer_red(array $path, mixed $value): void
    {
        $capture = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertNotEmpty(CatalogChecks::evaluate($capture, 0)['failures']);
    }

    public function test_incomplete_or_crashed_hosts_cannot_pass(): void
    {
        $this->assertNotEmpty(CatalogChecks::evaluate([], 0)['failures']);
        $this->assertNotEmpty(CatalogChecks::evaluate(self::good(), 5)['failures']);
        $this->assertNotEmpty(CatalogChecks::evaluate(array_replace(self::good(), ['errors' => ['host crashed']]), 0)['failures']);
    }

    public function test_the_zero_paid_reference_never_admits_a_model_or_a_different_runtime(): void
    {
        $definition = ['lab' => 'sites', 'kind' => CatalogRunner::KIND];
        $valid = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => CatalogRunner::REFERENCE];
        $this->assertSame([], LaneCatalog::errors($valid, $definition));
        foreach ([['model' => 'provider-model'], ['builder' => 'model'], ['runtime' => 'node'], ['reference' => 'other-reference']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($valid, $change), $definition));
        }
    }

    public function test_only_executed_package_bytes_map_to_candidate_credit(): void
    {
        $root = storage_path('framework/testing/fancy-catalog-credit-'.bin2hex(random_bytes(5)));
        try {
            $sha = str_repeat('a', 40);
            $report = PythonBehaviourFixture::report($root, 'fancy-catalog', $sha, 'fancy-catalog-py');
            $this->assertSame([['repo' => 'fancy-catalog-py', 'name' => 'fancy-catalog', 'ecosystem' => 'pypi', 'version' => '1.2.3', 'reference' => $sha]], UsedPackages::fromPythonReport($report));
            $report['behaviour']['distributions'] = [];
            $this->assertSame([], UsedPackages::fromPythonReport($report), 'An import or version probe cannot earn this package credit.');
            $this->assertSame([], CatalogUsage::collect(['structural' => ['outcome' => 'fail']]), 'Failed consumer behavior never earns credit.');
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_a_disabled_process_deadline_refuses_before_starting_any_host(): void
    {
        $root = storage_path('framework/testing/catalog_python-deadline-'.bin2hex(random_bytes(5)));
        config(['lab.catalog_python.timeout' => 0]);
        try {
            $caught = null;
            try {
                (new CatalogRunner)->execute('not-started', $root);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('Invalid process deadline', $caught->getMessage());
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public function test_original_consumer_receipts_are_never_overwritten(): void
    {
        $root = storage_path('framework/testing/fancy-catalog-preserved-'.bin2hex(random_bytes(5)));
        mkdir($root, recursive: true);
        file_put_contents($root.'/sentinel', 'original');
        try {
            $caught = null;
            try {
                (new CatalogRunner)->execute('not-started', $root);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('preserved', $caught->getMessage());
            $this->assertSame('original', file_get_contents($root.'/sentinel'));
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    public static function good(): array
    {
        $call = static fn (string $method, string $path, array $body): array => compact('method', 'path', 'body');

        return ['schema' => 'flabs.catalog-python.v1', 'errors' => [], 'stripe_stopped' => true,
            'money' => ['usd' => 1999, 'jpy' => 1000, 'kwd' => 1005, 'negative' => '-0.07', 'float_error' => 'TypeError', 'precision_error' => 'MoneyPrecisionError'],
            'product' => ['external_id' => 'prod_1', 'synced' => true],
            'price' => ['initial' => 'price_1', 'replacement' => 'price_2', 'after_metadata' => 'price_2'],
            'tiered' => ['unit_amount' => null], 'refusals' => ['unsynced' => 'ValueError', 'wrong_checkout_type' => 'ValueError'],
            'checkout' => ['subscription_url' => 'https://checkout.example.com/session_1', 'one_time_url' => 'https://checkout.example.com/session_2'],
            'requests' => [
                'initial' => [$call('POST', '/v1/products', ['name' => 'Example plan', 'metadata' => ['product_id' => 'local-product']]),
                    $call('POST', '/v1/prices', ['product' => 'prod_1', 'currency' => 'usd', 'unit_amount' => 1999, 'metadata' => ['price_id' => 'local-price']])],
                'reprice' => [$call('GET', '/v1/prices/price_1', []), $call('POST', '/v1/prices/price_1', ['active' => false]),
                    $call('POST', '/v1/prices', ['unit_amount' => 2999, 'lookup_key' => 'example-monthly', 'transfer_lookup_key' => true, 'metadata' => ['price_id' => 'local-price']])],
                'metadata' => [$call('GET', '/v1/prices/price_2', []), $call('POST', '/v1/prices/price_2', ['metadata' => ['note' => 'edited'], 'transfer_lookup_key' => true])],
                'subscription' => [$call('POST', '/v1/checkout/sessions', ['mode' => 'subscription', 'customer' => 'cus_example', 'line_items' => [['price' => 'price_2', 'quantity' => 1]]])],
                'one-time' => [$call('POST', '/v1/checkout/sessions', ['mode' => 'payment', 'line_items' => [['price' => 'price_3', 'quantity' => 2]], 'invoice_creation' => ['enabled' => true]])],
                'tiered' => [$call('POST', '/v1/prices', ['billing_scheme' => 'tiered', 'tiers' => [['up_to' => 'inf', 'unit_amount' => 80]]])],
            ]];
    }
}
