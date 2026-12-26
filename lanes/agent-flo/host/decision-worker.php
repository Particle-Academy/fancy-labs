<?php

declare(strict_types=1);

use AgentFlo\AgentFlo;
use AgentFlo\FloScope;
use AgentFlo\Refused;
use LabAgentFlo\Consumer;

$job = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$slot = $argv[2] ?? '';
if (! in_array($slot, ['a', 'b'], true) || ! in_array($job['actions'][$slot] ?? null, ['approve', 'reject'], true)) {
    throw new RuntimeException('Unknown decision-race slot or action.');
}
require $job['host'].'/vendor/autoload.php';
try {
    $app = Consumer::boot($job['host'], $job['runtime'], 'sqlite', $job['limits']['max_steps']);
    $app['db']->connection()->statement('PRAGMA busy_timeout = '.(int) $job['limits']['sqlite_busy_timeout_ms']);
    file_put_contents($job['dir'].'/'.$slot.'.ready', (string) getmypid(), LOCK_EX);
    $start = microtime(true);
    while (! is_file($job['dir'].'/release')) {
        if (microtime(true) - $start >= $job['limits']['race_timeout']) {
            throw new RuntimeException('The decision-race release barrier was not opened.');
        }
        usleep($job['limits']['race_poll_ms'] * 1000);
    }
    $scope = FloScope::fromArray($job['scope']);
    try {
        $proposals = $app->make(AgentFlo::class)->proposals();
        $result = $job['actions'][$slot] === 'approve'
            ? $proposals->approve($job['proposal'], $scope) : $proposals->reject($job['proposal'], $scope);
        $row = ['outcome' => 'decided', 'status' => $result->status];
    } catch (Refused $refused) {
        $row = ['outcome' => 'refused', 'reason' => $refused->reason];
    }
    file_put_contents($job['dir'].'/'.$slot.'.json', json_encode($row, JSON_THROW_ON_ERROR), LOCK_EX);
} catch (Throwable $error) {
    file_put_contents($job['dir'].'/'.$slot.'.json', json_encode(['outcome' => 'error', 'type' => get_class($error),
        'message' => $error->getMessage()], JSON_THROW_ON_ERROR), LOCK_EX);
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
    exit(1);
}
