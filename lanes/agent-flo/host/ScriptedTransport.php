<?php

declare(strict_types=1);

namespace LabAgentFlo;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Script only HTTP replies. Native Prism/harness dispatch every offered tool. */
final class ScriptedTransport
{
    public const URL = 'https://agent-flo-script.invalid';

    private array $requests = [];

    private int $bytes = 0;

    private int $attempts = 0;

    public function __construct(
        private readonly array $script,
        private readonly int $maxResponses,
        private readonly int $maxResultBytes,
        private readonly int $maxEvidenceBytes,
    ) {
        if (min($maxResponses, $maxResultBytes, $maxEvidenceBytes) < 1 || count($script) > $maxResponses) {
            throw new RuntimeException('Invalid agent-flo scripted transport limits.');
        }
    }

    public function install(): void
    {
        // Laravel accumulates fake callbacks; a previous exhausted program must
        // not intercept the next scenario's requests in the same consumer.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $this->attempts++;
            if ($request->method() !== 'POST' || $request->url() !== self::URL.'/messages') {
                throw new RuntimeException('Unexpected agent-flo model request; external network is forbidden.');
            }
            $index = count($this->requests);
            $step = $this->script[$index] ?? throw new RuntimeException('Agent-flo scripted responses exhausted.');
            if ($index >= $this->maxResponses) {
                throw new RuntimeException('Agent-flo scripted response limit exceeded.');
            }
            $payload = $request->data();
            if (($payload['model'] ?? null) !== 'lab-scripted') {
                throw new RuntimeException('Unexpected agent-flo scripted model.');
            }
            $tools = array_column($payload['tools'] ?? [], 'name');
            $expected = $step['tools'];
            sort($tools);
            sort($expected);
            if ($tools !== $expected) {
                throw new RuntimeException('Agent-flo offered tools differ from the script.');
            }
            $results = self::results($payload);
            foreach ($results as $content) {
                if (strlen($content) > $this->maxResultBytes) {
                    throw new RuntimeException('Agent-flo actual tool result exceeds the configured limit.');
                }
            }
            foreach ($step['results'] ?? [] as $id => $sentinel) {
                if (! isset($results[$id]) || ! str_contains($results[$id], $sentinel)) {
                    throw new RuntimeException('Missing actual tool result: '.$id.'.');
                }
            }
            $this->bytes += strlen(json_encode($payload, JSON_THROW_ON_ERROR));
            if ($this->bytes > $this->maxEvidenceBytes) {
                throw new RuntimeException('Agent-flo captured evidence exceeds the configured limit.');
            }
            // Retain actual requests/results, never headers or a credential.
            $this->requests[] = $payload;
            $content = is_callable($step['reply']) ? ($step['reply'])($payload) : $step['reply'];
            $calls = array_filter($content, static fn (array $part): bool => ($part['type'] ?? null) === 'tool_use');

            return Http::response([
                'id' => 'lab_reply_'.$index, 'type' => 'message', 'role' => 'assistant',
                'model' => 'lab-scripted', 'content' => $content,
                'stop_reason' => $calls === [] ? 'end_turn' : 'tool_use', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 0, 'output_tokens' => 0],
            ]);
        });
    }

    public static function results(array $payload): array
    {
        $results = [];
        foreach ($payload['messages'] ?? [] as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $part) {
                if (($part['type'] ?? null) === 'tool_result' && is_string($part['tool_use_id'] ?? null)) {
                    $value = $part['content'] ?? '';
                    $results[$part['tool_use_id']] = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
                }
            }
        }

        return $results;
    }

    public function assertConsumed(): void
    {
        if (count($this->requests) !== count($this->script)) {
            throw new RuntimeException('Agent-flo scripted replies were not all consumed.');
        }
    }

    public function receipt(): array
    {
        return ['scripted_http_requests' => count($this->requests), 'http_attempts' => $this->attempts, 'external_model_calls' => 0,
            'cost_usd' => 0, 'evidence_bytes' => $this->bytes, 'requests' => $this->requests];
    }
}
