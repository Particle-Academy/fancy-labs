<?php

declare(strict_types=1);

namespace App\Lab\TradingCore;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class TradingCoreUsage
{
    public static function collect(array $summary): array
    {
        $directory = $summary['run_dir'] ?? null;
        $lane = $summary['lane_id'] ?? null;
        if (! is_string($directory) || ! is_int($lane) || realpath($directory) === false
            || realpath($directory) !== realpath(rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$lane)) {
            throw new RuntimeException('Trading usage needs its own original execution receipt, not package metadata.');
        }
        $network = $directory.'/trading-core-network.log';
        clearstatcache(true, $network);
        if (is_link($network) || ! is_file($network) || filesize($network) !== 0) {
            throw new RuntimeException('Trading usage has a missing network guard receipt or a recorded network attempt.');
        }
        $job = self::read($directory.'/trading-core-job.json');
        $result = self::read($directory.'/trading-core-result.json');
        $finished = self::read($directory.'/trading-core-driver-exit.json');
        $fixture = $job['fixture'] ?? [];
        if (($job['lane_id'] ?? null) !== $lane || ($summary['trading_fixture'] ?? null) !== $fixture
            || ($fixture['dir'] ?? null) !== $directory.'/fixture'
            || ($summary['driver_exit'] ?? null) !== 0 || ($finished['exit'] ?? null) !== 0
            || ($finished['result_sha256'] ?? null) !== hash_file('sha256', $directory.'/trading-core-result.json')
            || ($result['job_sha256'] ?? null) !== hash_file('sha256', $directory.'/trading-core-job.json')) {
            throw new RuntimeException('Trading usage is missing its completed original consumer receipts.');
        }
        TradingCoreFixture::verify($fixture);
        self::execution($result, $fixture);
        if (TradingCoreChecks::evaluate($result, 0)['failures'] !== []) {
            return [];
        }
        $candidate = $fixture['candidate'];

        return [['repo' => TradingCorePackages::REPO, 'name' => TradingCorePackages::NAME,
            'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }

    public static function execution(array $result, array $fixture): void
    {
        $package = realpath($fixture['dir'].'/node_modules/'.TradingCorePackages::NAME);
        $loaded = $result['loaded_path'] ?? null;
        $prefix = $package === false ? '' : str_replace('\\', '/', $package).'/';
        $normal = is_string($loaded) ? str_replace('\\', '/', $loaded) : '';
        $relative = str_starts_with($normal, $prefix) ? substr($normal, strlen($prefix)) : '';
        if ($package === false || ! is_string($loaded) || realpath($loaded) !== $loaded
            || ! isset($fixture['candidate']['files'][$relative])
            || ($result['loaded_sha256'] ?? null) !== $fixture['candidate']['files'][$relative]) {
            throw new RuntimeException('The trading public import did not load selected candidate bytes.');
        }
        $measurement = $result['measurement'] ?? [];
        $sources = $measurement['sources'] ?? null;
        if (($measurement['schema'] ?? null) !== 'v8-functions-v2' || ($measurement['phase'] ?? null) !== 'trading-core'
            || ($measurement['packages'] ?? null) !== [TradingCorePackages::NAME] || ! is_array($sources) || $sources === []
            || ($measurement['files'] ?? null) !== count($sources) || count($sources) > (int) config('lab.trading_core.max_sources')) {
            throw new RuntimeException('Trading usage has no bounded run-window own-execution evidence.');
        }
        $executed = [];
        foreach ($sources as $source) {
            $path = $source['path'] ?? null;
            $owner = $source['package_root'] ?? null;
            $normal = is_string($path) ? str_replace('\\', '/', $path) : '';
            $relative = str_starts_with($normal, $prefix) ? substr($normal, strlen($prefix)) : '';
            if (($source['package'] ?? null) !== TradingCorePackages::NAME || ! is_string($path) || realpath($path) !== $path
                || ! is_string($owner) || realpath($owner) !== $package || ! is_file($path)
                || ! isset($fixture['candidate']['files'][$relative])
                || ($source['sha256'] ?? null) !== $fixture['candidate']['files'][$relative]
                || hash_file('sha256', $path) !== $source['sha256'] || ! is_array($source['functions'] ?? null)
                || count($source['functions']) > (int) config('lab.trading_core.max_functions')) {
                throw new RuntimeException('The trading profile names unverified bytes or exceeds its configured bounds.');
            }
            $length = intdiv(strlen(mb_convert_encoding(File::get($path), 'UTF-16LE', 'UTF-8')), 2);
            foreach ($source['functions'] as $function) {
                if (is_string($function['name'] ?? null) && $function['name'] !== '' && is_int($function['count'] ?? null) && $function['count'] > 0
                    && is_int($function['start'] ?? null) && is_int($function['end'] ?? null)
                    && $function['start'] >= 0 && $function['end'] > $function['start'] && $function['end'] <= $length) {
                    $executed[$function['name']] = true;
                }
            }
        }
        foreach (['parseDecimal', 'formatDecimal', 'submittable', 'approve', 'newOrder', 'applyEvent', 'markExecutable',
            'impliedAvgPx', 'isReconciliationBreak', 'emptyPosition', 'applyFill', 'averagePrice', 'unrealised'] as $method) {
            if (! isset($executed[$method])) {
                throw new RuntimeException('Trading usage never measured '.$method.' from the selected candidate. Imports and version probes earn no credit.');
            }
        }
    }

    private static function read(string $path): array
    {
        clearstatcache(true, $path);
        if (is_link($path) || ! is_file($path) || filesize($path) > (int) config('lab.trading_core.max_result_bytes')) {
            throw new RuntimeException('A trading receipt is missing, linked or exceeds its configured bound.');
        }
        $value = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new RuntimeException('A trading receipt is not an object.');
        }

        return $value;
    }
}
