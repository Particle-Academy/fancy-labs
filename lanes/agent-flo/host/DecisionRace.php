<?php

declare(strict_types=1);

namespace LabAgentFlo;

use AgentFlo\FloScope;
use FancyFlow\Laravel\Models\Workflow;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Two real SQLite connections rendezvous before either decides the same row. */
final class DecisionRace
{
    public static function valid(array $rows, int $writes): bool
    {
        $winners = array_values(array_filter($rows, static fn (array $row): bool => ($row['outcome'] ?? null) === 'decided'));
        $losers = array_values(array_filter($rows, static fn (array $row): bool => ($row['outcome'] ?? null) === 'refused'
            && ($row['reason'] ?? null) === 'not_open'));
        if (count($rows) !== 2 || count($winners) !== 1 || count($losers) !== 1) {
            return false;
        }

        return match ($winners[0]['status'] ?? null) {
            'approved' => $writes === 1,
            'rejected' => $writes === 0,
            default => false,
        };
    }

    public static function run(string $host, string $runtime, string $proposal, FloScope $person, array $actions, array $limits): array
    {
        if (count($actions) !== 2 || array_diff($actions, ['approve', 'reject']) !== []
            || min($limits['race_timeout'], $limits['race_poll_ms'], $limits['sqlite_busy_timeout_ms']) < 1) {
            throw new RuntimeException('Invalid agent-flo decision-race configuration.');
        }
        $dir = $runtime.'/race-'.bin2hex(random_bytes(6));
        if (! mkdir($dir, 0777, true)) {
            throw new RuntimeException('Cannot create the private decision-race directory.');
        }
        $job = ['host' => $host, 'runtime' => $runtime, 'proposal' => $proposal, 'scope' => $person->toArray(),
            'actions' => array_combine(['a', 'b'], $actions), 'limits' => $limits, 'dir' => $dir];
        file_put_contents($dir.'/job.json', json_encode($job, JSON_THROW_ON_ERROR));
        $before = Workflow::query()->count();
        $processes = [];
        $start = microtime(true);
        try {
            foreach (['a', 'b'] as $slot) {
                $process = new Process([PHP_BINARY, __DIR__.'/decision-worker.php', $dir.'/job.json', $slot], $runtime, null,
                    null, (float) $limits['race_timeout']);
                $process->start();
                $processes[$slot] = $process;
            }
            $released = false;
            do {
                foreach ($processes as $process) {
                    $process->checkTimeout();
                }
                if (! $released && is_file($dir.'/a.ready') && is_file($dir.'/b.ready')) {
                    file_put_contents($dir.'/release', 'go', LOCK_EX);
                    $released = true;
                }
                if (microtime(true) - $start >= $limits['race_timeout']) {
                    throw new RuntimeException('The controlled decision barrier timed out; evidence: '.$dir.'.');
                }
                usleep($limits['race_poll_ms'] * 1000);
            } while (array_filter($processes, static fn (Process $process): bool => $process->isRunning()) !== []);
            $rows = [];
            foreach ($processes as $slot => $process) {
                file_put_contents($dir.'/'.$slot.'.log', $process->getOutput().$process->getErrorOutput());
                $file = $dir.'/'.$slot.'.json';
                $row = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;
                if (! $released || $process->getExitCode() !== 0 || ! is_array($row)) {
                    throw new RuntimeException('A decision-race worker failed; evidence: '.$dir.'.');
                }
                $rows[] = $row;
            }
            $writes = Workflow::query()->count() - $before;
            if (! self::valid($rows, $writes)) {
                throw new RuntimeException('Concurrent agent-flo decisions did not have one winner and the exact write count; evidence: '.$dir.'.');
            }

            return ['backend' => 'sqlite', 'independent_connections' => 2, 'actions' => $actions,
                'barrier_released' => $released, 'rows' => $rows, 'writes' => $writes];
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }
    }
}
