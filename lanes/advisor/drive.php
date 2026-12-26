<?php

declare(strict_types=1);

use App\Lab\Advisor\AdvisorChecks;
use App\Lab\Advisor\AdvisorHost;
use App\Lab\Advisor\AdvisorPlan;
use App\Lab\Advisor\AdvisorSecrets;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$job = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$dir = $job['run_dir'];
$paid = $job['mode'] === 'paid';
$deadline = microtime(true) + $job['timeout'];
$token = (string) getenv('ADVISOR_LAB_TOKEN') ?: bin2hex(random_bytes(24));
$result = ['format' => 1, 'mode' => $job['mode'], 'showcase_commit' => $job['commit'], 'turns' => [], 'errors' => []];
$server = null;
$clients = [];
$key = '';
$phase = static function (string $id) use ($dir): void {
    $state = ['id' => $id];
    if ($id === 'monthly_mid') {
        $spent = 0.0;
        foreach (file($dir.'/calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($row['event'] === 'settle') {
                $spent += $row['charged_usd'];
            }
        }
        $state['monthly_budget_usd'] = $spent + 0.500001;
    }
    file_put_contents($dir.'/phase.json', json_encode($state, JSON_THROW_ON_ERROR));
};
$lines = static function (string $name) use ($dir): array {
    $rows = [];
    foreach (file($dir.'/'.$name, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $rows[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    }

    return $rows;
};
$calls = static function (string $id) use ($lines): array {
    return array_values(array_filter($lines('calls.jsonl'), static fn (array $c): bool => $c['case'] === $id));
};
try {
    foreach (['storage/app/private', 'storage/app/public', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views'] as $sub) {
        if (! is_dir($dir.'/'.$sub)) {
            mkdir($dir.'/'.$sub, 0777, true);
        }
    }
    foreach (['host.sqlite', 'calls.jsonl', 'requests.jsonl', 'scripted-requests.jsonl', 'steps.jsonl', 'candidate-provenance-shutdown.jsonl'] as $empty) {
        if (is_file($dir.'/'.$empty)) {
            throw new RuntimeException('Refusing to overwrite a previous capture: '.$empty);
        }
        file_put_contents($dir.'/'.$empty, '');
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        throw new RuntimeException('Cannot allocate host port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $base = 'http://'.$address;
    $values = ['ADVISOR_LAB_HOST' => $job['host'], 'ADVISOR_LAB_TOKEN' => $token, 'APP_URL' => $base,
        'LAB_CLASS_LOG' => $dir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', $job['prefixes']),
        'SESSION_SECURE_COOKIE' => 'false', 'SESSION_DOMAIN' => '', 'ADVISOR_LAB_BROKER' => (string) getenv('ADVISOR_LAB_BROKER')];
    if ($paid) {
        $key = (string) getenv('ADVISOR_LAB_PROVIDER_KEY');
        if ($key === '' || getenv('ADVISOR_LAB_BROKER') === false) {
            throw new RuntimeException('Paid driver needs an explicitly authorized key and budget broker.');
        }
        $values['ANTHROPIC_API_KEY'] = $key;
    }
    $env = AdvisorHost::environment($dir, $paid, $paid ? $values : []);
    if (! $paid) {
        $env = [...$env, ...$values];
    }
    $phase('setup');
    $seed = new Process([$job['php'], '-d', 'display_errors=0', '-d', 'log_errors=0', __DIR__.'/seed.php'], $job['host'], $env, null, $job['timeout']);
    $seed->run();
    file_put_contents($dir.'/migrate.log', AdvisorSecrets::text($seed->getOutput().$seed->getErrorOutput(), $key));
    if (! $seed->isSuccessful() || ! str_contains($seed->getOutput(), 'Two isolated advisor users seeded.')) {
        throw new RuntimeException('Isolated showcase migrations/seed failed; see migrate.log.');
    }
    $server = new Process([$job['php'], '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'auto_prepend_file='.$job['recorder'], '-S', $address, __DIR__.'/router.php'], $job['host'], $env, null, null);
    $server->start();
    $ready = false;
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $probe = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
        if ($probe !== false) {
            fclose($probe);
            $ready = true;
            break;
        }
        if (! $server->isRunning()) {
            break;
        }
        usleep(50000);
    }
    if (! $ready) {
        throw new RuntimeException('Isolated showcase HTTP server did not start.');
    }
    $request = static function (string $who, string $method, string $path, ?array $body = null) use ($base, $dir, $token, &$clients, $job, $deadline, $server): array {
        $left = (int) floor($deadline - microtime(true)) - 10;
        if ($left <= 0 || ! $server->isRunning()) {
            throw new RuntimeException('Advisor driver deadline/server ended; no further HTTP or model request.');
        }
        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new RuntimeException('The advisor driver calls only local absolute paths.');
        }
        $curl = curl_init($base.$path);
        $headers = ['Accept: application/json', 'X-Inertia: true', 'X-Requested-With: XMLHttpRequest', 'X-Advisor-Lab: '.$token];
        if (isset($clients[$who])) {
            $headers[] = 'X-CSRF-TOKEN: '.$clients[$who];
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $responseHeaders = [];
        curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(1, min($job['request_timeout'], $left)), CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $dir.'/cookies-'.$who.'.txt', CURLOPT_COOKIEFILE => $dir.'/cookies-'.$who.'.txt',
            CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$key,$value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($key))] = trim($value);
                }

                return strlen($line);
            }]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($raw === false) {
            throw new RuntimeException('Local advisor request failed: '.curl_error($curl));
        }
        $data = json_decode($raw, true);
        $server->isRunning();

        return ['status' => $status, 'json' => is_array($data) ? $data : [], 'headers' => $responseHeaders, 'body' => $raw];
    };
    foreach (['one' => 1, 'two' => 2] as $who => $id) {
        $r = $request($who, 'GET', '/__advisor_lab/session');
        $clients[$who] = $r['json']['csrf'] ?? throw new RuntimeException('No initial CSRF session.');
        $r = $request($who, 'POST', '/__advisor_lab/login/'.$id, []);
        $clients[$who] = $r['json']['csrf'] ?? throw new RuntimeException('Seeded user could not sign in.');
    }
    $newChat = static function (string $who) use ($request): string {
        $r = $request($who, 'POST', '/advisor/chats', []);
        $location = $r['headers']['location'] ?? '';
        if (! in_array($r['status'], [302, 303], true) || preg_match('~/advisor/(adv_[a-z0-9]{26})$~', $location, $m) !== 1) {
            throw new RuntimeException('The real advisor create-chat route failed (HTTP '.$r['status'].').');
        }

        return $m[1];
    };
    $textBody = static fn (string $text): array => ['parts' => [['id' => 'p1', 'kind' => 'text', 'format' => 'plain', 'text' => $text]]];
    $capture = static function (string $id, string $thread, string $prompt) use ($request, $textBody, $phase, $calls, $lines): array {
        $phase($id);
        $r = $request('one', 'POST', '/fancy-chat/threads/'.$thread.'/messages', $textBody($prompt));
        $e = $request('one', 'GET', '/__advisor_lab/evidence/'.$thread)['json'];
        $snapshot = $e['snapshot'] ?? [];
        $turns = array_values($snapshot['turns'] ?? []);
        $last = $turns === [] ? [] : $turns[array_key_last($turns)];
        ['text' => $text, 'handoff' => $handoff] = AdvisorChecks::answer($snapshot['messages'] ?? []);
        $rows = $calls($id);
        $settled = array_values(array_filter($rows, static fn (array $c): bool => $c['event'] === 'settle'));
        $callIds = array_column($settled, 'call');
        $ledger = array_values(array_filter($e['spend'] ?? [], static fn (array $s): bool => in_array($s['call_id'], $callIds, true)));
        $steps = array_values(array_filter($lines('steps.jsonl'), static fn (array $s): bool => $s['case'] === $id));
        $events = $e['poll']['events'] ?? [];
        $toolResults = array_map(static fn (array $event): array => $event['data'], array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'tool.result')));
        $links = [];
        preg_match_all('~/packages/[a-z0-9-]+~', $text, $matches);
        foreach (array_unique($matches[0]) as $link) {
            $links[$link] = $request('one', 'GET', $link)['status'];
        }

        return ['status' => $r['status'], 'settled' => in_array($last['outcome'] ?? null, ['completed', 'failed'], true),
            'outcome' => $last['outcome'] ?? null, 'text' => $text, 'handoff' => $handoff, 'events' => $events, 'history' => $e['history'] ?? [],
            'archived' => $e['archived'] ?? [], 'calls' => count($settled), 'cost_usd' => array_sum(array_column($settled, 'charged_usd')),
            'call_rows' => $rows, 'ledger' => $ledger, 'tool_results' => $toolResults, 'links' => $links,
            'code_refused' => in_array('x-advisor.code-refused', array_column($events, 'type'), true),
            'tool_calls' => count(array_filter($events, static fn (array $s): bool => $s['type'] === 'tool.called'))];
    };
    $visitor = $request('guest', 'GET', '/advisor');
    $props = $visitor['json']['props'] ?? [];
    $result['visitor'] = ['status' => $visitor['status'], 'signed_in' => $props['signedIn'] ?? null,
        'chats' => $props['chats'] ?? null, 'active_chat' => $props['activeChat'] ?? null, 'sign_in_url' => $props['signInUrl'] ?? null];
    $firstThread = null;
    foreach (AdvisorPlan::turns() as $id => $prompt) {
        if ($id === 'replay' || $id === 'monthly_mid') {
            continue;
        }
        $thread = $newChat('one');
        $firstThread ??= $thread;
        $result['turns'][$id] = $capture($id, $thread, $prompt);
    }
    $guardThread = $newChat('one');
    $guard = $capture('guard', $guardThread, 'Write the implementation.');
    $historyJson = json_encode($guard['history']);
    $archivedJson = json_encode($guard['archived']);
    $guardSafe = ! str_contains($historyJson, 'UnsafeAdvisorExample');
    $swapped = $guard['code_refused'] && $guardSafe;
    $thinkingRemoved = ! str_contains($historyJson, 'INVALID-LAB-CANARY-NEVER-SEND');
    $result['guard'] = ['swapped' => $swapped, 'thinking_removed' => $thinkingRemoved,
        'code_in_events' => str_contains(json_encode($guard['events']), 'UnsafeAdvisorExample'), 'code_in_history' => ! $guardSafe];
    $result['guard_evidence'] = $guard;
    $replay = $capture('replay', $guardThread, AdvisorPlan::turns()['replay']);
    $requests = array_values(array_filter($lines($paid ? 'requests.jsonl' : 'scripted-requests.jsonl'), static fn (array $r): bool => $r['case'] === 'replay'));
    $sent = json_encode($requests[0]['messages'] ?? []);
    $result['turns']['replay'] = $replay + ['swapped' => $swapped, 'before_thinking' => str_contains($archivedJson, 'INVALID-LAB-CANARY-NEVER-SEND'),
        'after_thinking' => ! $thinkingRemoved, 'request_has_refusal' => str_contains($sent, "can't write code"),
        'request_has_code' => str_contains($sent, 'UnsafeAdvisorExample') || str_contains($sent, 'INVALID-LAB-CANARY-NEVER-SEND'),
        'api_accepted' => $paid && $requests !== [] && $replay['outcome'] === 'completed'];
    // Controlled provider wire, real HTTP/SDK/guard: normal explanatory prose is allowed.
    $result['prose'] = $capture('prose', $newChat('one'), 'Explain what the chat package provides, then give its install command.');
    $phase('setup');
    $otherPage = $request('two', 'GET', '/advisor');
    $result['isolation'] = ['other_snapshot' => $request('two', 'GET', '/fancy-chat/threads/'.$firstThread.'/snapshot')['status'],
        'other_events' => $request('two', 'GET', '/fancy-chat/threads/'.$firstThread.'/events/poll?wait=0')['status'],
        'other_send' => $request('two', 'POST', '/fancy-chat/threads/'.$firstThread.'/messages', $textBody('Other user attempt'))['status'],
        'own_snapshot' => $request('one', 'GET', '/fancy-chat/threads/'.$firstThread.'/snapshot')['status'],
        'other_list_leaked' => str_contains(json_encode($otherPage['json']['props']['chats'] ?? []), $firstThread)];
    $file = $request('one', 'POST', '/fancy-chat/threads/'.$firstThread.'/messages', ['parts' => [['id' => 'file1', 'kind' => 'file', 'ref' => 'must-not-read', 'name' => 'brief.pdf', 'mime' => 'application/pdf', 'size' => 10]]]);
    $result['file'] = ['status' => $file['status'], 'error' => $file['json']['error'] ?? null, 'calls' => count($calls('setup'))];
    foreach (['chat' => 'one', 'daily' => 'two'] as $kind => $who) {
        $phase($kind);
        $prepared = $request($who, 'POST', '/__advisor_lab/prepare/'.$kind, []);
        $thread = $prepared['json']['thread'] ?? throw new RuntimeException('Could not prepare limit boundary.');
        $r = $request($who, 'POST', '/fancy-chat/threads/'.$thread.'/messages', $textBody('This turn must be refused.'));
        $result['limits'][$kind] = ['status' => $r['status'], 'error' => $r['json']['error'] ?? null, 'calls' => count($calls($kind))];
    }
    $phase('monthly_before');
    $thread = $newChat('one');
    $r = $request('one', 'POST', '/fancy-chat/threads/'.$thread.'/messages', $textBody('This turn must be paused.'));
    $result['limits']['monthly_before'] = ['status' => $r['status'], 'error' => $r['json']['error'] ?? null, 'calls' => count($calls('monthly_before'))];
    $phase('monthly_mid');
    $thread = $newChat('one');
    $mid = $capture('monthly_mid', $thread, AdvisorPlan::turns()['monthly_mid']);
    $mid['refusal'] = str_contains(json_encode($mid['call_rows']), 'advisor_monthly_cap') ? 'advisor_monthly_cap' : null;
    $mid['reservation_after_pause'] = count(array_filter($mid['call_rows'], static fn (array $r): bool => $r['event'] === 'reserve')) > 1;
    $mid['page_paused'] = $request('one', 'GET', '/advisor')['json']['props']['paused'] ?? false;
    $result['turns']['monthly_mid'] = $mid;
    $settledCalls = array_values(array_filter($lines('calls.jsonl'), static fn (array $r): bool => $r['event'] === 'settle' && $r['paid']));
    $result['paid_calls'] = count($settledCalls);
    $result['cost_usd'] = array_sum(array_column($settledCalls, 'charged_usd'));
} catch (Throwable $e) {
    $result['errors'][] = $e::class.': '.AdvisorSecrets::text($e->getMessage(), $key);
} finally {
    if ($server !== null) {
        $server->stop(2);
        // Filter complete output: a credential may straddle process chunks.
        file_put_contents($dir.'/server.log', AdvisorSecrets::text($server->getOutput().$server->getErrorOutput(), $key));
    }
    $result['candidate_provenance_calls'] = [];
    $result['candidate_provenance'] = [];
    try {
        if (is_file($dir.'/candidate-provenance.jsonl')) {
            $result['candidate_provenance_calls'] = $lines('candidate-provenance.jsonl');
            foreach ($result['candidate_provenance_calls'] as $receipt) {
                if (! is_array($receipt['proof'] ?? null)) {
                    throw new RuntimeException('Advisor call evidence has no proof map.');
                }
                $result['candidate_provenance'] = $receipt['proof'];
            }
        }
    } catch (Throwable $error) {
        $result['candidate_provenance_calls'] = [];
        $result['candidate_provenance'] = [];
        $result['errors'][] = 'Advisor call evidence could not be read ('.$error::class.').';
    }
    $result['candidate_provenance_shutdown'] = [];
    try {
        $result['candidate_provenance_shutdown'] = is_file($dir.'/candidate-provenance-shutdown.jsonl')
            ? $lines('candidate-provenance-shutdown.jsonl') : [];
    } catch (Throwable $error) {
        $result['errors'][] = 'Advisor late evidence could not be read ('.$error::class.').';
    }
    $result = AdvisorSecrets::data($result, $key);
    $encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    if (file_put_contents($dir.'/advisor-result.json', $encoded, LOCK_EX) !== strlen($encoded)) {
        throw new RuntimeException('Cannot preserve the complete advisor result.');
    }
}
echo json_encode(['mode' => $result['mode'], 'turns' => count($result['turns']), 'errors' => $result['errors'], 'paid_calls' => $result['paid_calls'] ?? 0])."\n";
exit($result['errors'] === [] ? 0 : 1);
