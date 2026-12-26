<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Billable;
use Laravel\Cashier\CashierServiceProvider;
use LaravelCatalog\CatalogServiceProvider;
use LaravelCatalog\Exceptions\MoneyPrecisionException;
use LaravelCatalog\Facades\Catalog;
use LaravelCatalog\Models\Price;
use LaravelCatalog\Models\Product;
use LaravelCatalog\Money;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\Util;

$job = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$root = $job['fixture']['dir'];
require $root.'/vendor/autoload.php';
$package = realpath($root.'/vendor/particle-academy/laravel-catalog');
$home = $root;
foreach (['config', 'bootstrap/cache', 'storage/framework/views', 'storage/framework/sessions', 'storage/logs'] as $directory) {
    if (! is_dir($home.'/'.$directory) && ! mkdir($home.'/'.$directory, 0777, true)) {
        throw new RuntimeException('Cannot create the private Laravel app.');
    }
}
$database = $home.'/consumer.sqlite';
touch($database);
$app = Application::configure(basePath: $home)
    ->withProviders([CatalogServiceProvider::class, CashierServiceProvider::class], withBootstrapProviders: false)
    ->withMiddleware(static function (Middleware $middleware): void {})
    ->withExceptions(static function (Exceptions $exceptions): void {})
    ->create();
$app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($database, $home): void {
    $app['env'] = 'testing';
    $app['config']->set(['app.env' => 'testing', 'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true],
        'cache.default' => 'array', 'cache.stores.array' => ['driver' => 'array'], 'queue.default' => 'sync', 'session.driver' => 'array',
        'mail.default' => 'array', 'broadcasting.default' => 'null', 'logging.default' => 'single',
        'logging.channels.single' => ['driver' => 'single', 'path' => $home.'/storage/logs/laravel.log'],
        'cashier.secret' => 'sk_test_loopback_only', 'cashier.key' => '', 'catalog.load_cashier_migrations' => false]);
});
$app->make(Kernel::class)->bootstrap();
if (Artisan::call('migrate', ['--path' => $package.'/database/migrations', '--realpath' => true, '--force' => true]) !== 0) {
    throw new RuntimeException('Catalog migrations failed: '.Artisan::output());
}

final class LoopbackStripeHttp implements ClientInterface
{
    public array $execution = [];

    public function __construct(private readonly array $job, private readonly string $package) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $url = parse_url($absUrl);
        $target = parse_url($this->job['endpoint']);
        if (($url['scheme'] ?? null) !== 'https' || ($url['host'] ?? null) !== 'api.stripe.com'
            || ($target['host'] ?? null) !== '127.0.0.1' || $hasFile || $apiMode !== 'v1') {
            throw new RuntimeException('Only a Stripe request to the owned loopback stand-in is allowed.');
        }
        // Observe the active package methods at the HTTP boundary. A reflected
        // class that was only imported is never an execution observation.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['class'] ?? '', 'LaravelCatalog\\')) {
                $methodInfo = new ReflectionMethod($frame['class'], $frame['function']);
                $file = realpath($methodInfo->getFileName());
                if (! str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', $this->package).'/')) {
                    throw new RuntimeException('Executed catalog code is outside the installed candidate.');
                }
                $key = $frame['class'].'::'.$frame['function'];
                $this->execution[$key] = ['file' => substr($file, strlen($this->package) + 1), 'sha256' => hash_file('sha256', $file), 'calls' => ($this->execution[$key]['calls'] ?? 0) + 1];
            }
        }
        $body = is_array($params) ? Util::encodeParameters($params, $apiMode) : (string) $params;
        $method = strtoupper($method);
        $path = $url['path'] ?? '/';
        if ($method === 'GET' && $body !== '') {
            $path .= '?'.$body;
            $body = '';
        }
        $context = stream_context_create(['http' => ['method' => $method, 'content' => $body,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nConnection: close\r\n",
            'timeout' => $this->job['bounds']['http_timeout_ms'] / 1000, 'ignore_errors' => true]]);
        $reply = file_get_contents($this->job['endpoint'].$path, false, $context);
        if ($reply === false || strlen($reply) > $this->job['bounds']['max_body_bytes']) {
            throw new RuntimeException('The loopback Stripe reply is missing or exceeds its bound.');
        }
        $status = isset($http_response_header[0]) && preg_match('/^HTTP\/\S+ (\d+)/', $http_response_header[0], $match) === 1 ? (int) $match[1] : 0;

        return [$reply, $status, []];
    }
}

final class CatalogBuyer extends Authenticatable
{
    use Billable;
}

$transport = new LoopbackStripeHttp($job, $package);
ApiRequestor::setHttpClient($transport);
$phase = static fn (string $name) => file_put_contents($job['run_dir'].'/phase.json', json_encode($name, JSON_THROW_ON_ERROR));
$capture = ['money' => ['usd' => Money::toMinorUnits('19.99', Money::currencyExponent('USD')),
    'jpy' => Money::toMinorUnits('1000', Money::currencyExponent('JPY')), 'kwd' => Money::toMinorUnits('1.005', Money::currencyExponent('KWD')), 'precision_refused' => false]];
try {
    Money::toMinorUnits('0.005', 2);
} catch (MoneyPrecisionException) {
    $capture['money']['precision_refused'] = true;
}
$product = Product::create(['name' => 'Example plan', 'active' => true]);
$price = Price::create(['product_id' => $product->id, 'unit_amount' => 1999, 'currency' => 'USD', 'type' => 'recurring', 'recurring_interval' => 'month', 'recurring_interval_count' => 1, 'pricing_model' => 'flat_recurring', 'lookup_key' => 'example-monthly', 'active' => true]);
$phase('initial');
Catalog::syncProductAndPrices($product);
$price->refresh();
$capture['price'] = ['initial' => $price->external_id];
DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
$price->refresh();
$capture['price']['stored_amount'] = $price->getRawOriginal('unit_amount');
$phase('resync');
Catalog::syncPrice($price);
$capture['price']['resynced'] = $price->external_id;
$price->unit_amount = 2999;
$price->save();
$phase('reprice');
Catalog::syncPrice($price);
$capture['price']['replacement'] = $price->external_id;
$buyer = new CatalogBuyer;
$buyer->setRawAttributes(['id' => 1, 'stripe_id' => 'cus_example', 'email' => 'buyer@example.test']);
$phase('subscription');
$capture['checkout']['subscription'] = Catalog::getSubscriptionCheckoutUrl($buyer, $price, 'https://shop.example.com/success', 'https://shop.example.com/cancel');
$single = Price::create(['product_id' => $product->id, 'unit_amount' => 999, 'currency' => 'USD', 'type' => 'one_time', 'pricing_model' => 'flat_one_time', 'active' => true]);
$phase('payment-setup');
Catalog::syncPrice($single);
$phase('payment');
$capture['checkout']['payment'] = Catalog::getOneTimeCheckoutUrl($buyer, $single, 2, 'https://shop.example.com/success', 'https://shop.example.com/cancel');
$tiered = Price::create(['product_id' => $product->id, 'unit_amount' => null, 'currency' => 'USD', 'type' => 'one_time', 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => [['up_to' => 'inf', 'unit_amount' => 80]], 'active' => true]);
$phase('tiered');
Catalog::syncPrice($tiered);
$capture['execution'] = $transport->execution;
file_put_contents($job['consumer_result'], json_encode($capture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX);
