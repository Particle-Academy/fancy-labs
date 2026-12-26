<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * One run's serving of the golden host, on loopback only, torn down after it.
 *
 * - PHP: the built-in server Laravel's `artisan serve` uses, from `public/`,
 *   with the recording autoloader prepended (resources/kit-site/record-classes.php).
 * - SSR: the starter's SSR bundle under node, with the loopback preload
 *   (lanes/node/kit-site/ssr-loopback.mjs) and NODE_V8_COVERAGE. It is stopped
 *   through Inertia's own `/shutdown` route, a normal exit, because V8 writes
 *   coverage only on one.
 *
 * Everything the run writes (database, class log, coverage, logs) is in the
 * run's directory. The plan names Genie-managed processes; a lane cannot reach
 * Genie, so the lab owns these processes and kills their trees in stop().
 */
final class KitSiteServer
{
    private ?Process $php = null;

    private ?Process $ssr = null;

    private int $port = 0;

    private int $ssrPort = 0;

    private ?KitServerLog $phpLog = null;

    private ?KitServerLog $ssrLog = null;

    private ?array $stopped = null;

    private ?array $pumpFailure = null;

    private readonly int $pollMillis;

    private readonly int $errorTailChars;

    public function __construct(private readonly string $hostDir, private readonly string $runDir)
    {
        $this->pollMillis = (int) config('lab.kit_site.server_poll_ms', 50);
        if ($this->pollMillis < 1 || $this->pollMillis > intdiv(PHP_INT_MAX, 1000)) {
            throw new InvalidArgumentException('lab.kit_site.server_poll_ms must be a positive number of milliseconds.');
        }
        $this->errorTailChars = (int) config('lab.kit_site.server_error_tail_chars', 1500);
        if ($this->errorTailChars < 1) {
            throw new InvalidArgumentException('lab.kit_site.server_error_tail_chars must be positive.');
        }
    }

    public function origin(): string
    {
        return 'http://127.0.0.1:'.$this->port;
    }

    /** @param array<string,mixed> $site site.json; @param array<string,string> $media file => source path */
    public function start(array $site, array $media): string
    {
        File::ensureDirectoryExists($this->runDir.'/media');
        File::ensureDirectoryExists($this->runDir.'/ssr-coverage');
        File::put($this->runDir.'/site.json', json_encode($site, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        foreach ($media as $file => $source) {
            File::copy($source, $this->runDir.'/media/'.$file);
        }
        File::copy($this->hostDir.'/database/template.sqlite', $this->runDir.'/site.sqlite');
        File::put($this->runDir.'/classes.log', '');
        $limit = (int) config('lab.kit_site.server_log_max_bytes', 1024 * 1024);
        $attempts = (int) config('lab.kit_site.server_log_write_attempts', 3);
        $this->phpLog = new KitServerLog($this->runDir.'/php-server.log', $limit, $attempts);
        $this->ssrLog = new KitServerLog($this->runDir.'/ssr-server.log', $limit, $attempts);

        $this->port = self::freePort();
        $this->ssrPort = self::freePort();
        $env = KitProcessEnv::make($this->runDir.'/site.sqlite', [
            'APP_URL' => $this->origin(),
            'KIT_SITE_DATA' => $this->runDir,
            'KIT_SITE_LAB_PROBE' => '1',
            'KIT_SITE_SSR_PORT' => (string) $this->ssrPort,
            'INERTIA_SSR_ENABLED' => 'true',
            'INERTIA_SSR_URL' => 'http://127.0.0.1:'.$this->ssrPort,
            'LAB_CLASS_LOG' => $this->runDir.'/classes.log',
            'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($this->hostDir)),
            'NODE_V8_COVERAGE' => $this->runDir.'/ssr-coverage',
            'LOG_STACK' => 'single',
            // The run's own storage (sessions, cache, compiled views, logs), so
            // nothing a run does is written into the shared golden host.
            'LARAVEL_STORAGE_PATH' => $this->runDir.'/storage',
        ]);
        foreach (['app', 'logs', 'framework/cache/data', 'framework/sessions', 'framework/views'] as $sub) {
            File::ensureDirectoryExists($this->runDir.'/storage/'.$sub);
        }

        $preload = 'file:///'.ltrim(str_replace('\\', '/', base_path('lanes/node/kit-site/ssr-loopback.mjs')), '/');
        self::reapOrphans();

        $this->ssr = new Process([(string) config('lab.lanes.node'), '--import', $preload, 'bootstrap/ssr/ssr.js'], $this->hostDir, $env, null, null);
        $this->ssr->disableOutput();
        $this->ssr->start(fn (string $type, string $chunk) => $this->ssrLog->append($type, $chunk));

        $this->php = new Process([
            (string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'),
            '-S', '127.0.0.1:'.$this->port, $this->hostDir.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php',
        ], $this->hostDir.'/public', $env, null, null);
        $this->php->disableOutput();
        $this->php->start(fn (string $type, string $chunk) => $this->phpLog->append($type, $chunk));
        $this->register();

        $this->waitFor('http://127.0.0.1:'.$this->ssrPort.'/health', $this->ssr, 'the SSR server');
        $this->waitFor($this->origin().'/up', $this->php, 'the PHP server');

        return $this->origin();
    }

    /** @return array{ssr_exit: ?int, php_log: string, ssr_log: string} */
    public function stop(): array
    {
        if ($this->stopped !== null) {
            return $this->stopped;
        }
        $out = ['ssr_exit' => null, 'php_log' => '', 'ssr_log' => ''];
        $failure = null;
        try {
            $this->pump();
            if ($this->ssr !== null && $this->ssr->isRunning()) {
                @file_get_contents('http://127.0.0.1:'.$this->ssrPort.'/shutdown', false, stream_context_create(['http' => ['timeout' => 5]]));
                $this->pump();
                $deadline = microtime(true) + 10;
                while ($this->ssr->isRunning() && microtime(true) < $deadline) {
                    $this->pump();
                    $this->pause();
                }
            }
        } catch (Throwable $error) {
            $failure = $error;
        } finally {
            foreach ([$this->ssr, $this->php] as $process) {
                try {
                    if ($process !== null && $process->isRunning()) {
                        $process->stop(3);
                    }
                } catch (Throwable $error) {
                    $this->recordPumpFailure($error, 'process-stop');
                    $failure ??= $error;
                }
            }
        }

        @unlink($this->registration());
        try {
            $this->pump();
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        try {
            $this->flushLogs(true);
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
        $out['ssr_exit'] = $this->ssr?->getExitCode();
        $out['php_log'] = $this->phpLog?->snapshot()['text'] ?? '';
        $out['ssr_log'] = $this->ssrLog?->snapshot()['text'] ?? '';
        $out['php_log_meta'] = $this->phpLog?->snapshot()['meta'] ?? null;
        $out['ssr_log_meta'] = $this->ssrLog?->snapshot()['meta'] ?? null;

        return $this->stopped = $out;
    }

    /** Drain both servers while a consumer runs, retaining its normal timeout/exit behavior. */
    public function run(Process $consumer): int
    {
        try {
            $consumer->start();
            while (true) {
                // Check before refreshing process status: a child that exited
                // during a long poll must not erase an already expired budget.
                $consumer->checkTimeout();
                if (! $consumer->isRunning()) {
                    break;
                }
                $this->pump();
                $deadline = $consumer->getTimeout() === null ? null : $consumer->getStartTime() + $consumer->getTimeout();
                if ($consumer->getIdleTimeout() !== null) {
                    $idleDeadline = $consumer->getLastOutputTime() + $consumer->getIdleTimeout();
                    $deadline = $deadline === null ? $idleDeadline : min($deadline, $idleDeadline);
                }
                $this->pause($deadline);
            }

            return $consumer->wait();
        } finally {
            if ($consumer->isRunning()) {
                $consumer->stop(3);
            }
            $this->pump();
        }
    }

    public function pump(): void
    {
        // disableOutput still delivers callbacks but avoids Symfony's complete
        // output streams. WindowsPipes' own OS spool remains until process exit;
        // this bounds retained application output, not that external spool.
        $failure = null;
        foreach ([$this->ssr, $this->php] as $process) {
            try {
                $process?->isRunning();
            } catch (Throwable $error) {
                $this->recordPumpFailure($error, 'pump');
                $failure ??= $error;
            }
        }
        try {
            $this->flushLogs(false);
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function flushLogs(bool $complete): void
    {
        $failure = null;
        foreach ([$this->phpLog, $this->ssrLog] as $log) {
            try {
                $log?->flush($complete);
            } catch (Throwable $error) {
                $this->recordPumpFailure($error, $complete ? 'final-log-publication' : 'pump');
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Preserve the first native failure without replacing any existing artifact. */
    private function recordPumpFailure(Throwable $error, string $phase): void
    {
        if ($this->pumpFailure !== null) {
            return;
        }
        $limit = max(1, (int) config('lab.kit_site.server_log_max_bytes', 1024 * 1024));
        $message = mb_scrub($error->getMessage(), 'UTF-8');
        $this->pumpFailure = [
            'phase' => $phase, 'class' => $error::class,
            'message' => mb_strcut($message, 0, $limit, 'UTF-8'),
            'message_truncated' => strlen($message) > $limit,
        ];
        try {
            // Exclusive creation also refuses an existing file or symlink.
            $handle = @fopen($this->runDir.'/server-pump-error.json', 'xb');
            if ($handle === false) {
                throw new RuntimeException('The first pump error artifact could not be created exclusively.');
            }
            try {
                $bytes = json_encode($this->pumpFailure, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                if (fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle)) {
                    throw new RuntimeException('The first pump error artifact could not be written completely.');
                }
            } finally {
                fclose($handle);
            }
        } catch (Throwable $recordError) {
            // Recording must never replace the actual exception being propagated.
            $this->pumpFailure['artifact_error'] = mb_strcut(mb_scrub($recordError->getMessage(), 'UTF-8'), 0, $limit, 'UTF-8');
        }
    }

    private function pause(?float $deadline = null): void
    {
        $micros = $this->pollMillis * 1000;
        if ($deadline !== null) {
            $micros = min($micros, max(0, (int) (($deadline - microtime(true)) * 1_000_000)));
        }
        if ($micros > 0) {
            usleep($micros);
        }
    }

    /**
     * Stop the servers of any run whose owning process is gone.
     *
     * A lane the queue worker kills at its timeout never reaches stop(), and
     * its servers would otherwise keep their ports and their run directory
     * for as long as the machine is up. Each run registers its servers with
     * its owner's pid; the next start() reaps the ones whose owner is dead.
     */
    public static function reapOrphans(): int
    {
        $reaped = 0;
        foreach (glob(rtrim((string) config('lab.kit_site.root'), '/').'/servers/*.json') ?: [] as $file) {
            $entry = json_decode((string) @file_get_contents($file), true);
            if (! is_array($entry) || self::alive((int) ($entry['owner'] ?? 0))) {
                continue;
            }
            foreach ((array) ($entry['pids'] ?? []) as $pid) {
                if ((int) $pid > 0) {
                    (new Process(PHP_OS_FAMILY === 'Windows' ? ['taskkill', '/F', '/T', '/PID', (string) $pid] : ['kill', '-9', (string) $pid]))->run();
                }
            }
            @unlink($file);
            $reaped++;
        }

        return $reaped;
    }

    private function register(): void
    {
        File::ensureDirectoryExists(dirname($this->registration()));
        File::put($this->registration(), (string) json_encode([
            'owner' => getmypid(),
            'pids' => [$this->ssr?->getPid(), $this->php?->getPid()],
            'run' => $this->runDir,
            'origin' => $this->origin(),
            'started_at' => now()->toIso8601String(),
        ]));
    }

    private function registration(): string
    {
        return rtrim((string) config('lab.kit_site.root'), '/').'/servers/'.md5($this->runDir).'.json';
    }

    private static function alive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            return file_exists('/proc/'.$pid) || (function_exists('posix_kill') && posix_kill($pid, 0));
        }
        $p = new Process(['tasklist', '/FI', 'PID eq '.$pid, '/NH', '/FO', 'CSV']);
        $p->run();

        return str_contains($p->getOutput(), '"'.$pid.'"');
    }

    private function waitFor(string $url, Process $process, string $what): void
    {
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $this->pump();
            if (! $process->isRunning()) {
                $log = $process === $this->ssr ? $this->ssrLog : $this->phpLog;
                $filename = $process === $this->ssr ? 'ssr-server.log' : 'php-server.log';
                $tail = mb_substr($log?->snapshot()['text'] ?? '', -$this->errorTailChars, null, 'UTF-8');
                throw new RuntimeException("{$what} exited before it answered; see {$filename} (last {$this->errorTailChars} characters): ".$tail);
            }
            $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true]]));
            $this->pump();
            if ($body !== false && isset($http_response_header[0]) && preg_match('/\s(2\d\d)\s/', $http_response_header[0]) === 1) {
                return;
            }
            $this->pause();
        }

        throw new RuntimeException("{$what} did not answer at {$url} within 30 s.");
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("No free loopback port: {$error}");
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
