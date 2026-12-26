<?php

declare(strict_types=1);

namespace LabHashChain;

use RuntimeException;

/** Finite child processes; only retained process resources/PIDs are stopped. */
final class Command
{
    public static function environment(): array
    {
        $keep = ['PATH', 'PATHEXT', 'SYSTEMROOT', 'SYSTEMDRIVE', 'WINDIR', 'COMSPEC', 'TEMP', 'TMP', 'TMPDIR', 'HOME', 'USERPROFILE', 'LANG', 'TZ'];
        $env = [];
        foreach (getenv() as $name => $value) {
            if (in_array(strtoupper($name), $keep, true)) {
                $env[$name] = $value;
            }
        }

        return $env + ['APP_ENV' => 'testing', 'ANTHROPIC_API_KEY' => '', 'OPENAI_API_KEY' => '', 'GEMINI_API_KEY' => ''];
    }

    public static function start(array $args, string $prefix, string $cwd, string $input = ''): array
    {
        if (file_exists($prefix.'.out') || file_exists($prefix.'.err')) {
            throw new RuntimeException('Existing child evidence is preserved.');
        }
        $pipes = [];
        $process = proc_open($args, [0 => ['pipe', 'r'], 1 => ['file', $prefix.'.out', 'x'], 2 => ['file', $prefix.'.err', 'x']], $pipes, $cwd, self::environment(), ['bypass_shell' => true]);
        if (! is_resource($process)) {
            throw new RuntimeException('Cannot start the isolated child process.');
        }
        $offset = 0;
        while ($offset < strlen($input)) {
            $written = fwrite($pipes[0], substr($input, $offset));
            if ($written === false || $written === 0) {
                fclose($pipes[0]);
                proc_terminate($process);
                proc_close($process);
                throw new RuntimeException('Cannot send private child input.');
            }
            $offset += $written;
        }
        fclose($pipes[0]);
        $status = proc_get_status($process);

        return ['process' => $process, 'pid' => $status['pid'], 'prefix' => $prefix];
    }

    public static function finish(array $child, array $limits): array
    {
        $deadline = microtime(true) + $limits['process_timeout'];
        try {
            do {
                $status = proc_get_status($child['process']);
                foreach (['.out', '.err'] as $suffix) {
                    clearstatcache(true, $child['prefix'].$suffix);
                    if (filesize($child['prefix'].$suffix) > $limits['max_result_bytes']) {
                        throw new RuntimeException('Child output exceeds the configured bound.');
                    }
                }
                if (! $status['running']) {
                    break;
                }
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('The isolated child exceeded its configured timeout.');
                }
                usleep($limits['poll_ms'] * 1000);
            } while (true);
        } finally {
            if (proc_get_status($child['process'])['running']) {
                proc_terminate($child['process']);
            }
            $closed = proc_close($child['process']);
        }
        $exit = $status['exitcode'] >= 0 ? $status['exitcode'] : $closed;

        return ['exit' => $exit, 'pid' => $child['pid'], 'stdout' => file_get_contents($child['prefix'].'.out'), 'stderr' => file_get_contents($child['prefix'].'.err')];
    }

    public static function run(array $args, string $prefix, string $cwd, array $limits, string $input = ''): array
    {
        return self::finish(self::start($args, $prefix, $cwd, $input), $limits);
    }
}
