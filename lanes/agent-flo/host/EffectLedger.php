<?php

declare(strict_types=1);

namespace LabAgentFlo;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobQueued;
use RuntimeException;

/** Actual effects, sampled at every native API/model boundary, including the first. */
final class EffectLedger
{
    public const METRICS = ['proposals', 'delegations', 'threads', 'tasks', 'jobs', 'messages', 'outcome_rows', 'outcomes', 'flow_creates', 'flow_saves'];

    private Application $app;

    private int $jobs = 0;

    private int $creates = 0;

    private int $saves = 0;

    private array $steps = [];

    public function attach(Application $app): void
    {
        $this->app = $app;
        $app->make(Dispatcher::class)->pipeThrough([function ($job, callable $next): mixed {
            $this->jobs++;

            return $next($job);
        }]);
        $app['events']->listen(JobQueued::class, function (): void {
            $this->jobs++;
        });
    }

    public function wrote(string $operation): void
    {
        match ($operation) {
            'create' => $this->creates++,
            'save' => $this->saves++,
            default => throw new RuntimeException('Unknown measured flow operation.'),
        };
    }

    public function snapshot(): array
    {
        $db = $this->app['db'];
        $outcomeRows = 0;
        $outcomes = 0;
        foreach ($db->table('harness_thread_messages')->where('type', 'tool_result')->select('payload')->cursor() as $row) {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $results = $payload['tool_results'] ?? [];
            if (! is_array($results)) {
                throw new RuntimeException('Malformed native message outcomes.');
            }
            $outcomes += count($results);
            $outcomeRows += $results === [] ? 0 : 1;
        }

        return ['proposals' => $db->table('flo_proposals')->count(),
            'delegations' => $db->table('flo_delegations')->count(),
            'threads' => $db->table('harness_threads')->count(),
            // A native subagent task is its linked child thread; no task/job table exists here.
            'tasks' => $db->table('harness_threads')->whereNotNull('parent_thread_id')->count(),
            'jobs' => $this->jobs, 'messages' => $db->table('harness_thread_messages')->count(),
            'outcome_rows' => $outcomeRows, 'outcomes' => $outcomes,
            'flow_creates' => $this->creates, 'flow_saves' => $this->saves];
    }

    public static function valid(array $step): bool
    {
        if (! is_string($step['phase'] ?? null) || $step['phase'] === '') {
            return false;
        }
        foreach (['before', 'after', 'expected'] as $part) {
            if (! is_array($step[$part] ?? null) || array_keys($step[$part]) !== self::METRICS) {
                return false;
            }
            foreach ($step[$part] as $value) {
                if (! is_int($value) || $value < 0) {
                    return false;
                }
            }
        }
        foreach (self::METRICS as $metric) {
            if ($step['after'][$metric] - $step['before'][$metric] !== $step['expected'][$metric]) {
                return false;
            }
        }

        return true;
    }

    public function expect(string $phase, array $before, array $changes = []): void
    {
        if (array_diff(array_keys($changes), self::METRICS) !== []) {
            throw new RuntimeException('Unknown native effect metric.');
        }
        $step = ['phase' => $phase, 'before' => $before, 'after' => $this->snapshot(),
            'expected' => array_replace(array_fill_keys(self::METRICS, 0), $changes)];
        $this->steps[] = $step;
        if (! self::valid($step)) {
            $file = $this->app->basePath('effect-failure.json');
            if (! file_exists($file)) {
                file_put_contents($file, json_encode($step, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n", LOCK_EX);
            }
            throw new RuntimeException('Agent-flo exact effects failed at '.$phase.'; see '.$file.'.');
        }
    }

    public function perform(string $phase, array $changes, callable $action): mixed
    {
        $before = $this->snapshot();
        try {
            return $action();
        } finally {
            $this->expect($phase, $before, $changes);
        }
    }

    public function steps(): array
    {
        return $this->steps;
    }
}
