<?php

declare(strict_types=1);

// Local transport fixture, not browser evidence. Never persist request header values.
$state = $argv[1];
$mode = $argv[2];
$source = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
$sink = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($source === false || $sink === false) {
    exit(2);
}
$origin = 'http://'.stream_socket_get_name($source, false);
$other = 'http://'.stream_socket_get_name($sink, false);
$counts = ['source' => 0, 'sink' => 0, 'capture' => 0, 'token_present' => false];
file_put_contents($state, json_encode($counts, JSON_THROW_ON_ERROR));
echo json_encode(['origin' => $origin, 'other' => $other], JSON_THROW_ON_ERROR)."\n";
flush();
while (true) {
    $read = [$source, $sink];
    $write = $except = [];
    if (stream_select($read, $write, $except, 1) === 0) {
        continue;
    }
    foreach ($read as $listener) {
        $client = stream_socket_accept($listener, 1);
        if ($client === false) {
            continue;
        }
        stream_set_timeout($client, 5);
        $first = fgets($client);
        $length = 0;
        $token = false;
        while (($line = fgets($client)) !== false && trim($line) !== '') {
            if (str_starts_with(strtolower($line), 'content-length:')) {
                $length = (int) trim(substr($line, 15));
            }
            if (str_starts_with(strtolower($line), 'authorization: bearer ')) {
                $token = true;
            }
        }
        $body = '';
        while (strlen($body) < $length && ! feof($client)) {
            $chunk = fread($client, $length - strlen($body));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $body .= $chunk;
        }
        $counts[$listener === $sink ? 'sink' : 'source']++;
        $path = explode(' ', (string) $first)[1] ?? '';
        if ($listener === $source && $path === '/v1/capture') {
            $location = match ($mode) {
                'cross' => $other.'/capture',
                'malformed' => 'http://[',
                default => $origin.'/capture',
            };
            file_put_contents($state, json_encode($counts, JSON_THROW_ON_ERROR), LOCK_EX);
            fwrite($client, "HTTP/1.1 307 Temporary Redirect\r\nLocation: ".$location."\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        } else {
            $data = json_decode($body, true);
            $counts['capture']++;
            $counts['token_present'] = $token;
            $captures = [];
            foreach (($data['widths'] ?? [375]) as $width) {
                $chunk = static fn (string $kind, string $data): string => pack('N', strlen($data)).$kind.$data.pack('N', crc32($kind.$data));
                $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, 1, 8, 2, 0, 0, 0))
                    .$chunk('IDAT', gzcompress("\0".str_repeat("\xff", $width * 3))).$chunk('IEND', '');
                $captures[] = ['width' => $width, 'captured_width' => $width, 'viewport_height' => 1,
                    'page_height' => 1, 'captured_height' => 1, 'clipped' => false, 'png' => base64_encode($png),
                    'facts' => ['scroll_width' => $width, 'horizontal_overflow' => false, 'small_targets' => [], 'small_targets_total' => 0]];
            }
            $json = json_encode(['captures' => $captures], JSON_THROW_ON_ERROR);
            file_put_contents($state, json_encode($counts, JSON_THROW_ON_ERROR), LOCK_EX);
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($json)."\r\nConnection: close\r\n\r\n".$json);
        }
        fclose($client);
    }
}
