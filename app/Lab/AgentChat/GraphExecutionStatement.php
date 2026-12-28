<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

use PDOStatement;
use ReflectionMethod;
use RuntimeException;

/** Required by the private host; records successful store SQL, never SQL text or values. */
final class GraphExecutionStatement extends PDOStatement
{
    protected function __construct(private readonly string $profile, private readonly int $maxBytes,
        private readonly int $maxEvents, private readonly int $traceDepth)
    {
        if ($maxBytes < 1 || $maxEvents < 1 || $traceDepth < 1) {
            throw new RuntimeException('Invalid configured graph execution limits.');
        }
    }

    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        if (! $result) {
            return false;
        }
        $events = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, $this->traceDepth) as $frame) {
            if (($frame['class'] ?? null) !== 'Prism\\Graph\\Storage\\PdoGraphStore' || ! is_string($frame['function'] ?? null)
                || ! method_exists($frame['class'], $frame['function'])) {
                continue;
            }
            $method = new ReflectionMethod($frame['class'], $frame['function']);
            $source = $method->getFileName();
            if ($source === false || ! is_file($source) || ($hash = hash_file('sha256', $source)) === false) {
                throw new RuntimeException('Cannot observe graph store source bytes.');
            }
            $events[$frame['class'].'::'.$frame['function']] = ['class' => $frame['class'], 'method' => $frame['function'],
                'file' => str_replace('\\', '/', $source), 'sha256' => $hash];
        }
        if ($events === []) {
            return true;
        }
        $stream = fopen($this->profile, 'c+b');
        if ($stream === false) {
            throw new RuntimeException('Cannot open graph execution profile.');
        }
        try {
            if (! flock($stream, LOCK_EX)) {
                throw new RuntimeException('Cannot lock graph execution profile.');
            }
            $previous = stream_get_contents($stream, $this->maxBytes + 1);
            if ($previous === false) {
                throw new RuntimeException('Cannot read graph execution profile.');
            }
            $append = implode('', array_map(static fn (array $event): string => json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n", $events));
            if (strlen($previous) + strlen($append) > $this->maxBytes
                || substr_count($previous, "\n") + count($events) > $this->maxEvents) {
                throw new RuntimeException('Graph execution profile exceeds its configured limit.');
            }
            if (fseek($stream, 0, SEEK_END) !== 0 || fwrite($stream, $append) !== strlen($append) || ! fflush($stream)) {
                throw new RuntimeException('Cannot save complete graph execution profile.');
            }
        } finally {
            flock($stream, LOCK_UN);
            fclose($stream);
        }

        return true;
    }
}
