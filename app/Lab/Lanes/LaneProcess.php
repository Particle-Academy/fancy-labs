<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use RuntimeException;

/**
 * Run one lane script and read its single JSON answer.
 *
 * Shared by every runtime that lives in another language — the Node and Python
 * document writers, and the Node, Python and Rust graph runners — so a crashed
 * script means the same thing in both labs: an exception with its stderr
 * attached, never an empty answer read as "nothing wrong".
 */
final class LaneProcess
{
    /**
     * @param  list<string>  $command
     * @return array<mixed>
     */
    public static function json(string $what, array $command, ?array $environment = null): array
    {
        [$exit, $output, $error] = self::run($what, $command, $environment);

        if ($exit !== 0) {
            throw new RuntimeException(sprintf('%s: %s', $what, trim($error) !== '' ? trim($error) : 'exit '.$exit));
        }

        $decoded = json_decode($output, true);

        if (! is_array($decoded)) {
            throw new RuntimeException("{$what}: the answer was not JSON.");
        }

        return $decoded;
    }

    /**
     * Hand a script a JSON document as a FILE, and remove it afterwards.
     *
     * A graph or a deck schema runs to tens of kilobytes; a command line is
     * neither the place for that nor the same length limit on every platform.
     *
     * @param  array<mixed>  $document
     * @param  callable(string): array<mixed>  $use
     * @return array<mixed>
     */
    public static function withDocument(array $document, callable $use): array
    {
        $file = tempnam(self::scratch(), 'doc');
        file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

        try {
            return $use($file);
        } finally {
            @unlink($file);
        }
    }

    /**
     * Run a command with its output redirected to files under this app's storage.
     *
     * Not Symfony Process, and not the system temp directory. On Windows Process
     * buffers output through files in `sys_get_temp_dir()`, and a web server
     * started without TEMP set resolves that to the operating-system directory,
     * which it cannot write — so every lane was refused from the test's page with "a temporary
     * file could not be opened", while the same call worked from the CLI. Files
     * here also sidestep the pipe deadlock a large schema on stdout would cause.
     *
     * @param  list<string>  $command
     * @return array{0:int, 1:string, 2:string} exit code, stdout, stderr
     */
    private static function run(string $what, array $command, ?array $environment = null): array
    {
        $stem = self::scratch().DIRECTORY_SEPARATOR.bin2hex(random_bytes(6));
        $out = $stem.'.out';
        $err = $stem.'.err';

        $environment = $environment === null ? null : array_filter($environment, static fn ($value): bool => $value !== false);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, base_path(), $environment, ['bypass_shell' => true]);

        if (! is_resource($process)) {
            throw new RuntimeException("{$what}: the process could not be started.");
        }

        fclose($pipes[0]);

        $deadline = microtime(true) + (int) config('lab.lanes.timeout', 120);
        $status = proc_get_status($process);

        while ($status['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                proc_close($process);
                @unlink($out);
                @unlink($err);

                throw new RuntimeException("{$what}: timed out.");
            }

            usleep(20_000);
            $status = proc_get_status($process);
        }

        // proc_get_status reports the exit code once; proc_close's is -1 after.
        $exit = (int) $status['exitcode'];
        proc_close($process);

        $result = [$exit, (string) @file_get_contents($out), (string) @file_get_contents($err)];
        @unlink($out);
        @unlink($err);

        return $result;
    }

    private static function scratch(): string
    {
        $dir = storage_path('app/lanes/tmp');

        if (! is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }

        return $dir;
    }
}
