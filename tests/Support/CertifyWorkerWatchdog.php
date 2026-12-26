<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use RuntimeException;

/** Bounded test protocol. Git/heartbeat messages never refresh its work clock. */
final class CertifyWorkerWatchdog
{
    private string $phase = 'readiness';

    private int $sequence = 0;

    private float $phaseSince;

    private float $lastAt;

    private ?float $workSince = null;

    private float $workSeconds = 0.0;

    private bool $contended = false;

    private bool $acquired = false;

    private bool $released = false;

    private bool $parentReleased = false;

    private ?int $commandExit = null;

    private ?int $pid = null;

    private ?string $lastGit = null;

    private ?string $gitInFlight = null;

    private bool $staged = false;

    public function __construct(
        private readonly string $worker,
        private readonly string $nonce,
        private readonly Closure $clock,
        private readonly bool $pause,
    ) {
        if (preg_match('/^[0-9a-z.-]+$/D', $worker) !== 1 || preg_match('/^[a-f0-9]{32}$/D', $nonce) !== 1) {
            throw new RuntimeException('Invalid worker protocol identity.');
        }
        $this->phaseSince = $this->lastAt = ($this->clock)();
    }

    public function ingest(array $message): void
    {
        if ($this->commandExit !== null || $this->phase === 'completed') {
            $this->protocolFailure('messages after command exit');
        }
        $keys = array_keys($message);
        sort($keys);
        if ($keys !== ['at', 'data', 'event', 'nonce', 'sequence', 'worker']
            || ($message['worker'] ?? null) !== $this->worker || ($message['nonce'] ?? null) !== $this->nonce
            || ($message['sequence'] ?? null) !== $this->sequence + 1 || ! is_string($message['event'])
            || ! is_array($message['data']) || (! is_int($message['at']) && ! is_float($message['at']))
            || ! is_finite((float) $message['at']) || $message['at'] < $this->lastAt
            || $message['at'] > ($this->clock)() + 0.001) {
            $this->protocolFailure('invalid identity, sequence, timestamp or shape');
        }
        $at = (float) $message['at'];
        $this->checkAt($at);
        $event = $message['event'];
        $data = $message['data'];
        $expectedData = match ($event) {
            'ready' => ['pid'], 'command-exit' => ['code'], 'git-start' => ['operation'],
            'git-finish' => ['code', 'operation'],
            'lock-request', 'lock-contended', 'lock-acquired', 'paused', 'resumed', 'lock-released' => [],
            default => null,
        };
        $dataKeys = array_keys($data);
        sort($dataKeys);
        if ($expectedData === null || $dataKeys !== $expectedData) {
            $this->protocolFailure('unknown event or fields');
        }
        switch ($event) {
            case 'ready':
                $this->requirePhase('readiness');
                if (! is_int($data['pid']) || $data['pid'] <= 0) {
                    $this->protocolFailure('invalid worker pid');
                }
                $this->pid = $data['pid'];
                $this->phase = 'preparation';
                $this->phaseSince = $at;
                break;
            case 'lock-request':
                $this->requirePhase('preparation');
                $this->phase = 'lock-wait';
                $this->phaseSince = $at;
                break;
            case 'lock-contended':
                $this->requirePhase('lock-wait');
                if ($this->contended) {
                    $this->protocolFailure('duplicate contention');
                }
                $this->contended = true;
                break;
            case 'lock-acquired':
                $this->requirePhase('lock-wait');
                $this->phase = 'own-work';
                $this->phaseSince = $at;
                $this->workSince = $at;
                $this->acquired = true;
                break;
            case 'paused':
                $this->requirePhase('own-work');
                if (! $this->pause || $this->staged || $this->released) {
                    $this->protocolFailure('unexpected staged pause');
                }
                $this->workSeconds += $at - $this->workSince;
                $this->workSince = null;
                $this->phase = 'paused';
                $this->phaseSince = $at;
                $this->staged = true;
                break;
            case 'resumed':
                $this->requirePhase('own-work');
                if (! $this->parentReleased || ! $this->pause || $this->released) {
                    $this->protocolFailure('resume without parent release');
                }
                $this->parentReleased = false;
                break;
            case 'lock-released':
                $this->requirePhase('own-work');
                if ($this->released || $this->parentReleased) {
                    $this->protocolFailure('duplicate lock release or missing resume acknowledgement');
                }
                $this->released = true;
                break;
            case 'command-exit':
                $this->requirePhase('own-work');
                if (! $this->released || $this->gitInFlight !== null || $this->commandExit !== null || ! is_int($data['code']) || $data['code'] !== 0) {
                    $this->protocolFailure('command did not complete after lock release');
                }
                $this->commandExit = 0;
                break;
            case 'git-start':
            case 'git-finish':
                if (! in_array($this->phase, ['preparation', 'own-work'], true)
                    || ! is_string($data['operation']) || preg_match('/^[a-z-]{1,32}$/D', $data['operation']) !== 1
                    || ($event === 'git-finish' && ! is_int($data['code']))) {
                    $this->protocolFailure('invalid Git progress');
                }
                if ($event === 'git-start') {
                    if ($this->gitInFlight !== null) {
                        $this->protocolFailure('overlapping Git operations');
                    }
                    $this->gitInFlight = $data['operation'];
                } else {
                    if ($this->gitInFlight !== $data['operation']) {
                        $this->protocolFailure('Git finish without its matching start');
                    }
                    $this->gitInFlight = null;
                }
                $this->lastGit = $data['operation'].($event === 'git-start' ? ' started' : ' exit '.$data['code']);
                break;
        }
        $this->sequence++;
        $this->lastAt = $at;
    }

    public function releaseHold(): void
    {
        $this->requirePhase('paused');
        $this->assertWithinBudget();
        $this->phase = 'own-work';
        $this->workSince = ($this->clock)();
        $this->parentReleased = true;
    }

    public function assertWithinBudget(): void
    {
        $this->checkAt(($this->clock)());
    }

    public function finish(int $exit): void
    {
        $this->assertWithinBudget();
        if ($exit !== 0 || $this->commandExit !== 0 || ! $this->released || $this->phase !== 'own-work'
            || ($this->pause && ! $this->staged)) {
            throw new RuntimeException('Worker did not complete its command/readback: '.json_encode($this->snapshot(), JSON_THROW_ON_ERROR));
        }
        $this->workSeconds = $this->ownSeconds(($this->clock)());
        $this->workSince = null;
        $this->phase = 'completed';
    }

    public function snapshot(): array
    {
        return ['worker' => $this->worker, 'pid' => $this->pid, 'phase' => $this->phase, 'sequence' => $this->sequence,
            'contended' => $this->contended, 'acquired' => $this->acquired, 'released' => $this->released,
            'own_work_seconds' => $this->ownSeconds(($this->clock)()), 'last_git' => $this->lastGit, 'git_in_flight' => $this->gitInFlight,
            'command_exit' => $this->commandExit];
    }

    private function ownSeconds(float $at): float
    {
        return $this->workSeconds + ($this->workSince === null ? 0.0 : max(0.0, $at - $this->workSince));
    }

    private function checkAt(float $at): void
    {
        $late = match ($this->phase) {
            'readiness', 'preparation' => $at - $this->phaseSince > 10,
            'lock-wait' => $at - $this->phaseSince > 30,
            'paused' => $at - $this->phaseSince > 15,
            'own-work' => $this->ownSeconds($at) > 30,
            default => false,
        };
        $name = $this->phase === 'paused' ? 'fixture-hold' : $this->phase;
        if ($this->pause && $this->phase === 'own-work' && ! $this->staged && $at - $this->phaseSince > 10) {
            $late = true;
            $name = 'staging';
        }
        if ($late) {
            throw new RuntimeException('Worker deadline in '.$name.': '.json_encode($this->snapshot(), JSON_THROW_ON_ERROR));
        }
    }

    private function requirePhase(string $expected): void
    {
        if ($this->phase !== $expected) {
            $this->protocolFailure('expected '.$expected.', observed '.$this->phase);
        }
    }

    private function protocolFailure(string $reason): never
    {
        throw new RuntimeException('Worker protocol refusal: '.$reason.'; '.json_encode($this->snapshot(), JSON_THROW_ON_ERROR));
    }
}
