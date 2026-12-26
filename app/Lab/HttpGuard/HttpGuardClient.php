<?php

declare(strict_types=1);

namespace App\Lab\HttpGuard;

use RuntimeException;

/**
 * Sends one scenario to a host on loopback over a raw socket, exactly as
 * written: a Content-Length with letters, two lengths in one header, a 20-digit
 * length, a body with none at all (chunked, in `chunk_bytes` pieces). No HTTP
 * client library would send most of these, which is why there is none here.
 *
 * Every request also carries `Accept: application/json` (an API client, so the
 * Laravel renderer answers with the envelope rather than an HTML page) and the
 * scenario id in the query string, where neither host's routing looks.
 */
final class HttpGuardClient
{
    /**
     * @param  array<string,mixed>  $scenario
     * @return array{status:int, headers: array<string,string>, body:string, raw:string, sent:int}
     */
    public static function send(int $port, array $scenario, int $chunkBytes): array
    {
        $body = HttpGuardScenarios::body($scenario);
        $headers = ['host' => '127.0.0.1:'.$port, 'accept' => 'application/json'] + (array) $scenario['headers'];
        $chunked = ($scenario['transfer'] ?? 'length') === 'chunked';
        if ($chunked) {
            $headers['transfer-encoding'] = 'chunked';
        }
        $headers['connection'] = 'close';

        $path = '/p/'.$scenario['profile'].'/'.$scenario['route'].'?scenario='.rawurlencode((string) $scenario['id']);
        $head = "{$scenario['method']} {$path} HTTP/1.1\r\n";
        foreach ($headers as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }
        $head .= "\r\n";

        $sock = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $errstr, 10);
        if ($sock === false) {
            throw new RuntimeException("cannot reach 127.0.0.1:{$port}: {$errstr}");
        }
        stream_set_timeout($sock, 30);
        @fwrite($sock, $head);
        if ($chunked) {
            foreach (str_split($body, max(1, $chunkBytes)) as $piece) {
                if ($piece !== '' && @fwrite($sock, dechex(strlen($piece))."\r\n".$piece."\r\n") === false) {
                    break;
                }
            }
            @fwrite($sock, "0\r\n\r\n");
        } elseif ($body !== '') {
            @fwrite($sock, $body);
        }

        $raw = '';
        while (! feof($sock)) {
            $more = @fread($sock, 65536);
            if ($more === false || ($more === '' && stream_get_meta_data($sock)['timed_out'])) {
                break;
            }
            $raw .= $more;
        }
        fclose($sock);

        $split = strpos($raw, "\r\n\r\n");
        if ($split === false) {
            throw new RuntimeException("{$scenario['id']}: the host sent no complete response");
        }
        $lines = explode("\r\n", substr($raw, 0, $split));
        $status = preg_match('#^HTTP/1\.[01] (\d{3})#', $lines[0], $m) === 1 ? (int) $m[1] : 0;
        $parsed = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $name = strtolower(trim($name));
            if ($name !== 'content-length' && $name !== 'connection' && $name !== 'date') {
                $parsed[$name] = isset($parsed[$name]) ? $parsed[$name].', '.trim($value) : trim($value);
            }
        }

        return ['status' => $status, 'headers' => $parsed, 'body' => (string) substr($raw, $split + 4), 'raw' => substr($raw, 0, $split), 'sent' => strlen($body)];
    }
}
