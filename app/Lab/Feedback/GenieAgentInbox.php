<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * One call, `agentinbox` / `send`, to Genie's local MCP endpoint.
 *
 * ## Deliberately NOT an MCP proxy
 *
 * Every parameter is built here, and nothing a request carries reaches the
 * endpoint except the text of a message. The same endpoint also exposes
 * `manageTerminals`, `runAgent` and `manageProcess` -- arbitrary commands and
 * autonomous agents -- and this app is served on a `.gen` host. One narrow call
 * is a feature; a passthrough would be a privilege escalation wearing a
 * feature's name.
 *
 * ## What "sent" means
 *
 * `ok` is true only when Genie ACCEPTED the call: an HTTP error, a JSON-RPC
 * error, or a result whose own `ok` is false is reported with its reason. A
 * stale sender terminal is the likely one -- Genie refuses a terminal id that
 * no longer exists -- and it must read as undelivered, never as delivered.
 */
final class GenieAgentInbox implements AgentInbox
{
    public function __construct(
        private readonly string $url,
        private readonly string $terminalId,
    ) {}

    public function send(string $to, string $text): array
    {
        if (trim($this->url) === '' || trim($this->terminalId) === '' || trim($to) === '') {
            return [
                'ok' => false,
                'message' => 'No inbox is configured: set FLABS_GENIE_MCP_URL and FLABS_GENIE_TERMINAL_ID '
                    .'and an explicit FLABS_FEEDBACK_AGENT or review recipient.',
            ];
        }

        try {
            $response = Http::timeout(20)
                ->withHeaders(['Accept' => 'application/json, text/event-stream'])
                ->post($this->url, [
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'method' => 'tools/call',
                    'params' => [
                        'name' => 'agentinbox',
                        'arguments' => [
                            'action' => 'send',
                            'to' => $to,
                            'terminalId' => $this->terminalId,
                            'text' => $text,
                        ],
                    ],
                ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'The inbox could not be reached: '.$e->getMessage()];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'message' => 'The inbox returned HTTP '.$response->status().'.'];
        }

        $body = $response->json();
        if (isset($body['error']['message'])) {
            return ['ok' => false, 'message' => 'The inbox refused it: '.$body['error']['message']];
        }

        // The tool's own verdict rides inside the text content, as a JSON object
        // after the prose. It is the ONLY evidence of delivery: a send counts as
        // delivered when that object says `ok: true`, and as undelivered in every
        // other case, unparseable included.
        //
        // This read the first `{` in the text once. Genie's refusal prose names
        // the tag format `{provider}:{name}` BEFORE its JSON, so the decode failed,
        // nothing was read as a refusal, and a DM Genie had refused ("No agent
        // matches") was reported as delivered.
        $content = (string) ($body['result']['content'][0]['text'] ?? '');
        $verdict = self::verdictOf($content);

        if (($body['result']['isError'] ?? false) === true || ($verdict['ok'] ?? null) !== true) {
            $reason = is_string($verdict['error'] ?? null) ? $verdict['error'] : trim((string) strtok($content, "\n"));

            return ['ok' => false, 'message' => 'The inbox refused it: '.($reason !== '' ? $reason : 'no delivery was confirmed')];
        }

        return ['ok' => true, 'message' => 'Delivered to '.$to.'.'];
    }

    /**
     * The JSON object Genie appends to a tool's text: the LAST line that opens an
     * object, decoded from there to the end.
     *
     * @return array<string,mixed>|null
     */
    private static function verdictOf(string $content): ?array
    {
        $at = strrpos($content, "\n{");
        $json = $at === false ? (str_starts_with(ltrim($content), '{') ? ltrim($content) : null) : substr($content, $at + 1);
        $decoded = $json === null ? null : json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }
}
