<?php

/*
 * The `agent-chat` benchmark's Laravel host, served by PHP's built-in server:
 * the host's own app plus the consumer half the chat packages leave to it
 * (lab-host.php). Run with the host (App\Lab\AgentChat\AgentChatHost) as the
 * working directory:
 *
 *   php -d auto_prepend_file=<record-classes.php> -S 127.0.0.1:<port> laravel-router.php
 *
 * Turns run in worker.php, a separate process, so a turn the scripted agent
 * holds at a gate never blocks this single-request server. Every request is
 * appended to AC_EVENTS as one JSON line.
 */

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

require getcwd().'/vendor/autoload.php';

$app = require getcwd().'/bootstrap/app.php';
require __DIR__.'/lab-host.php';

$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

$streamed = $response instanceof StreamedResponse;
$body = $streamed ? null : json_decode((string) $response->getContent(), true);
lab_chat_log([
    'type' => 'request',
    'method' => $request->getMethod(),
    'path' => '/'.ltrim($request->path(), '/'),
    'status' => $response->getStatusCode(),
    'actor' => $request->cookie('lab_actor'),
    'error' => is_array($body) && is_string($body['error'] ?? null) ? $body['error'] : null,
]);
