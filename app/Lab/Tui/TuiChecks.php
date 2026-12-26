<?php

declare(strict_types=1);

namespace App\Lab\Tui;

use App\Lab\LaravelHost\StepBook;

/** The oracle reads original protocol replies and terminal bytes independently. */
final class TuiChecks
{
    public const STEPS = ['terminal', 'multiline', 'scrollback', 'pillbox', 'theme', 'bridge'];

    public static function evaluate(array $capture, int $exit): array
    {
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        $book->is('terminal', 'schema', $capture['schema'] ?? null, 'flabs.tui-consumer.v1', 'a complete real terminal capture is required');
        $book->is('terminal', 'driver exit', $exit, 0, 'a partial driver cannot pass');
        $book->is('terminal', 'child exit', $capture['child_exit'] ?? null, 0, 'the actual app must finish successfully');
        $book->is('bridge', 'initialized notification', $capture['client_notifications'] ?? null, [['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => []]], 'acknowledge the real MCP initialization before tool calls');
        foreach (['stdin_tty' => true, 'stdout_tty' => true, 'cols' => 90, 'rows' => 30] as $key => $want) {
            $book->is('terminal', $key, $capture['terminal'][$key] ?? null, $want, 'assert the real requested pseudo-terminal rather than a fake renderer');
        }
        foreach (['child_stopped' => true, 'remaining_owned' => [], 'bridge_closed' => true] as $key => $want) {
            $book->is('terminal', $key, $capture['cleanup'][$key] ?? null, $want, 'all owned processes and the private MCP connection must close');
        }
        $exchange = static function (string $label, string $method, array $params) use ($book, $capture): array {
            $row = $capture['exchanges'][$label] ?? [];
            $request = $row['request'] ?? [];
            $response = $row['response'] ?? [];
            $book->is('bridge', $label.' request framing', $request['jsonrpc'] ?? null, '2.0', 'retain actual external JSON-RPC requests');
            $book->is('bridge', $label.' response framing', $response['jsonrpc'] ?? null, '2.0', 'retain actual external JSON-RPC replies');
            $book->is('bridge', $label.' method', $request['method'] ?? null, $method, 'the expected public transport method is exercised');
            $book->is('bridge', $label.' id', isset($request['id']) && ($response['id'] ?? null) === $request['id'], true, 'request and response ids agree');
            foreach ($params as $key => $want) {
                $book->is('bridge', $label.' '.$key, $request['params'][$key] ?? null, $want, 'the intended surface and action are addressed');
            }

            return is_array($response['result'] ?? null) ? $response['result'] : [];
        };
        $tool = static function (string $label, string $name, array $args, bool $refused = false) use ($book, $exchange): mixed {
            $reply = $exchange($label, 'tools/call', ['name' => $name, 'arguments' => $args]);
            $book->is('bridge', $label.' refused', $reply['isError'] ?? false, $refused, 'valid actions work and invalid actions refuse');
            $text = $reply['content'][0]['text'] ?? null;
            $book->is('bridge', $label.' content', ($reply['content'][0]['type'] ?? null) === 'text' && is_string($text) && $text !== '', true, 'a missing reply never earns credit');

            return is_string($text) ? json_decode($text, true) : null;
        };
        $read = static function (string $label, string $id, string $kind) use ($book, $tool): array {
            $value = $tool($label, 'tui_surface_read', ['id' => $id]);
            $book->is('bridge', $label.' surface', $value['id'] ?? null, $id, 'read the actual mounted surface');
            $book->is('bridge', $label.' kind', $value['kind'] ?? null, $kind, 'a host-created substitute cannot stand in for a package component');

            return is_array($value['state'] ?? null) ? $value['state'] : [];
        };
        $initialize = $exchange('initialize', 'initialize', ['protocolVersion' => '2025-11-25']);
        $book->is('bridge', 'protocol', $initialize['protocolVersion'] ?? null, '2025-11-25', 'perform the real MCP handshake');
        $tools = $exchange('tools', 'tools/list', []);
        $names = array_column($tools['tools'] ?? [], 'name');
        $book->is('bridge', 'required tools', array_values(array_diff(['tui_surfaces_list', 'tui_surface_read', 'tui_action_invoke'], $names)), [], 'discover the published TUI bridge');
        $book->is('bridge', 'human confirmation', in_array('tui_action_confirm', $names, true), false, 'the default human confirmation boundary remains intact');
        $surfaces = $tool('surfaces', 'tui_surfaces_list', []);
        $surfaceKinds = is_array($surfaces) ? array_column($surfaces, 'kind', 'id') : [];
        foreach (['compose' => 'multiline-input', 'tags:add' => 'input', 'host' => 'fixture-host'] as $id => $kind) {
            $book->is('bridge', $id.' mounted', $surfaceKinds[$id] ?? null, $kind, 'the external client reaches the actual mounted registry');
        }
        $typed = $read('typed', 'compose', 'multiline-input');
        $book->is('multiline', 'edited value', $typed['value'] ?? null, "alpha\nbeta", 'real keyboard input includes Alt+Enter, backspace and correction');
        $pills = $read('pills', 'host', 'fixture-host');
        $book->is('multiline', 'submitted value', $pills['submits'] ?? null, ["alpha\nbeta"], 'Enter submits the real multiline value exactly once');
        $book->is('pillbox', 'committed tags', $pills['tags'] ?? null, ['one', 'two'], 'comma and Enter both commit through the controlled Pillbox');
        $book->is('pillbox', 'actual focus', $pills['focus'] ?? null, 'tags:add', 'wait for the public focus manager after Tab before typing into the tag input');
        $set = $tool('set', 'tui_action_invoke', ['surfaceId' => 'compose', 'command' => 'set', 'input' => ['value' => 'bridge-value']]);
        $book->is('bridge', 'set executed', $set['executed'] ?? null, true, 'invoke the package surface command over MCP');
        $bridge = $read('bridge-read', 'compose', 'multiline-input');
        $book->is('bridge', 'set value', $bridge['value'] ?? null, 'bridge-value', 'the actual component reads back the MCP update');
        $submit = $tool('submit', 'tui_action_invoke', ['surfaceId' => 'compose', 'command' => 'submit']);
        $book->is('bridge', 'submit executed', $submit['executed'] ?? null, true, 'the mounted component submits through its command');
        $final = $read('final', 'host', 'fixture-host');
        $book->is('bridge', 'submissions', $final['submits'] ?? null, ["alpha\nbeta", 'bridge-value'], 'MCP reaches the same real app callback as the keyboard');
        $book->is('bridge', 'refused callbacks', $final['forbidden_calls'] ?? null, 0, 'a refused action must never reach the host callback');
        $book->is('pillbox', 'tags retained', $final['tags'] ?? null, ['one', 'two'], 'bridge operations never replace unrelated controlled state');
        $tool('unknown-surface', 'tui_surface_read', ['id' => 'missing'], true);
        $tool('unknown-action', 'tui_action_invoke', ['surfaceId' => 'compose', 'command' => 'missing'], true);
        $tool('observe-action', 'tui_action_invoke', ['surfaceId' => 'host', 'command' => 'observe'], true);
        foreach (['default' => 36, 'custom' => 35] as $stage => $color) {
            $output = (string) ($capture['output'][$stage] ?? '');
            $book->is('theme', $stage.' primary', self::coloredLiteral($output, '[one]', $color), true, 'judge actual cyan or magenta foreground independently of valid terminal resets');
            $book->is('pillbox', $stage.' second tag', str_contains($output, '[two]'), true, 'both committed tags render in the real terminal');
        }
        $all = (string) ($capture['output']['all'] ?? '');
        foreach (['COMMIT_1', 'COMMIT_2'] as $marker) {
            $book->is('scrollback', $marker, substr_count($all, $marker), 1, 'committed output is emitted once while live state and theme change');
        }

        return $book->result((array) ($capture['errors'] ?? []));
    }

    /** Interpret SGR foreground state without using the package renderer as its oracle. */
    private static function coloredLiteral(string $output, string $literal, int $wanted): bool
    {
        $tokens = preg_split('/(\x1b\].*?(?:\x07|\x1b\\\\)|\x1b\[[0-?]*[ -\/]*[@-~]|\x1b.)/s', $output, flags: PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $foreground = null;
        $matched = 0;
        foreach ($tokens ?: [] as $token) {
            if (str_starts_with($token, "\x1b")) {
                if (preg_match('/^\x1b\[([0-9;]*)m$/D', $token, $match)) {
                    $codes = array_map('intval', explode(';', $match[1]));
                    for ($i = 0; $i < count($codes); $i++) {
                        $code = $codes[$i];
                        if ($code === 0 || $code === 39) {
                            $foreground = null;
                        } elseif (($code >= 30 && $code <= 37) || ($code >= 90 && $code <= 97)) {
                            $foreground = $code;
                        } elseif ($code === 38 || $code === 48) {
                            if ($code === 38) {
                                $foreground = null;
                            }
                            // Extended-color channels are data, never independent SGR codes.
                            $mode = $codes[++$i] ?? null;
                            $i += $mode === 2 ? 3 : ($mode === 5 ? 1 : count($codes));
                        }
                    }
                    if ($foreground !== $wanted) {
                        $matched = 0;
                    }
                } else {
                    $matched = 0;
                }

                continue;
            }
            for ($i = 0; $i < strlen($token); $i++) {
                $byte = $token[$i];
                if ($foreground !== $wanted || ord($byte) < 32 || ord($byte) === 127) {
                    $matched = 0;

                    continue;
                }
                $matched = $byte === $literal[$matched] ? $matched + 1 : ($byte === $literal[0] ? 1 : 0);
                if ($matched === strlen($literal)) {
                    return true;
                }
            }
        }

        return false;
    }
}
