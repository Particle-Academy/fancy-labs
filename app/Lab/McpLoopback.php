<?php

declare(strict_types=1);

namespace App\Lab;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Route prism-mcp's HTTP calls into THIS app's own MCP route, without a socket.
 *
 * ## Why this exists rather than a fake tool list
 *
 * The lab drives `fancy-flow-mcp` over the wire on purpose. Prism core can hold
 * a `Laravel\Mcp\Server\Tool` in-process via `Tool::make()`, which is faster and
 * tests less — it skips the transport, the JSON-RPC envelope, tool discovery and
 * result framing, which between them are most of what actually breaks for a
 * consumer. A harness that took the shortcut would be green about a path nobody
 * ships.
 *
 * But a test suite that needs a listening server is a test suite that fails on
 * a laptop with a busy port, and flakiness in a lab is worse than in an app —
 * the whole output is a judgement about someone else's code.
 *
 * So the socket is the ONLY thing removed. `Http::fake()` intercepts the
 * outbound request and re-dispatches it through the application's own HTTP
 * kernel, which means:
 *
 *   - prism-mcp's real client builds the request,
 *   - laravel/mcp's real route and `FlowBuilderServer` handle it,
 *   - the real JSON-RPC envelope and framing come back,
 *   - and the real client parses them.
 *
 * Everything except TCP. That is a deliberate, stated boundary rather than a
 * convenience: if a bug can only appear on a real socket, this will not find it,
 * and the live site at `flabs.gen` is where that path is exercised for real.
 */
final class McpLoopback
{
    /**
     * Install the loopback for the configured flow server.
     *
     * Only the flow server's URL is intercepted. A stray call to any other host
     * still fails loudly, which matters in a package whose entire subject is
     * talking to servers you do not own — silently absorbing an unexpected
     * outbound request is the last behaviour this harness should have.
     */
    public static function install(): void
    {
        $url = (string) config('prism-mcp.servers.flow.url');
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

        Http::fake([
            $url => static function (ClientRequest $request) use ($path) {
                $response = app()->handle(
                    Request::create(
                        uri: '/'.$path,
                        method: $request->method(),
                        server: self::serverHeaders($request->headers()),
                        content: $request->body(),
                    )
                );

                return Http::response(
                    $response->getContent(),
                    $response->getStatusCode(),
                    // `Mcp-Session-Id` rides the RESPONSE headers and the client
                    // reads it back on the next call. Dropping headers here
                    // would break session continuity in a way that looks like a
                    // server bug.
                    collect($response->headers->all())
                        ->map(static fn (array $v) => $v[0] ?? '')
                        ->all(),
                );
            },
        ]);
    }

    /**
     * Translate client headers into the `$_SERVER` shape `Request::create` wants.
     *
     * `Content-Type` and `Accept` are the two that decide whether laravel/mcp
     * accepts the request at all, so they are not optional conveniences.
     *
     * @param  array<string,array<int,string>>  $headers
     * @return array<string,string>
     */
    private static function serverHeaders(array $headers): array
    {
        $server = [];

        foreach ($headers as $name => $values) {
            $value = is_array($values) ? ($values[0] ?? '') : (string) $values;
            $key = 'HTTP_'.str_replace('-', '_', strtoupper($name));
            $server[$key] = $value;

            if (strtolower($name) === 'content-type') {
                $server['CONTENT_TYPE'] = $value;
            }
        }

        return $server;
    }
}
