<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/** Private fixture telemetry; never autoloaded by a production entry point. */
final class CertifyWorkerProtocol
{
    private static ?self $active = null;

    private int $sequence = 0;

    private array $locks = [];

    private mixed $output;

    private function __construct(
        private readonly string $root,
        private readonly string $worker,
        private readonly string $nonce,
        private readonly bool $brokenLock,
    ) {
        $this->output = fopen($root.'/protocol-'.$worker.'.jsonl', 'x+b');
        if ($this->output === false) {
            throw new RuntimeException('Cannot create the private worker protocol.');
        }
    }

    public static function start(string $root, string $worker, mixed $nonce, mixed $brokenLock = false): void
    {
        $testing = realpath(storage_path('framework/testing'));
        $real = realpath($root);
        if (getenv('APP_ENV') !== 'testing' || $testing === false || $real === false
            || ! str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $testing).'/')
            || preg_match('/^[0-9a-z.-]+$/D', $worker) !== 1 || ! is_string($nonce)
            || preg_match('/^[a-f0-9]{32}$/D', $nonce) !== 1 || ! is_bool($brokenLock) || self::$active !== null) {
            throw new RuntimeException('Invalid private certificate worker protocol.');
        }
        self::$active = new self($real, $worker, $nonce, $brokenLock);
        self::emit('ready', ['pid' => getmypid()]);
    }

    public static function emit(string $event, array $data = []): void
    {
        $self = self::$active ?? throw new RuntimeException('Private worker protocol is not initialized.');
        $bytes = json_encode(['nonce' => $self->nonce, 'worker' => $self->worker, 'sequence' => ++$self->sequence,
            'at' => hrtime(true) / 1e9, 'event' => $event, 'data' => $data], JSON_THROW_ON_ERROR)."\n";
        if (fwrite($self->output, $bytes) !== strlen($bytes) || ! fflush($self->output)) {
            throw new RuntimeException('Cannot record the worker phase.');
        }
    }

    /** Every positive call delegates the actual native lock; only the negative twin bypasses it. */
    public static function flock(mixed $stream, int $operation, ?int &$wouldBlock): bool
    {
        $self = self::$active ?? throw new RuntimeException('Private worker protocol is not initialized.');
        $uri = str_replace('\\', '/', stream_get_meta_data($stream)['uri']);
        if ($uri !== str_replace('\\', '/', $self->root.'/clone.lock') || ! in_array($operation, [LOCK_EX | LOCK_NB, LOCK_UN], true)) {
            throw new RuntimeException('Unexpected lock in the private certificate worker.');
        }
        $key = (int) $stream;
        if ($operation === LOCK_UN) {
            $result = $self->brokenLock ? true : \flock($stream, $operation, $wouldBlock);
            if (($self->locks[$key]['acquired'] ?? false) && $result) {
                self::emit('lock-released');
            }
            unset($self->locks[$key]);

            return $result;
        }
        if (! isset($self->locks[$key])) {
            $self->locks[$key] = ['acquired' => false, 'contended' => false];
            self::emit('lock-request');
        }
        $result = $self->brokenLock ? true : \flock($stream, $operation, $wouldBlock);
        if ($result) {
            self::emit('lock-acquired');
            $self->locks[$key]['acquired'] = true;
        } elseif (! $self->locks[$key]['contended']) {
            self::emit('lock-contended');
            $self->locks[$key]['contended'] = true;
        }

        return $result;
    }

    public static function gitOperation(array $command): string
    {
        if (strtolower(pathinfo((string) ($command[0] ?? ''), PATHINFO_FILENAME)) !== 'git') {
            throw new RuntimeException('Unexpected process in the private certificate worker.');
        }
        for ($index = 1; $index < count($command); $index++) {
            if ($command[$index] === '-c') {
                $index++;

                continue;
            }
            if (str_starts_with((string) $command[$index], '--git-dir=')
                || str_starts_with((string) $command[$index], '--work-tree=')) {
                continue;
            }
            $operation = $command[$index];
            if (is_string($operation) && preg_match('/^[a-z-]{1,32}$/D', $operation) === 1) {
                return $operation;
            }
            throw new RuntimeException('Unexpected Git operation in the private certificate worker.');
        }
        throw new RuntimeException('Missing Git operation in the private certificate worker.');
    }
}
