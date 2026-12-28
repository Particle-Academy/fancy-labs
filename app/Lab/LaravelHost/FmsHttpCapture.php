<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** One finite owned loopback server and an external HTTP client, with immutable run receipts. */
final class FmsHttpCapture
{
    private const FILES = ['fms-job.json', 'fms-result.json', 'fms-driver-exit.json', 'fms-execution.jsonl', 'fms-server.log',
        'fms-client.log', 'fms-migrate.log', 'fms-live-job.json', 'fms-live.json', 'host.sqlite', 'fms-storage'];

    public function execute(int $laneId, string $host, string $directory): array
    {
        $expected = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        if ($laneId < 1 || SafePaths::norm($directory) !== SafePaths::norm($expected)) {
            throw new RuntimeException('The FMS capture needs its own lane directory.');
        }
        foreach (self::FILES as $file) {
            if (file_exists($directory.'/'.$file) || is_link($directory.'/'.$file)) {
                throw new RuntimeException('Existing FMS receipts are preserved before any new process starts.');
            }
        }
        File::ensureDirectoryExists($expected);
        if ((new SafePaths(dirname($expected)))->contained($directory) === null) {
            throw new RuntimeException('The FMS capture needs its own lane directory.');
        }
        $selected = FmsHttpCandidate::selected();
        FmsHttpCandidate::verify($host, $selected);
        $sources = FmsHttpUsage::sources();
        FmsHttpUsage::verifySource($host, $sources);
        $bounds = [];
        foreach (['timeout' => 300, 'fms_startup_timeout' => 60, 'fms_request_timeout' => 20, 'fms_receipt_bytes' => 1048576,
            'fms_trace_bytes' => 1048576, 'fms_trace_records' => 512] as $key => $default) {
            $bounds[$key] = (int) config('lab.laravel_host.'.$key, $default);
            if ($bounds[$key] < 1) {
                throw new RuntimeException('Invalid FMS configured bound: '.$key);
            }
        }
        $nonce = bin2hex(random_bytes(32));
        $job = ['schema' => 'flabs.fms-job.v1', 'lane_id' => $laneId, 'host' => $host, 'selected' => $selected, 'nonce' => $nonce,
            'source_hashes' => $sources, 'trace_records' => $bounds['fms_trace_records']];
        $claim = fopen($directory.'/fms-job.json', 'x');
        if ($claim === false) {
            throw new RuntimeException('Existing FMS job is preserved.');
        }
        try {
            $json = json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (fwrite($claim, $json) !== strlen($json)) {
                throw new RuntimeException('Cannot write the original FMS job.');
            }
        } finally {
            fclose($claim);
        }
        foreach (['app/private', 'app/public', 'logs', 'framework/cache/data', 'framework/sessions', 'framework/views'] as $sub) {
            File::ensureDirectoryExists($directory.'/fms-storage/'.$sub);
        }
        File::put($directory.'/host.sqlite', '');
        File::put($directory.'/fms-execution.jsonl', '');
        $result = ['schema' => 'flabs.fms-http.v1', 'complete' => false, 'driver_exit' => 1, 'errors' => [], 'live' => [],
            'job_sha256' => hash_file('sha256', $directory.'/fms-job.json')];
        $php = (string) config('lab.kit_site.php');
        $server = null;
        try {
            $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            if ($socket === false) {
                throw new RuntimeException('Cannot allocate an FMS loopback port.');
            }
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            $base = 'http://'.$address;
            $env = KitProcessEnv::make($directory.'/host.sqlite', ['APP_URL' => $base, 'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'LARAVEL_STORAGE_PATH' => $directory.'/fms-storage', 'LAB_FMS_NONCE' => $nonce, 'LAB_FMS_TRACE' => $directory.'/fms-execution.jsonl',
                'LAB_FMS_TRACE_BYTES' => (string) $bounds['fms_trace_bytes'], 'LAB_FMS_TRACE_RECORDS' => (string) $bounds['fms_trace_records'],
                'FLABS_REPORT_LAB_ERRORS' => 'false', 'FLABS_FILE_LEARNINGS' => 'false']);
            foreach ([['migrate', '--force', '--no-interaction'], ['db:seed', '--force', '--no-interaction', '--class=LiveServeSeeder']] as $args) {
                $process = new Process([$php, 'artisan', ...$args], $host, $env, null, $bounds['timeout']);
                $process->run();
                File::append($directory.'/fms-migrate.log', implode(' ', $args).' exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput()."\n");
                if (! $process->isSuccessful()) {
                    throw new RuntimeException('FMS host preparation failed; see fms-migrate.log.');
                }
            }
            $server = new Process([$php, '-S', $address, '-t', $host.'/public', $host.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'],
                $host.'/public', $env, null, null);
            $server->start();
            $deadline = microtime(true) + $bounds['fms_startup_timeout'];
            $up = [];
            do {
                $up = $this->get($base.'/up', $bounds['fms_request_timeout'], $bounds['fms_receipt_bytes']);
                if (($up['status'] ?? null) !== null || ! $server->isRunning()) {
                    break;
                }
                usleep(100_000);
            } while (microtime(true) < $deadline);
            $result['host_boots'] = ['status' => $up['status'] ?? null, 'health_page' => (json_decode($up['body'] ?? '', true)['status'] ?? null) === 'up'];
            if (($up['status'] ?? null) !== 200) {
                throw new RuntimeException('FMS host did not become healthy; see fms-server.log.');
            }
            $visible = $this->get($base.'/__fms/visible', $bounds['fms_request_timeout'], $bounds['fms_receipt_bytes']);
            $fixture = json_decode($visible['body'] ?? '', true);
            $result['fixture_visible'] = $visible['status'] === 200 && ($fixture['fixture'] ?? null) === 'fms-owned-database' && ($fixture['subjects'] ?? null) === 2;
            $result['versions'] = is_array($fixture) ? array_intersect_key($fixture, array_flip(['name', 'installed', 'version'])) : [];
            $liveJob = ['base' => $base, 'nonce' => $nonce, 'request_timeout' => $bounds['fms_request_timeout'],
                'response_bytes' => $bounds['fms_receipt_bytes'], 'out' => $directory.'/fms-live.json'];
            File::put($directory.'/fms-live-job.json', json_encode($liveJob, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $client = new Process([$php, base_path('lanes/laravel-host/laravel-fms/live.php'), $directory.'/fms-live-job.json'],
                base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, $bounds['timeout']);
            $client->run();
            File::put($directory.'/fms-client.log', 'exit '.var_export($client->getExitCode(), true)."\n".$client->getOutput().$client->getErrorOutput());
            $live = FmsHttpCandidate::read($directory.'/fms-live.json');
            $result['live'] = $live;
            if (! $client->isSuccessful() || ($live['errors'] ?? null) !== []) {
                throw new RuntimeException('FMS HTTP client did not finish cleanly; see fms-client.log and fms-live.json.');
            }
            $result['execution'] = FmsHttpExecution::verify(FmsHttpUsage::events($directory.'/fms-execution.jsonl'), $host, $selected, $nonce, $bounds['fms_trace_records']);
            FmsHttpCandidate::verify($host, $selected);
            FmsHttpUsage::verifySource($host, $sources);
            $result['driver_exit'] = 0;
            $result['complete'] = true;
        } catch (Throwable $error) {
            $result['errors'][] = $error::class.': '.$error->getMessage();
        } finally {
            if ($server !== null) {
                $server->stop(3);
                File::put($directory.'/fms-server.log', $server->getOutput().$server->getErrorOutput());
            }
        }
        File::put($directory.'/fms-result.json', json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        File::put($directory.'/fms-driver-exit.json', json_encode(['exit' => $result['driver_exit'],
            'result_sha256' => hash_file('sha256', $directory.'/fms-result.json'),
            'trace_sha256' => hash_file('sha256', $directory.'/fms-execution.jsonl')], JSON_THROW_ON_ERROR));

        return ['result' => $result, 'exit' => $result['driver_exit']];
    }

    private function get(string $url, int $timeout, int $limit): array
    {
        $context = stream_context_create(['http' => ['header' => "Accept: application/json\r\n", 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => $timeout]]);
        $body = @file_get_contents($url, false, $context, 0, $limit + 1);
        $status = null;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            }
        }
        if ($body !== false && strlen($body) > $limit) {
            throw new RuntimeException('FMS HTTP probe exceeds its configured byte bound.');
        }

        return ['status' => $status, 'body' => $body === false ? '' : $body];
    }
}
