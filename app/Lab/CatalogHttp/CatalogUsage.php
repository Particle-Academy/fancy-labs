<?php

declare(strict_types=1);

namespace App\Lab\CatalogHttp;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class CatalogUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $runtime = $summary['catalog_runtime'] ?? null;
        if (! in_array($runtime, ['node', 'php'], true)) {
            throw new RuntimeException('The catalog usage has no named runtime.');
        }
        $selected = $runtime === 'node' ? CatalogNodeFixture::selected() : CatalogPhpHost::selected();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/catalog-http-job.json') || ! is_file($directory.'/catalog-http-result.json')) {
            throw new RuntimeException('Catalog usage needs its original finite HTTP receipts.');
        }
        $job = json_decode(File::get($directory.'/catalog-http-job.json'), true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(File::get($directory.'/catalog-http-result.json'), true, flags: JSON_THROW_ON_ERROR);
        $fixture = $summary['catalog_fixture'] ?? null;
        if (! is_array($fixture) || ($job['fixture'] ?? null) !== $fixture || ($job['runtime'] ?? null) !== $runtime || ($fixture['candidate'] ?? null) !== $selected
            || CatalogChecks::evaluate($result, (int) ($summary['driver_exit'] ?? -1), $runtime)['failures'] !== []) {
            throw new RuntimeException('The catalog receipt does not prove the selected candidate ran.');
        }
        if ($runtime === 'node') {
            if (CatalogNodeFixture::modules($fixture['dir'], $selected) !== $fixture['modules']) {
                throw new RuntimeException('The installed catalog Node modules changed.');
            }
            self::nodeExecution($directory, $fixture);
        } else {
            CatalogPhpHost::verify($fixture);
            foreach (['LaravelCatalog\\Services\\StripeCatalogService::syncPrice', 'LaravelCatalog\\Services\\StripeCatalogService::syncProduct', 'LaravelCatalog\\Services\\StripeCheckoutService::subscriptionCheckout', 'LaravelCatalog\\Services\\StripeCheckoutService::oneTimeCheckout'] as $method) {
                $row = $result['execution'][$method] ?? [];
                $file = str_replace('\\', '/', (string) ($row['file'] ?? ''));
                if (($row['calls'] ?? 0) < 1 || ! isset($selected['files'][$file]) || ($row['sha256'] ?? null) !== $selected['files'][$file]) {
                    throw new RuntimeException('Catalog credit requires active own-code execution from the selected bytes: '.$method);
                }
            }
        }

        return [['repo' => $runtime === 'node' ? CatalogPackages::REPO : CatalogPackages::PHP_REPO, 'name' => $selected['name'],
            'ecosystem' => $runtime === 'node' ? 'npm' : 'packagist', 'version' => $selected['version'], 'reference' => $selected['commit']]];
    }

    private static function nodeExecution(string $directory, array $fixture): void
    {
        $files = glob($directory.'/coverage/*.json') ?: [];
        if ($files === [] || count($files) > (int) config('lab.catalog_http.max_coverage_files')) {
            throw new RuntimeException('The catalog Node host has no bounded native execution evidence.');
        }
        $prefix = str_replace('\\', '/', (string) realpath($fixture['dir'].'/node_modules/'.CatalogPackages::NAME)).'/';
        $required = ['syncPrice', 'pricingChanged', 'subscriptionCheckout', 'oneTimeCheckout'];
        $seen = [];
        foreach ($files as $file) {
            if (is_link($file) || filesize($file) > (int) config('lab.catalog_http.max_coverage_bytes')) {
                throw new RuntimeException('Catalog coverage exceeds its configured evidence bound.');
            }
            $coverage = json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR);
            foreach ($coverage['result'] ?? [] as $script) {
                if (! str_starts_with((string) ($script['url'] ?? ''), 'file://')) {
                    continue;
                }
                $path = preg_replace('#^/(?=[A-Za-z]:/)#', '', rawurldecode((string) parse_url($script['url'], PHP_URL_PATH)));
                if (! str_starts_with(strtolower($path), strtolower($prefix))) {
                    continue;
                }
                if (! isset($fixture['modules'][substr($path, strlen($prefix))])) {
                    throw new RuntimeException('Catalog execution names unverified modules.');
                }
                foreach ($script['functions'] ?? [] as $function) {
                    foreach ($function['ranges'] ?? [] as $range) {
                        if (($range['count'] ?? 0) > 0 && ($range['endOffset'] ?? 0) > ($range['startOffset'] ?? 0)) {
                            $seen[] = $function['functionName'] ?? '';
                        }
                    }
                }
            }
        }
        if (array_diff($required, $seen) !== []) {
            throw new RuntimeException('Loading or probing the catalog without measured sync and checkout execution earns no credit.');
        }
    }
}
