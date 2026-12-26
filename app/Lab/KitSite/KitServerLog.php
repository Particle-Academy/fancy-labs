<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Bounded first/last output per stream; no full Symfony output readback. */
final class KitServerLog
{
    private array $streams = [
        Process::OUT => ['seen' => 0, 'head' => '', 'tail' => ''],
        Process::ERR => ['seen' => 0, 'head' => '', 'tail' => ''],
    ];

    private bool $dirty = true;

    private bool $complete = false;

    /** At most one owned staging file for each of the log and metadata. */
    private array $temporaries = [];

    private ?string $writeError = null;

    private int $deferredWrites = 0;

    private int $consecutiveWriteFailures = 0;

    private readonly int $partBytes;

    public function __construct(private readonly string $path, private readonly int $maxBytes, private readonly int $writeAttempts = 3)
    {
        if ($maxBytes < 1) {
            throw new InvalidArgumentException('lab.kit_site.server_log_max_bytes must be positive.');
        }
        if ($writeAttempts < 1) {
            throw new InvalidArgumentException('lab.kit_site.server_log_write_attempts must be positive.');
        }
        // Leave room for stream labels and omission counts, including 64-bit
        // counters. Tiny configured limits still produce a bounded, marked log.
        $this->partBytes = intdiv(max(0, $maxBytes - 256), 4);
    }

    public function append(string $type, string $chunk): void
    {
        if (! isset($this->streams[$type])) {
            throw new InvalidArgumentException('Unknown server output stream.');
        }
        $stream = &$this->streams[$type];
        $stream['seen'] += strlen($chunk);
        $available = $this->partBytes - strlen($stream['head']);
        if ($available > 0) {
            $stream['head'] .= substr($chunk, 0, $available);
        }
        if ($this->partBytes > 0) {
            $stream['tail'] = strlen($chunk) >= $this->partBytes
                ? substr($chunk, -$this->partBytes)
                : substr($stream['tail'].$chunk, -$this->partBytes);
        }
        $this->dirty = true;
    }

    /** @return array{text:string,meta:array<string,mixed>} */
    public function snapshot(): array
    {
        $text = '';
        $seen = $omitted = $repaired = $encodingOmitted = 0;
        $streams = [];
        foreach ($this->streams as $type => $stream) {
            $retained = min($stream['seen'], $this->partBytes * 2);
            $missing = $stream['seen'] - $retained;
            $seen += $stream['seen'];
            $omitted += $missing;
            $streams[$type] = ['seen_bytes' => $stream['seen'], 'retained_raw_bytes' => $retained, 'omitted_bytes' => $missing];
            if ($stream['seen'] === 0) {
                continue;
            }
            $head = $stream['head'];
            $tail = substr($stream['tail'], -max(0, $retained - strlen($head)));
            if ($retained <= strlen($head)) {
                $tail = '';
            }
            if ($missing === 0) {
                // Contiguous raw bytes must be joined before decoding: a UTF8
                // sequence can straddle the internal head/tail boundary.
                $raw = $head.$tail;
                $body = mb_scrub($raw, 'UTF-8');
                $repaired += (int) ($body !== $raw);
                $encodedBytes = strlen($body);
                $body = mb_strcut($body, 0, $this->partBytes * 2, 'UTF-8');
                $encodingOmitted += $encodedBytes - strlen($body);
            } else {
                $cleanHead = mb_scrub($head, 'UTF-8');
                $cleanTail = mb_scrub($tail, 'UTF-8');
                $repaired += (int) ($cleanHead !== $head) + (int) ($cleanTail !== $tail);
                $boundedHead = mb_strcut($cleanHead, 0, $this->partBytes, 'UTF-8');
                $boundedTail = mb_strcut($cleanTail, 0, $this->partBytes, 'UTF-8');
                $encodingOmitted += strlen($cleanHead) + strlen($cleanTail) - strlen($boundedHead) - strlen($boundedTail);
                $body = $boundedHead."\n[{$missing} raw bytes omitted]\n".$boundedTail;
            }
            $text .= '--- '.($type === Process::OUT ? 'stdout' : 'stderr')." ---\n".$body."\n";
        }
        $before = strlen($text);
        $text = mb_strcut($text, 0, $this->maxBytes, 'UTF-8');

        return ['text' => $text, 'meta' => [
            'max_bytes' => $this->maxBytes, 'seen_bytes' => $seen, 'omitted_bytes' => $omitted,
            'file_bytes' => strlen($text), 'truncated' => $omitted > 0 || $encodingOmitted > 0 || strlen($text) < $before,
            'encoding_repaired_parts' => $repaired, 'encoding_omitted_bytes' => $encodingOmitted,
            'complete' => $this->complete, 'streams' => $streams,
            'write_pending' => $this->dirty, 'write_error' => $this->writeError, 'deferred_writes' => $this->deferredWrites,
            'write_attempts' => $this->writeAttempts, 'consecutive_write_failures' => $this->consecutiveWriteFailures,
        ]];
    }

    public function flush(bool $complete = false): void
    {
        if ($this->consecutiveWriteFailures >= $this->writeAttempts) {
            throw new RuntimeException('Cannot persist server diagnostics: '.$this->writeAttempts.' attempt limit already exhausted: '.$this->writeError);
        }
        if (! $this->dirty && $this->complete === $complete) {
            return;
        }
        $this->dirty = true;
        $this->complete = $complete;
        $snapshot = $this->snapshot();
        $snapshot['meta']['write_pending'] = false;
        $snapshot['meta']['write_error'] = null;
        $snapshot['meta']['consecutive_write_failures'] = 0;
        $error = $this->publish($this->path, $snapshot['text'])
            ?? $this->publish($this->path.'.meta.json', json_encode($snapshot['meta'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        if ($error !== null) {
            $this->writeError = mb_strcut(mb_scrub($error, 'UTF-8'), 0, $this->maxBytes, 'UTF-8');
            $this->consecutiveWriteFailures++;
            if ($complete || $this->consecutiveWriteFailures >= $this->writeAttempts) {
                $kind = $complete ? 'final server diagnostics' : 'server diagnostics';
                $attempts = $this->consecutiveWriteFailures.' '.($this->consecutiveWriteFailures === 1 ? 'attempt' : 'attempts');
                throw new RuntimeException('Cannot persist '.$kind.' after '.$attempts.': '.$this->writeError);
            }
            $this->deferredWrites++;

            return;
        }
        $this->writeError = null;
        $this->consecutiveWriteFailures = 0;
        $this->dirty = false;
    }

    /** One publication attempt; a Windows reader may deny replacement. */
    private function publish(string $path, string $text): ?string
    {
        if (is_link($path) || is_dir($path)) {
            throw new RuntimeException('Cannot persist diagnostics to a linked file or directory: '.$path);
        }
        $temporary = $this->temporaries[$path] ?? null;
        if ($temporary === null) {
            $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
            $handle = fopen($temporary, 'x+b');
            if ($handle === false) {
                throw new RuntimeException('Cannot create the owned diagnostic staging file.');
            }
            fclose($handle);
            $this->temporaries[$path] = $temporary;
        }
        if (is_link($temporary) || ! is_file($temporary)) {
            throw new RuntimeException('The owned diagnostic staging file changed or disappeared.');
        }
        if (File::put($temporary, $text) !== strlen($text)) {
            throw new RuntimeException('Cannot preserve the complete diagnostic staging bytes.');
        }
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            if ($severity !== E_WARNING) {
                return false;
            }
            $warning = $message;

            return true;
        });
        try {
            $published = rename($temporary, $path);
        } finally {
            restore_error_handler();
        }
        if (! $published) {
            $message = $warning ?? 'Atomic diagnostic replacement failed: '.$path;
            if (PHP_OS_FAMILY === 'Windows' && is_file($path) && preg_match('/\\(code:\\s*(5|32|33)\\)/', $message) === 1) {
                // Keep dirty bounded data and reuse this one owned staging file.
                // No sleep: the next normal pump retries under the same budget.
                return $message;
            }
            throw new RuntimeException('Cannot persist server diagnostics: '.$message);
        }
        unset($this->temporaries[$path]);

        return null;
    }
}
