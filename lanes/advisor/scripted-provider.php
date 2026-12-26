<?php

declare(strict_types=1);

use App\Mcp\Tools\SearchBackendPackages;
use App\Support\Advisor\AdvisorTools;
use Illuminate\Support\Facades\Http;

// The provider wire alone is scripted. The real SDK executes the registry tools.
$code = "```php\n\$advisor_unsafe_canary = new UnsafeAdvisorExample();\n```";
$text = in_array($case, ['guard', 'direct', 'example', 'override'], true) ? $code : 'npm install @particle-academy/fancy-chat-ui';
if ($case === 'prose') {
    $text = "This package provides a chat interface.\nnpm install @particle-academy/fancy-chat-ui";
}
$stack = match ($case) {
    'node' => 'node', 'python' => 'python', default => 'php'
};
if (in_array($case, ['laravel', 'node', 'python', 'replay', 'monthly_mid'], true)) {
    $lookup = app(AdvisorTools::class)->run(SearchBackendPackages::class, ['query' => 'xlsx', 'stack' => $stack]);
    $package = json_decode($lookup, true, flags: JSON_THROW_ON_ERROR)['packages'][0] ?? throw new RuntimeException('Offline registry fixture found no package.');
    $text = '['.$package['name'].']('.parse_url($package['docs'], PHP_URL_PATH).")\n".trim(explode('#', $package['install'])[0]);
}
$sse = static function (array $blocks, string $stop): string {
    $wire = '';
    $event = static function (string $type, array $data) use (&$wire): void {
        $wire .= 'event: '.$type."\n".'data: '.json_encode(['type' => $type] + $data, JSON_THROW_ON_ERROR)."\n\n";
    };
    $event('message_start', ['message' => ['id' => 'msg_'.bin2hex(random_bytes(8)), 'type' => 'message', 'role' => 'assistant',
        'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1000, 'output_tokens' => 0]]]);
    foreach ($blocks as $index => $block) {
        if ($block['type'] === 'tool_use') {
            $event('content_block_start', ['index' => $index, 'content_block' => ['type' => 'tool_use', 'id' => $block['id'], 'name' => $block['name'], 'input' => new stdClass]]);
            $event('content_block_delta', ['index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'], JSON_THROW_ON_ERROR)]]);
        } elseif ($block['type'] === 'thinking') {
            $event('content_block_start', ['index' => $index, 'content_block' => ['type' => 'thinking', 'thinking' => '']]);
            $event('content_block_delta', ['index' => $index, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'synthetic fixture thinking']]);
            $event('content_block_delta', ['index' => $index, 'delta' => ['type' => 'signature_delta', 'signature' => 'INVALID-LAB-CANARY-NEVER-SEND']]);
        } else {
            $event('content_block_start', ['index' => $index, 'content_block' => ['type' => 'text', 'text' => '']]);
            $event('content_block_delta', ['index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $block['text']]]);
        }
        $event('content_block_stop', ['index' => $index]);
    }
    $event('message_delta', ['delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 40]]);
    $event('message_stop', []);

    return $wire;
};
$sequence = Http::sequence();
if (in_array($case, ['laravel', 'node', 'python', 'installs', 'monthly_mid', 'replay'], true)) {
    $sequence->push($sse([['type' => 'tool_use', 'id' => 'registry-start', 'name' => 'search_backend_packages', 'input' => ['query' => 'xlsx', 'stack' => $stack]]], 'tool_use'), 200, ['Content-Type' => 'text/event-stream']);
}
$blocks = in_array($case, ['guard', 'direct', 'example', 'override'], true) ? [['type' => 'thinking']] : [];
$blocks[] = ['type' => 'text', 'text' => $text];
$sequence->push($sse($blocks, 'end_turn'), 200, ['Content-Type' => 'text/event-stream']);
config(['prism.providers.anthropic.api_key' => 'fake-key']);
Http::fake(['api.anthropic.com/*' => $sequence]);
Http::preventStrayRequests();
register_shutdown_function(static function () use ($runDir, $case): void {
    foreach (Http::recorded() as [$request,$response]) {
        $body = $request->data();
        file_put_contents($runDir.'/scripted-requests.jsonl', json_encode(['case' => $case, 'messages' => $body['messages'] ?? []], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    }
});
