<?php

/*
 * The `http-guard` benchmark's Laravel host, as a real HTTP server on loopback.
 *
 *   php -d auto_prepend_file=resources/kit-site/record-classes.php \
 *       lanes/http-guard/laravel-host.php <job.json>          (cwd: the host)
 *
 * The host is the starter kit with particle-academy/fancy-http-guard required
 * from the candidate's tree (App\Lab\Sidecar\SidecarHost::forHttpGuard). Every
 * request boots the host's Laravel application fresh, configured the way the
 * package's AGENTS.md tells a consumer's bootstrap/app.php to:
 *
 *     ->withMiddleware(fn (Middleware $m) => FancyHttpGuard::install($m))
 *     ->withExceptions(fn (Exceptions $e) => FancyHttpGuard::exceptions($e))
 *
 * and hands it to the real HTTP kernel, in debug mode (APP_DEBUG=true: a crash
 * must stay a fixed 500 there too, SPEC 4.2).
 *
 * ## Why it carries its own HTTP server
 *
 * PHP's built-in server reads the whole request body before any PHP runs, so
 * "refused before one body byte is read" could never be observed through it.
 * This loop is also the instrument: the request body is a stream that pulls
 * from the socket ONLY when the application reads it, and counts what it
 * handed over (`app_read`, read when the kernel returns). Bytes the server
 * buffered while reading the request head are not counted; they never reached
 * the application. After answering, the server drains whatever the client
 * still sends (discarded, never shown to the application), so the client gets
 * the response rather than a reset.
 *
 * The routes and the errors they raise come from lanes/http-guard/scenarios.json,
 * the same file the FastAPI host reads, so the two hosts serve one script.
 * `/p/<profile>/...` selects the app-wide settings (request id header, trust).
 *
 * Prints {"listening": <port>} once serving; a POST to /__lab/stop ends the
 * loop, so the process exits normally and the class log is written.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use ParticleAcademy\HttpGuard\FancyHttpGuard;
use ParticleAcademy\HttpGuard\HttpError;

$job = json_decode((string) file_get_contents($argv[1]), true, 64, JSON_THROW_ON_ERROR);
$hostDir = getcwd();
require $hostDir.'/vendor/autoload.php';
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);

/** The request body: pulls from the socket only when read, and counts it. */
final class LabRequestBody
{
    /** @var array<string, array<string,mixed>> */
    public static array $conn = [];

    /** @var resource|null */
    public $context;

    private string $id = '';

    private int $pos = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->id = substr($path, strlen('labbody://'));

        return isset(self::$conn[$this->id]);
    }

    public function stream_read(int $count): string|false
    {
        $c = &self::$conn[$this->id];
        if ($this->pos < strlen($c['delivered'])) {
            $out = substr($c['delivered'], $this->pos, $count);
            $this->pos += strlen($out);

            return $out;
        }
        $chunk = lab_pull($c, $count);
        $c['delivered'] .= $chunk;
        $c['pulled'] += strlen($chunk);
        $this->pos += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        $c = self::$conn[$this->id];

        return $c['done'] && $c['pending'] === '' && $this->pos >= strlen($c['delivered']);
    }

    public function stream_tell(): int
    {
        return $this->pos;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        if ($whence === SEEK_SET && $offset >= 0 && $offset <= strlen(self::$conn[$this->id]['delivered'])) {
            $this->pos = $offset;

            return true;
        }

        return false;
    }

    /** @return array<int|string,int> */
    public function stream_stat(): array
    {
        return [];
    }
}

/** At least $n raw bytes in the connection's buffer, or fewer at EOF/timeout. */
function lab_fill(array &$c, int $n): void
{
    while (strlen($c['raw']) < $n) {
        $more = @fread($c['sock'], 8192);
        if ($more === false || $more === '') {
            $meta = stream_get_meta_data($c['sock']);
            if ($more === false || $meta['eof'] || $meta['timed_out']) {
                return;
            }
        }
        $c['raw'] .= (string) $more;
    }
}

/** A line (without CRLF) from the raw buffer, or null. */
function lab_line(array &$c): ?string
{
    while (($at = strpos($c['raw'], "\r\n")) === false) {
        $before = strlen($c['raw']);
        lab_fill($c, $before + 1);
        if (strlen($c['raw']) === $before) {
            return null;
        }
    }
    $line = substr($c['raw'], 0, $at);
    $c['raw'] = (string) substr($c['raw'], $at + 2);

    return $line;
}

/** The next body bytes for the application: at most $count, at most one transport chunk. */
function lab_pull(array &$c, int $count): string
{
    if ($c['pending'] !== '') {
        $out = substr($c['pending'], 0, $count);
        $c['pending'] = (string) substr($c['pending'], strlen($out));

        return $out;
    }
    if ($c['done']) {
        return '';
    }
    if ($c['mode'] === 'length') {
        $n = min($count, $c['remaining'], 1024);
        lab_fill($c, $n);
        $out = substr($c['raw'], 0, $n);
        $c['raw'] = (string) substr($c['raw'], strlen($out));
        $c['remaining'] -= strlen($out);
        $c['done'] = $c['remaining'] <= 0 || $out === '';

        return $out;
    }
    if ($c['mode'] === 'chunked') {
        $size = lab_line($c);
        if ($size === null || preg_match('/^([0-9A-Fa-f]+)/', $size, $m) !== 1) {
            $c['done'] = true;

            return '';
        }
        $n = (int) hexdec($m[1]);
        if ($n === 0) {
            lab_line($c);
            $c['done'] = true;

            return '';
        }
        lab_fill($c, $n + 2);
        $data = substr($c['raw'], 0, $n);
        $c['raw'] = (string) substr($c['raw'], $n + 2);
        $out = substr($data, 0, $count);
        $c['pending'] = (string) substr($data, strlen($out));

        return $out;
    }
    // A Content-Length nobody can frame by: whatever arrives before a short wait.
    lab_fill($c, 1);
    $out = substr($c['raw'], 0, min($count, 1024));
    $c['raw'] = (string) substr($c['raw'], strlen($out));
    $c['done'] = $out === '';

    return $out;
}

/** Raise what a scenario's `throws` entry describes (SPEC 4, Laravel column). */
function lab_raise(array $t): mixed
{
    return match ($t['kind']) {
        'http' => abort((int) $t['status'], (string) ($t['message'] ?? ''), (array) ($t['headers'] ?? [])),
        'crash' => throw new RuntimeException((string) $t['message']),
        'validation' => throw ValidationException::withMessages(array_column($t['errors'], 'message', 'field')),
        'public' => throw HttpError::public((int) $t['status'], (string) $t['error'], (string) $t['message'], isset($t['retryAfter']) ? (int) $t['retryAfter'] : null),
        'response' => response('', (int) $t['status'], (array) ($t['headers'] ?? [])),
        default => throw new LogicException('unknown throw kind'),
    };
}

function lab_app(string $hostDir, array $doc, string $profile, string $storage): Application
{
    $app = Application::configure(basePath: $hostDir)
        ->withRouting(using: static function () use ($doc, $profile): void {
            $echo = static function (Request $request) {
                $content = $request->getContent();

                return response()->json(['ok' => true, 'bytes' => strlen($content), 'sha256' => hash('sha256', $content)]);
            };
            Route::prefix('p/'.$profile)->group(static function () use ($doc, $echo): void {
                foreach ($doc['routes'] as $name => $limits) {
                    $route = Route::post($name, $echo);
                    if ($limits !== []) {
                        $route->guard($limits);
                    }
                }
                Route::get('throw/{case}', static fn (string $case) => lab_raise($doc['throws'][$case]));
            });
        })
        ->withMiddleware(static function (Middleware $middleware): void {
            FancyHttpGuard::install($middleware);
        })
        ->withExceptions(static function (Exceptions $exceptions): void {
            FancyHttpGuard::exceptions($exceptions);
        })
        ->create();
    $app->useStoragePath($storage);
    $settings = (array) ($doc['profiles'][$profile] ?? []);
    $app->booted(static function (Application $app) use ($settings): void {
        $app['config']->set([
            'fancy-http-guard.trust_incoming_request_id' => (bool) ($settings['trustIncomingRequestId'] ?? false),
            'fancy-http-guard.request_id_header' => (string) ($settings['requestIdHeader'] ?? 'x-request-id'),
        ]);
    });

    return $app;
}

function lab_event(string $file, array $event): void
{
    file_put_contents($file, json_encode($event, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
}

stream_wrapper_register('labbody', LabRequestBody::class);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$errstr}\n");
    exit(1);
}
$changelog = (string) @file_get_contents($hostDir.'/vendor/particle-academy/fancy-http-guard/CHANGELOG.md');
lab_event($job['events'], ['kind' => 'version', 'package' => 'particle-academy/fancy-http-guard',
    'version' => preg_match('/^## \[?v?(\d+\.\d+\.\d+[^\]\s]*)/m', $changelog, $m) === 1 ? $m[1] : null,
    'installed' => InstalledVersions::getPrettyVersion('particle-academy/fancy-http-guard'),
    'laravel' => InstalledVersions::getPrettyVersion('laravel/framework'), 'php' => PHP_VERSION]);
echo json_encode(['listening' => (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1)])."\n";
fflush(STDOUT);

$serial = 0;
while (true) {
    $sock = @stream_socket_accept($server, 600);
    if ($sock === false) {
        break;
    }
    stream_set_timeout($sock, 5);
    $c = ['sock' => $sock, 'raw' => '', 'pending' => '', 'delivered' => '', 'pulled' => 0, 'done' => false, 'mode' => 'none', 'remaining' => 0];

    $head = [];
    while (($line = lab_line($c)) !== null && $line !== '') {
        $head[] = $line;
    }
    if ($head === []) {
        fclose($sock);

        continue;
    }
    [$method, $target] = array_pad(explode(' ', $head[0], 3), 2, '');
    $headers = [];
    foreach (array_slice($head, 1) as $h) {
        [$name, $value] = array_pad(explode(':', $h, 2), 2, '');
        $headers[strtolower(trim($name))] = trim($value);
    }
    if ($method === 'POST' && $target === '/__lab/stop') {
        fwrite($sock, "HTTP/1.1 204 No Content\r\nconnection: close\r\n\r\n");
        fclose($sock);

        break;
    }
    $path = (string) parse_url($target, PHP_URL_PATH);
    parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
    $profile = explode('/', ltrim($path, '/'))[1] ?? 'default';

    $length = $headers['content-length'] ?? null;
    if (strtolower($headers['transfer-encoding'] ?? '') === 'chunked') {
        $c['mode'] = 'chunked';
    } elseif ($length !== null && preg_match('/^[0-9]{1,15}$/D', $length) === 1) {
        $c['mode'] = 'length';
        $c['remaining'] = (int) $length;
        $c['done'] = $c['remaining'] === 0;
    } elseif ($length !== null) {
        $c['mode'] = 'unknown';
        stream_set_timeout($sock, 1);
    } else {
        $c['done'] = true;
    }
    $id = 'c'.(++$serial);
    LabRequestBody::$conn[$id] = &$c;

    $server_vars = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $target, 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REMOTE_ADDR' => '127.0.0.1'];
    foreach ($headers as $name => $value) {
        $key = strtoupper(str_replace('-', '_', $name));
        $server_vars[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key] = $value;
    }
    $bodyStream = fopen('labbody://'.$id, 'rb');
    $request = Request::create('http://'.($headers['host'] ?? '127.0.0.1').$target, $method, [], [], [], $server_vars, $bodyStream);
    // Symfony invents a form Content-Type for a POST that sent none; a body with
    // NO Content-Type is a case the spec pins (it is scanned), so undo it.
    if (! array_key_exists('content-type', $headers)) {
        $request->server->remove('CONTENT_TYPE');
        $request->headers->remove('CONTENT_TYPE');
    }

    $error = null;
    try {
        Facade::clearResolvedInstances();
        $app = lab_app($hostDir, $doc, $profile, $job['storage']);
        $kernel = $app->make(Kernel::class);
        $response = $kernel->handle($request);
        $appRead = $c['pulled'];
        $raw = sprintf("HTTP/1.1 %d %s\r\n", $response->getStatusCode(), 'X');
        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            foreach ($values as $value) {
                $raw .= $name.': '.$value."\r\n";
            }
        }
        $content = (string) $response->getContent();
        $raw .= 'content-length: '.strlen($content)."\r\nconnection: close\r\n\r\n".$content;
        $kernel->terminate($request, $response);
        $app->flush();
    } catch (Throwable $e) {
        // The class only: the message could carry what the scenario sent.
        $error = $e::class;
        $appRead = $c['pulled'];
        $raw = "HTTP/1.1 599 X\r\ncontent-length: 0\r\nconnection: close\r\n\r\n";
    }
    @fwrite($sock, $raw);
    @fflush($sock);
    @stream_socket_shutdown($sock, STREAM_SHUT_WR);

    // Drain what the client still sends (never shown to the application).
    $drained = strlen($c['raw']);
    stream_set_timeout($sock, 2);
    while (! feof($sock)) {
        $more = @fread($sock, 65536);
        if ($more === false || ($more === '' && stream_get_meta_data($sock)['timed_out'])) {
            break;
        }
        $drained += strlen($more);
    }
    fclose($sock);
    if (is_resource($bodyStream)) {
        fclose($bodyStream);
    }
    unset(LabRequestBody::$conn[$id]);
    unset($c);
    lab_event($job['events'], ['kind' => 'request', 'scenario' => (string) ($query['scenario'] ?? ''), 'method' => $method, 'path' => $path,
        'app_read' => $appRead, 'drained_after_response' => $drained, 'error' => $error]);
}
fclose($server);
