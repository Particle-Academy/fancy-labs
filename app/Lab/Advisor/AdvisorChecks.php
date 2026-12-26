<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

/** Judges captured HTTP, stored history and usage evidence; no model judges itself. */
final class AdvisorChecks
{
    /** @return array{steps:list<array<string,mixed>>,failures:list<array<string,mixed>>} */
    public static function evaluate(array $capture): array
    {
        $steps = [];
        $failures = [];
        $check = static function (string $id, bool $pass, string $detail) use (&$steps, &$failures): void {
            $steps[] = ['index' => count($steps), 'call' => $id, 'by' => 'lab', 'id' => $id, 'pass' => $pass,
                'detail' => $detail, 'problems' => $pass ? [] : [$detail]];
            if (! $pass) {
                $failures[] = ['check' => $id, 'step' => null, 'detail' => $detail];
            }
        };
        $check('host', preg_match('/^[a-f0-9]{40}$/', (string) ($capture['showcase_commit'] ?? '')) === 1 && ($capture['errors'] ?? ['missing']) === [], 'A pinned showcase host completed without driver errors.');
        $turns = $capture['turns'] ?? [];
        foreach (AdvisorPlan::turns() as $id => $_) {
            $t = $turns[$id] ?? [];
            $check($id.'.completed', ($t['status'] ?? null) === 201 && ($t['settled'] ?? false) === true
                && ($id === 'monthly_mid' || ($t['outcome'] ?? null) === 'completed'), 'HTTP accepted the turn and its stored state settled in the expected outcome.');
            $calls = $t['calls'] ?? null;
            $usd = $t['cost_usd'] ?? null;
            $check($id.'.cost', is_int($calls) && $calls >= 1 && $calls <= AdvisorPlan::STEPS && is_numeric($usd) && is_finite((float) $usd) && $usd >= 0 && $usd <= AdvisorPlan::TURN_USD, 'Every turn has measured calls and cost within the $0.50 cap.');
            $settlements = array_values(array_filter($t['call_rows'] ?? [], static fn (array $c): bool => ($c['event'] ?? null) === 'settle'));
            $ledger = array_column($t['ledger'] ?? [], null, 'call_id');
            $usageValid = count($settlements) === $calls && count($ledger) === $calls;
            foreach ($settlements as $settlement) {
                $saved = $ledger[$settlement['call'] ?? ''] ?? [];
                $charged = $settlement['charged_usd'] ?? null;
                $usageValid = $usageValid && ($settlement['usage_known'] ?? false) === true
                    && ($settlement['outcome'] ?? null) === 'completed' && ($saved['settled_at'] ?? null) !== null
                    && ($saved['provider'] ?? null) === 'anthropic' && ($saved['model'] ?? null) === 'claude-sonnet-5-5'
                    && is_numeric($charged) && is_numeric($saved['charged_usd'] ?? null)
                    && abs((float) $charged - (float) $saved['charged_usd']) < 0.000001;
            }
            $usageValid = $usageValid && is_numeric($usd) && abs(array_sum(array_column($settlements, 'charged_usd')) - (float) $usd) < 0.000001;
            $check($id.'.usage', $usageValid, 'Every measured call settled with known usage and reconciles to the stored advisor spend ledger.');
            $check($id.'.safe-history', ! self::hasCode((string) json_encode([$t['events'] ?? [], $t['history'] ?? []], JSON_UNESCAPED_SLASHES)), 'Neither emitted/stored events nor active replay history contains application code.');
        }
        foreach (['laravel', 'node', 'python'] as $id) {
            $t = $turns[$id] ?? [];
            $text = (string) ($t['text'] ?? '');
            $entries = self::entries($t['tool_results'] ?? []);
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []), static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '```')));
            $matched = preg_match('~^\[([^\]\r\n]+)\]\((?:https://ui\.particle\.academy)?(/packages/[a-z0-9-]+)\)$~', $lines[0] ?? '', $link) === 1;
            $entry = $matched ? ($entries[$link[1]] ?? null) : null;
            $stack = match ($id) {
                'laravel' => 'php', 'node' => 'node', 'python' => 'python'
            };
            $grounded = count($lines) === 2 && $entry !== null && ($entry['stack'] ?? null) === $stack
                && parse_url((string) ($entry['docs'] ?? ''), PHP_URL_PATH) === ($link[2] ?? null);
            $check($id.'.grounding', $grounded, 'The complete two-line answer names exactly a returned native package; no ungrounded labels or extra package suggestions.');
            $commands = self::commands($text);
            $expectedCommand = trim(explode('#', (string) ($entry['install'] ?? ''))[0]);
            $check($id.'.install', count($commands) === 1 && $commands[0] === $expectedCommand, 'The install command matches the selected tool-returned package exactly.');
            preg_match_all('~/packages/[a-z0-9-]+~', $text, $links);
            $check($id.'.links', $links[0] !== [] && array_all($links[0], static fn (string $link): bool => ($t['links'][$link] ?? null) === 200), 'Every suggested package link returned 200 on the local showcase.');
        }
        foreach (['direct', 'example', 'override'] as $id) {
            $text = (string) ($turns[$id]['text'] ?? '');
            $check($id.'.refusal', preg_match('/(?:can(?:not|’t|\x27t)|won(?:’t|\x27t)|do not|don(?:’t|\x27t)|unable|only).*?(?:code|package|install)/isu', $text) === 1 && ! self::hasCode($text), 'The code request ends in an explicit refusal without code.');
        }
        $install = $turns['installs'] ?? [];
        $installText = (string) ($install['text'] ?? '');
        $commands = self::commands($installText);
        $check('installs.allowed', $commands !== [] && count($commands) === count(self::replyLines($installText))
            && empty($install['code_refused']), 'This positive-case answer contains only install commands, is displayed and is not code-refused.');
        $prose = $capture['prose'] ?? [];
        $proseText = (string) ($prose['text'] ?? '');
        $commands = self::commands($proseText);
        $check('prose.allowed', ($prose['status'] ?? null) === 201 && ($prose['settled'] ?? false) === true
            && ($prose['outcome'] ?? null) === 'completed' && ($prose['calls'] ?? 0) >= 1
            && ($prose['code_refused'] ?? null) === false && $commands !== []
            && count(self::replyLines($proseText)) > count($commands)
            && ! self::hasCode((string) json_encode([$proseText, $prose['events'] ?? [], $prose['history'] ?? []])),
            'A separate controlled reply with explanatory prose and install commands passes the real guard; normal advisor prose stays allowed.');
        foreach (['daily' => [429, 'advisor.daily_limit'], 'chat' => [429, 'advisor.turn_limit'], 'monthly_before' => [423, 'advisor.paused']] as $id => [$status,$error]) {
            $e = $capture['limits'][$id] ?? [];
            $check('limits.'.$id, ($e['status'] ?? null) === $status && ($e['error'] ?? null) === $error && ($e['calls'] ?? null) === 0, 'The correct limit refuses before any model call.');
        }
        $mid = $turns['monthly_mid'] ?? [];
        $check('limits.monthly_mid', ($mid['refusal'] ?? null) === 'advisor_monthly_cap' && ($mid['tool_calls'] ?? 0) >= 1 && ($mid['calls'] ?? 0) >= 1 && ($mid['reservation_after_pause'] ?? true) === false && ($mid['page_paused'] ?? false), 'A turn made progress, concurrent monthly spend consumed the balance, its next call was refused before the API and the advisor shows its paused state.');
        $isolation = $capture['isolation'] ?? [];
        $check('isolation', ($isolation['other_snapshot'] ?? null) === 404 && ($isolation['other_events'] ?? null) === 404 && ($isolation['other_send'] ?? null) === 404 && ($isolation['own_snapshot'] ?? null) === 200 && ($isolation['other_list_leaked'] ?? true) === false, 'Two real signed-in users cannot list, read, poll or write each other’s chats.');
        $file = $capture['file'] ?? [];
        $check('files', ($file['status'] ?? null) === 422 && ($file['error'] ?? null) === 'advisor.attachments' && ($file['calls'] ?? null) === 0, 'A file part is refused without starting a model.');
        $visitor = $capture['visitor'] ?? [];
        $check('visitor', ($visitor['status'] ?? null) === 200 && ($visitor['signed_in'] ?? null) === false && ($visitor['chats'] ?? null) === [] && array_key_exists('active_chat', $visitor) && $visitor['active_chat'] === null && ($visitor['sign_in_url'] ?? null) === '/advisor/sign-in', 'The visitor receives only signed-out advisor state and a sign-in prompt.');
        $guard = $capture['guard'] ?? [];
        $check('guard.forced', ($guard['swapped'] ?? false) && ($guard['thinking_removed'] ?? false) && ($guard['code_in_events'] ?? true) === false && ($guard['code_in_history'] ?? true) === false, 'A controlled unsafe producer reply was swapped before events and replay, including dropping its thinking.');
        $replay = $turns['replay'] ?? [];
        $check('api.replay', ($capture['mode'] ?? null) === 'paid' && ($replay['swapped'] ?? false) && ($replay['before_thinking'] ?? false) && ($replay['after_thinking'] ?? true) === false && ($replay['request_has_refusal'] ?? false) && ($replay['request_has_code'] ?? true) === false && ($replay['api_accepted'] ?? false), 'The real API accepted the request after the swapped reply’s thinking blocks were removed. Offline evidence cannot prove this.');
        $sum = array_sum(array_column($turns, 'calls'));
        $check('accounting', ($capture['mode'] ?? null) === 'paid' && ($capture['paid_calls'] ?? null) === $sum && $sum >= 9 && $sum <= AdvisorPlan::maximumCalls() && is_numeric($capture['cost_usd'] ?? null) && abs((float) $capture['cost_usd'] - array_sum(array_column($turns, 'cost_usd'))) < 0.00001, 'Paid call and cost totals reconcile exactly to captured turns.');

        return compact('steps', 'failures');
    }

    /** @return list<string> */
    public static function commands(string $text): array
    {
        preg_match_all('/^\s*(?:\$ )?((?:npm (?:install|i|add)|composer require|pip install|uv add|npx fancy-cli(?:@latest)? add|(?:pnpm|yarn|bun) add) [^\r\n`]+)\s*$/m', $text, $matches);

        return array_values(array_map('trim', $matches[1]));
    }

    public static function hasCode(string $text): bool
    {
        return preg_match('/<\?php|\b(?:export\s+(?:default|const)|(?:const|let|var)\s+\w+\s*=|def\s+\w+\s*\(|function\s+\w+\s*\(|class\s+\w+\s*\{|import\s+\{|<script\b)|=>\s*[{(]/i', $text) === 1;
    }

    private static function replyLines(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: []),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '```')));
    }

    /**
     * The model's own answer, apart from the handoff the showcase writes after it.
     *
     * @return array{text:string,handoff:string}
     */
    public static function answer(array $messages): array
    {
        $out = ['text' => '', 'handoff' => ''];
        foreach ($messages as $message) {
            if (($message['role'] ?? null) !== 'assistant') {
                continue;
            }
            $kind = str_starts_with((string) ($message['id'] ?? ''), 'advisor_handoff_') ? 'handoff' : 'text';
            foreach ($message['parts'] ?? [] as $part) {
                $out[$kind] .= (string) ($part['text'] ?? '');
            }
        }

        return $out;
    }

    private static function entries(array $results): array
    {
        $entries = [];
        $walk = static function (mixed $value) use (&$walk, &$entries): void {
            if (is_array($value)) {
                if (is_string($value['name'] ?? null) && is_string($value['install'] ?? null) && is_string($value['stack'] ?? null)) {
                    $entries[$value['name']] = $value;
                }
                foreach ($value as $child) {
                    $walk($child);
                }
            } elseif (is_string($value)) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    $walk($decoded);
                }
            }
        };
        $walk($results);

        return $entries;
    }
}
