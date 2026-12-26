<?php

declare(strict_types=1);

/*
| The fancy-live benchmark's fake Pusher HTTP API: a router for PHP's built-in
| server (php -S 127.0.0.1:<port> aux-server.php), started by
| App\Lab\LaravelHost\LaravelHostRunner before the host.
|
| It records EVERY request it receives, one JSON line each, in LAB_AUX_LOG:
| method, path, the raw query string, the headers the lab cares about and the
| body bytes exactly as received. It verifies nothing: FancyLiveChecks
| recomputes the signature from the recorded bytes.
|
| The answer is chosen by the app id in the path, so a scenario picks a
| failure by configuring an app id: lab-ok 200, lab-500 500, lab-401 401,
| lab-302 a redirect to lab-ok's own events path (which a client that follows
| redirects would then POST to, and this log would show).
*/

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = (string) parse_url($uri, PHP_URL_PATH);

if ($path === '/__lab/health') {
    header('Content-Type: application/json');
    echo '{"status":"up"}';

    return true;
}

$headers = [];
foreach (['CONTENT_TYPE', 'HTTP_CONTENT_TYPE', 'HTTP_CONNECTION', 'HTTP_AUTHORIZATION', 'HTTP_USER_AGENT'] as $name) {
    if (isset($_SERVER[$name])) {
        $headers[strtolower(str_replace(['HTTP_', '_'], ['', '-'], $name))] = (string) $_SERVER[$name];
    }
}
$body = (string) file_get_contents('php://input');
$entry = ['at' => microtime(true), 'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? ''), 'path' => $path,
    'query' => (string) ($_SERVER['QUERY_STRING'] ?? ''), 'headers' => $headers, 'body' => $body];
file_put_contents((string) getenv('LAB_AUX_LOG'), json_encode($entry, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);

$app = preg_match('#^/apps/([^/]+)/events$#', $path, $m) === 1 ? $m[1] : null;
header('Content-Type: application/json');
switch ($app) {
    case 'lab-ok':
        http_response_code(200);
        echo '{}';
        break;
    case 'lab-500':
        http_response_code(500);
        echo '{"error":"lab: the server failed"}';
        break;
    case 'lab-401':
        http_response_code(401);
        echo '{"error":"lab: invalid signature"}';
        break;
    case 'lab-302':
        http_response_code(302);
        header('Location: /apps/lab-ok/events?'.(string) ($_SERVER['QUERY_STRING'] ?? ''));
        break;
    default:
        http_response_code(404);
        echo '{"error":"lab: no such app"}';
}

return true;
