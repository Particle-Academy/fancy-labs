<?php

declare(strict_types=1);

// Finite external HTTP consumer; contains observations, never the checker's expected answers.
$job = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$base = $job['base'];
$timeout = $job['request_timeout'];
$limit = $job['response_bytes'];
if (! is_string($base) || preg_match('#^http://127\.0\.0\.1:[0-9]+$#D', $base) !== 1 || ! is_int($timeout) || $timeout < 1 || ! is_int($limit) || $limit < 1) {
    throw new RuntimeException('Invalid FMS loopback consumer configuration.');
}
$request = static function (string $method, string $path, string $action) use ($job, $base, $timeout, $limit): array {
    $context = stream_context_create(['http' => ['method' => $method, 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "Accept: application/json\r\nX-Lab-Fms-Nonce: ".$job['nonce']."\r\nX-Lab-Fms-Action: ".$action."\r\n"]]);
    $stream = @fopen($base.$path, 'r', false, $context);
    if ($stream === false) {
        throw new RuntimeException('The FMS HTTP request failed: '.$action);
    }
    try {
        $body = stream_get_contents($stream, $limit + 1);
        $metadata = stream_get_meta_data($stream);
        if ($body === false || strlen($body) > $limit || $metadata['timed_out']) {
            throw new RuntimeException('The FMS HTTP response is incomplete or exceeds its configured bound: '.$action);
        }
        $status = null;
        $type = null;
        foreach ($metadata['wrapper_data'] ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            } elseif (stripos($line, 'Content-Type:') === 0) {
                $type = trim(substr($line, 13));
            }
        }

        return ['status' => $status, 'type' => $type, 'body' => $body];
    } finally {
        fclose($stream);
    }
};
$out = ['errors' => []];
try {
    $out['allowed'] = $request('GET', '/__fms/one/reports', 'allow-one');
    $out['denied'] = $request('GET', '/__fms/two/reports', 'deny-two');
    $out['quota'] = [$request('GET', '/__fms/one/quota', 'quota-one-0')];
    $out['consumed'] = [];
    for ($index = 1; $index <= 3; $index++) {
        $out['consumed'][] = $request('POST', '/__fms/one/consume', 'consume-one-'.$index);
        $out['quota'][] = $request('GET', '/__fms/one/quota', 'quota-one-'.$index);
    }
    $out['exhausted'] = $request('POST', '/__fms/one/consume', 'exhausted-one');
    $out['other_before'] = $request('GET', '/__fms/two/quota', 'quota-two-before');
    $out['other_consumed'] = $request('POST', '/__fms/two/consume', 'consume-two');
    $out['other_after'] = $request('GET', '/__fms/two/quota', 'quota-two-after');
    $out['first_after_other'] = $request('GET', '/__fms/one/quota', 'quota-one-after-other');
    $out['usage'] = $request('GET', '/__fms/one/usage', 'usage');
} catch (Throwable $error) {
    $out['errors'][] = $error::class.': '.$error->getMessage();
}
file_put_contents($job['out'], json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
exit($out['errors'] === [] ? 0 : 1);
