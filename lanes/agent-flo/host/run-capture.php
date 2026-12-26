<?php

declare(strict_types=1);

use LabAgentFlo\NativeCapture;

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, flags: JSON_THROW_ON_ERROR);
$runDir = $job['run_dir'] ?? null;
if (! is_string($runDir) || ! is_dir($runDir) || is_link($runDir)) {
    throw new RuntimeException('The agent-flo driver needs its own existing run directory.');
}
$output = $runDir.'/agent-flo-result.json';
if (file_exists($output)) {
    throw new RuntimeException('An agent-flo result already exists; it will not be overwritten.');
}
try {
    foreach (['max_steps', 'max_responses', 'max_result_bytes', 'max_evidence_bytes', 'race_timeout', 'race_poll_ms', 'sqlite_busy_timeout_ms'] as $limit) {
        if (! is_int($job['limits'][$limit] ?? null) || $job['limits'][$limit] < 1) {
            throw new RuntimeException('Invalid agent-flo driver bound: '.$limit.'.');
        }
    }
    require $job['host'].'/vendor/autoload.php';
    $captures = [];
    $attempts = 0;
    $requestBytes = 0;
    foreach (['memory', 'sqlite'] as $backend) {
        $runtime = $runDir.'/'.$backend;
        if (! mkdir($runtime, 0777, true)) {
            throw new RuntimeException('Cannot create the independent agent-flo backend directory.');
        }
        $captures[$backend] = (new NativeCapture($job['host'], $runtime, $backend, $job['limits'], $job['candidate']))->run();
        $attempts += $captures[$backend]['http_attempts'];
        $requestBytes += $captures[$backend]['request_bytes'];
        if ($attempts > $job['limits']['max_responses'] || $requestBytes > $job['limits']['max_evidence_bytes']) {
            throw new RuntimeException('The combined native matrix exceeds its configured transport bounds.');
        }
    }
    $matrix = ['schema' => 'agent-flo-matrix-v1', 'captures' => $captures, 'http_attempts' => $attempts,
        'request_bytes' => $requestBytes, 'external_model_calls' => 0, 'cost_usd' => 0];
    $bytes = json_encode($matrix, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    if (strlen($bytes) > $job['limits']['max_evidence_bytes']) {
        throw new RuntimeException('The native matrix exceeds the configured evidence byte bound.');
    }
    if (file_put_contents($output, $bytes, LOCK_EX) !== strlen($bytes)) {
        throw new RuntimeException('Cannot preserve the complete native matrix.');
    }
    echo json_encode(['schema' => $matrix['schema'], 'http_attempts' => $attempts,
        'request_bytes' => $requestBytes, 'evidence_bytes' => strlen($bytes), 'external_model_calls' => 0], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    file_put_contents($runDir.'/agent-flo-error.json', json_encode(['candidate_credit' => false, 'type' => get_class($error),
        'message' => $error->getMessage(), 'external_model_calls' => 0], JSON_THROW_ON_ERROR)."\n");
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
    exit(1);
}
