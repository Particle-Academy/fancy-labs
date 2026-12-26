<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

use Throwable;

/**
 * Something the LAB did wrong, as opposed to a verdict about a package.
 *
 * A lane whose build threw, a worker killed mid-lane, an Overseer turn that
 * crashed: none of those says anything about holy-sheet or fancy-flow. They say
 * the instrument broke, and an instrument that breaks while reporting
 * "structural fail" sends a reader to debug a package that was never tested.
 *
 * `source` is where it happened (`lane`, `overseer`, or `manual` for a lane a
 * person reported with the button); `context` is
 * whatever lets the fancy agent reproduce it -- the lane, the test, the
 * runtime, the model -- and never a secret.
 */
final readonly class LabError
{
    public const SOURCE_LANE = 'lane';

    public const SOURCE_OVERSEER = 'overseer';

    public const SOURCE_MANUAL = 'manual';

    /**
     * @param  array<string,mixed>  $context
     * @param  string|null  $results  a lane's results as plain text, for a report filed from a lane; see {@see LaneResults}
     */
    public function __construct(
        public string $source,
        public string $summary,
        public ?string $exceptionClass,
        public string $message,
        public array $context = [],
        public ?string $note = null,
        public ?string $trace = null,
        public ?string $results = null,
    ) {}

    /** @param array<string,mixed> $context */
    public static function fromThrowable(string $source, string $summary, Throwable $e, array $context = []): self
    {
        return new self(
            source: $source,
            summary: $summary,
            exceptionClass: $e::class,
            message: $e->getMessage(),
            context: $context,
            trace: self::shortTrace($e),
        );
    }

    /**
     * The frames that are this app's own, not the framework's -- enough to find
     * the line, short enough to read in an issue.
     */
    private static function shortTrace(Throwable $e): string
    {
        $base = str_replace('\\', '/', base_path()).'/';
        $lines = [str_replace('\\', '/', $e->getFile()).':'.$e->getLine()];

        foreach ($e->getTrace() as $frame) {
            $file = isset($frame['file']) ? str_replace('\\', '/', (string) $frame['file']) : null;
            if ($file === null || str_contains($file, '/vendor/')) {
                continue;
            }
            $lines[] = $file.':'.($frame['line'] ?? '?').' '.($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '');
            if (count($lines) >= 12) {
                break;
            }
        }

        return str_replace($base, '', implode("\n", $lines));
    }
}
