<?php

declare(strict_types=1);

/*
| The HTTP client every `laravel-host` live leg shares
| (lanes/laravel-host/<lane>/live.php requires it): a browser's behaviour
| without a browser. One instance is one visitor: it keeps that visitor's
| cookies, sends Laravel's XSRF-TOKEN back as X-XSRF-TOKEN on every unsafe
| request (as axios does), never follows a redirect (the leg asserts where it
| points), and can sign in through the starter kit's real Fortify route.
|
| It runs in the lab's own PHP, outside the host, with no Laravel loaded.
*/

final class LabClient
{
    /** @var array<string,string> name => raw (still URL-encoded) value */
    private array $cookies = [];

    public function __construct(private readonly string $base, private readonly array $defaultHeaders = []) {}

    /**
     * @param  array<string,mixed>|null  $json
     * @param  array<string,string>  $headers
     * @return array{status:?int, body:string, type:?string, location:?string, headers:array<string,list<string>>}
     */
    public function request(string $method, string $path, ?array $json = null, array $headers = []): array
    {
        $headers = $headers + $this->defaultHeaders + ['Accept' => 'application/json'];
        if (! in_array($method, ['GET', 'HEAD'], true) && isset($this->cookies['XSRF-TOKEN']) && ! isset($headers['X-XSRF-TOKEN'])) {
            $headers['X-XSRF-TOKEN'] = urldecode($this->cookies['XSRF-TOKEN']);
        }
        if ($this->cookies !== []) {
            $headers['Cookie'] = implode('; ', array_map(static fn (string $k, string $v): string => $k.'='.$v, array_keys($this->cookies), $this->cookies));
        }
        $content = null;
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
            $content = json_encode($json, JSON_THROW_ON_ERROR);
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines)."\r\n", 'content' => $content ?? '',
            'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0, 'protocol_version' => 1.1]]);
        $body = @file_get_contents($this->base.$path, false, $context);
        $raw = $http_response_header ?? [];

        $status = null;
        $parsed = [];
        foreach ($raw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
                $parsed = [];

                continue;
            }
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $parsed[strtolower(trim($name))][] = trim($value);
            }
        }
        foreach ($parsed['set-cookie'] ?? [] as $cookie) {
            [$pair] = explode(';', $cookie, 2);
            if (str_contains($pair, '=')) {
                [$name, $value] = explode('=', $pair, 2);
                if (stripos($cookie, 'expires=Thu, 01 Jan 1970') !== false || stripos($cookie, 'max-age=0') !== false) {
                    unset($this->cookies[trim($name)]);
                } else {
                    $this->cookies[trim($name)] = trim($value);
                }
            }
        }

        return ['status' => $status, 'body' => $body === false ? '' : $body, 'type' => $parsed['content-type'][0] ?? null,
            'location' => $parsed['location'][0] ?? null, 'headers' => $parsed];
    }

    /** Sign in through the starter kit's own Fortify POST /login, as its login form does (JSON). */
    public function login(string $primePath, string $email, string $password): array
    {
        $this->request('GET', $primePath);

        return $this->request('POST', '/login', ['email' => $email, 'password' => $password, 'remember' => false]);
    }

    public function hasCookie(string $name): bool
    {
        return isset($this->cookies[$name]);
    }
}

/**
 * Run the live scenarios and write their observations.
 *
 * @param  callable(): array<string,mixed>  $leg
 */
function lab_live(array $job, callable $leg): void
{
    $out = ['errors' => []];
    try {
        $out = $leg() + $out;
    } catch (Throwable $e) {
        $out['errors'][] = $e::class.': '.$e->getMessage();
    }
    file_put_contents($job['out'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** The requests the auxiliary server has received so far, oldest first. @return list<array<string,mixed>> */
function lab_aux_requests(string $log): array
{
    $out = [];
    foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $out[] = $row;
        }
    }

    return $out;
}
