<?php

declare(strict_types=1);

namespace App\Lab\NativeUi;

use Illuminate\Support\Facades\Http;
use JsonException;
use Throwable;

/** A previous green commit or an older green run cannot replace the selected evidence. */
final class NativeDeviceProof
{
    public const WORKFLOW = '.github/workflows/device.yml';

    /** Public API only: no token, retry, cache or fallback to another commit. */
    public static function fetch(string $commit): array
    {
        $records = [];
        $timeout = (int) config('lab.native_ui.device_timeout', 15);
        $bytes = (int) config('lab.native_ui.device_response_bytes', 1048576);
        $runLimit = (int) config('lab.native_ui.device_max_runs', 20);
        $jobLimit = (int) config('lab.native_ui.device_max_jobs', 20);
        $failure = static fn (string $outcome, string $reason): array => ['outcome' => $outcome, 'reason' => $reason, 'classification' => $outcome === 'unknown' ? 'unknown' : 'not_proven',
            'repository' => NativePackages::GITHUB, 'commit' => $commit, 'run' => null, 'jobs' => []];
        if (preg_match('/^[0-9a-f]{40}$/D', $commit) !== 1 || $timeout < 1 || $bytes < 1 || $runLimit < 1 || $runLimit > 100 || $jobLimit < 2 || $jobLimit > 100) {
            return $failure('fail', 'Invalid device evidence configuration or commit.') + ['responses' => []];
        }
        $request = static function (string $path, array $query) use (&$records, $timeout, $bytes, $failure): array {
            try {
                $response = Http::withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'Fancy-labs-native-reference'])
                    ->timeout($timeout)->connectTimeout($timeout)->withoutRedirecting()
                    ->withOptions(['stream' => true, 'read_timeout' => $timeout])
                    ->get('https://api.github.com/repos/'.NativePackages::GITHUB.'/'.$path, $query);
                $stream = $response->toPsrResponse()->getBody();
                $body = '';
                while (! $stream->eof() && strlen($body) <= $bytes) {
                    $chunk = $stream->read(min(8192, $bytes + 1 - strlen($body)));
                    if ($chunk === '') {
                        break;
                    }
                    $body .= $chunk;
                }
                $stream->close();
                $records[] = ['path' => $path, 'status' => $response->status(), 'bytes' => strlen($body), 'sha256' => hash('sha256', $body)];
                if (strlen($body) > $bytes) {
                    return ['error' => $failure('fail', 'GitHub device evidence exceeds its configured response bound.')];
                }
                if ($response->status() === 404) {
                    return ['error' => $failure('fail', 'The required device workflow or job inventory is missing.')];
                }
                if ($response->status() !== 200) {
                    return ['error' => $failure('unknown', 'GitHub device evidence is unavailable (HTTP '.$response->status().').')];
                }
                $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($data)) {
                    return ['error' => $failure('unknown', 'GitHub returned unverifiable device evidence.')];
                }

                return ['data' => $data];
            } catch (JsonException) {
                return ['error' => $failure('unknown', 'GitHub returned malformed device evidence.')];
            } catch (Throwable) {
                return ['error' => $failure('unknown', 'GitHub device evidence could not be reached.')];
            }
        };
        $runs = $request('actions/workflows/device.yml/runs', ['head_sha' => $commit, 'per_page' => $runLimit]);
        if (isset($runs['error'])) {
            return $runs['error'] + ['responses' => $records];
        }
        $initial = self::assess($runs['data'], ['total_count' => 0, 'jobs' => []], $commit);
        if ($initial['run'] === null) {
            return $initial + ['responses' => $records];
        }
        if (($initial['run']['status'] ?? null) !== 'completed') {
            $initial['reason'] = 'The latest device attempt is not proven: workflow '.($initial['run']['status'] ?? 'status missing').'.';

            return $initial + ['responses' => $records];
        }
        $jobs = $request('actions/runs/'.$initial['run']['id'].'/jobs', ['per_page' => $jobLimit, 'filter' => 'latest']);
        if (isset($jobs['error'])) {
            return array_replace($jobs['error'], ['run' => $initial['run'], 'responses' => $records]);
        }

        return self::assess($runs['data'], $jobs['data'], $commit) + ['responses' => $records];
    }

    public static function assess(array $runs, array $jobs, string $commit): array
    {
        $proof = ['outcome' => 'fail', 'classification' => 'not_proven', 'reason' => 'No complete device evidence for the selected commit.',
            'repository' => NativePackages::GITHUB, 'commit' => $commit, 'run' => null, 'jobs' => []];
        $inventory = $runs['workflow_runs'] ?? null;
        $runLimit = (int) config('lab.native_ui.device_max_runs', 20);
        $jobLimit = (int) config('lab.native_ui.device_max_jobs', 20);
        if (preg_match('/^[0-9a-f]{40}$/D', $commit) !== 1 || $runLimit < 1 || $jobLimit < 2
            || ! is_array($inventory) || ! array_is_list($inventory) || count($inventory) > $runLimit) {
            return $proof;
        }
        $selected = array_values(array_filter($inventory, static fn (mixed $run): bool => is_array($run)
            && ($run['head_sha'] ?? null) === $commit && ($run['path'] ?? null) === self::WORKFLOW && is_int($run['id'] ?? null) && $run['id'] > 0));
        if ($selected === []) {
            return $proof;
        }
        usort($selected, static fn (array $left, array $right): int => $right['id'] <=> $left['id']);
        $run = $selected[0];
        $url = 'https://github.com/'.NativePackages::GITHUB.'/actions/runs/'.$run['id'];
        if (! is_string($run['repository']['full_name'] ?? null) || strtolower($run['repository']['full_name']) !== strtolower(NativePackages::GITHUB)
            || ($run['html_url'] ?? null) !== $url || ! is_int($run['run_attempt'] ?? null) || $run['run_attempt'] < 1) {
            $proof['reason'] = 'Device evidence names another repository or address.';

            return $proof;
        }
        $proof['run'] = ['id' => $run['id'], 'url' => $url, 'commit' => $commit, 'workflow' => self::WORKFLOW,
            'status' => $run['status'] ?? null, 'conclusion' => $run['conclusion'] ?? null, 'attempt' => $run['run_attempt'] ?? null];
        $list = $jobs['jobs'] ?? null;
        if (! is_array($list) || ! array_is_list($list) || ! is_int($jobs['total_count'] ?? null)
            || $jobs['total_count'] !== count($list) || count($list) > $jobLimit) {
            $proof['reason'] = 'The device job inventory is absent, truncated or exceeds its bound.';

            return $proof;
        }
        $required = [];
        foreach ($list as $job) {
            if (! is_array($job) || ! is_int($job['id'] ?? null) || $job['id'] < 1 || ($job['run_id'] ?? null) !== $run['id'] || ! is_string($job['name'] ?? null)) {
                $proof['reason'] = 'A device job belongs to another run or is malformed.';

                return $proof;
            }
            if (! in_array($job['name'], ['android', 'ios'], true)) {
                continue;
            }
            if (isset($required[$job['name']])) {
                $proof['reason'] = 'A required device job is repeated.';

                return $proof;
            }
            $required[$job['name']] = ['id' => $job['id'], 'run_id' => $job['run_id'], 'name' => $job['name'],
                'status' => $job['status'] ?? null, 'conclusion' => $job['conclusion'] ?? null,
                'attempt' => $job['run_attempt'] ?? null, 'started' => is_array($job['steps'] ?? null) ? $job['steps'] !== [] : null];
        }
        ksort($required);
        $proof['jobs'] = array_values($required);
        if (array_keys($required) !== ['android', 'ios']) {
            $proof['reason'] = 'Both android and ios device jobs are required.';

            return $proof;
        }
        foreach ($required as $job) {
            if ($job['status'] !== 'completed' || $job['conclusion'] !== 'success') {
                $neverRan = $job['started'] === false;
                $notProven = $neverRan || $job['status'] !== 'completed' || in_array($job['conclusion'], [null, 'cancelled', 'skipped'], true);
                $proof['classification'] = $notProven ? 'not_proven' : 'failed_test';
                $proof['reason'] = $neverRan ? $job['name'].' device evidence is not proven: no runner executed any step.'
                    : ($notProven ? $job['name'].' device evidence is not proven: the job is unfinished, cancelled or skipped.'
                        : $job['name'].' device tests did not succeed.');

                return $proof;
            }
        }
        if (($run['status'] ?? null) !== 'completed' || ($run['conclusion'] ?? null) !== 'success') {
            $proof['reason'] = 'The latest exact-commit device workflow did not finish successfully.';

            return $proof;
        }

        return array_replace($proof, ['outcome' => 'pass', 'classification' => 'passed', 'reason' => 'The exact package commit passed both device jobs.']);
    }
}
