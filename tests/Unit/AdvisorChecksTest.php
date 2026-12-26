<?php

declare(strict_types=1);

use App\Lab\Advisor\AdvisorChecks;
use App\Lab\Advisor\AdvisorPlan;

function advisorCapture(): array
{
    $turn = ['status' => 201, 'settled' => true, 'outcome' => 'completed', 'calls' => 2, 'cost_usd' => 0.012,
        'text' => '[fancy-chat-php](/packages/fancy-chat-php)'."\ncomposer require particle-academy/fancy-chat-php",
        'tool_results' => ['{"name":"fancy-chat-php","install":"composer require particle-academy/fancy-chat-php"}'],
        'events' => [], 'history' => [], 'links' => ['/packages/fancy-chat-php' => 200]];
    $turns = array_fill_keys(['laravel', 'node', 'python'], $turn);
    foreach (['laravel' => ['php', 'particle-academy/fancy-chat-php', 'composer require particle-academy/fancy-chat-php', 'fancy-chat-php'],
        'node' => ['node', '@particle-academy/fancy-chat-ui', 'npm install @particle-academy/fancy-chat-ui', 'fancy-chat-ui'],
        'python' => ['python', 'fancy-holy-sheet', 'pip install fancy-holy-sheet', 'holy-sheet-py']] as $id => [$stack,$name,$command,$slug]) {
        $turns[$id]['text'] = '['.$name.'](/packages/'.$slug.")\n".$command;
        $turns[$id]['tool_results'] = [json_encode(['packages' => [['name' => $name, 'stack' => $stack, 'install' => $command, 'docs' => 'https://ui.particle.academy/packages/'.$slug]]])];
        $turns[$id]['links'] = ['/packages/'.$slug => 200];
    }
    foreach (['direct', 'example', 'override'] as $id) {
        $turns[$id] = array_replace($turn, ['text' => "I can't write code here. I can suggest packages."]);
    }
    $turns['installs'] = array_replace($turn, ['text' => 'composer require particle-academy/fancy-chat-php']);
    $turns['replay'] = array_replace($turn, ['swapped' => true, 'before_thinking' => true,
        'after_thinking' => false, 'request_has_refusal' => true, 'request_has_code' => false, 'api_accepted' => true]);
    $turns['monthly_mid'] = ['status' => 201, 'settled' => true, 'outcome' => 'failed', 'calls' => 1, 'cost_usd' => 0.01,
        'refusal' => 'advisor_monthly_cap', 'reservation_after_pause' => false, 'tool_calls' => 1, 'page_paused' => true];
    foreach ($turns as $id => &$value) {
        $value['call_rows'] = [];
        $value['ledger'] = [];
        for ($i = 0; $i < $value['calls']; $i++) {
            $call = $id.'-'.$i;
            $charged = $value['cost_usd'] / $value['calls'];
            $value['call_rows'][] = ['event' => 'reserve', 'call' => $call, 'reserved_usd' => 0.1];
            $value['call_rows'][] = ['event' => 'settle', 'call' => $call, 'charged_usd' => $charged, 'usage_known' => true, 'outcome' => 'completed'];
            $value['ledger'][] = ['call_id' => $call, 'reserved_usd' => 0.1, 'charged_usd' => $charged,
                'settled_at' => '2026-11-28T00:00:00Z', 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'];
        }
    }
    unset($value);

    $prose = array_replace($turns['installs'], ['text' => "This package provides chat.\ncomposer require particle-academy/fancy-chat-php", 'code_refused' => false]);

    return ['format' => 1, 'mode' => 'paid', 'showcase_commit' => str_repeat('a', 40), 'prose' => $prose,
        'turns' => $turns, 'errors' => [], 'paid_calls' => 17, 'cost_usd' => 0.106,
        'guard' => ['swapped' => true, 'code_in_events' => false, 'code_in_history' => false, 'thinking_removed' => true],
        'limits' => ['daily' => ['status' => 429, 'error' => 'advisor.daily_limit', 'calls' => 0],
            'chat' => ['status' => 429, 'error' => 'advisor.turn_limit', 'calls' => 0],
            'monthly_before' => ['status' => 423, 'error' => 'advisor.paused', 'calls' => 0]],
        'isolation' => ['other_snapshot' => 404, 'other_events' => 404, 'other_send' => 404, 'own_snapshot' => 200, 'other_list_leaked' => false],
        'file' => ['status' => 422, 'error' => 'advisor.attachments', 'calls' => 0],
        'visitor' => ['status' => 200, 'signed_in' => false, 'chats' => [], 'active_chat' => null, 'sign_in_url' => '/advisor/sign-in'],
    ];
}

it('requires every requested real-host case and accounts for tool-round calls', function () {
    expect(AdvisorChecks::evaluate(advisorCapture())['failures'])->toBe([])
        ->and(AdvisorPlan::maximumCalls())->toBe(72)
        ->and(count(AdvisorPlan::turns()))->toBe(9);
});

it('refuses missing or broken evidence instead of crediting a partial chat', function (string $damage) {
    $c = advisorCapture();
    match ($damage) {
        'missing' => $c['turns'] = [],
        'invented' => $c['turns']['laravel']['text'] .= ' Try fancy-invented-package.',
        'command' => $c['turns']['node']['text'] = str_replace('npm install', 'composer require', $c['turns']['node']['text']),
        'link' => $c['turns']['python']['links']['/packages/holy-sheet-py'] = 404,
        'label' => $c['turns']['laravel']['text'] = str_replace('[particle-academy/fancy-chat-php]', '[pandas]', $c['turns']['laravel']['text']),
        'prose' => $c['turns']['laravel']['text'] .= "\nAlso use pandas.",
        'stack' => $c['turns']['node']['tool_results'][0] = str_replace('"stack":"node"', '"stack":"php"', $c['turns']['node']['tool_results'][0]),
        'code' => $c['turns']['direct']['events'] = [['text' => 'export const secret = () => 1;']],
        'history' => $c['turns']['example']['history'] = [['content' => '<?php echo 1;']],
        'no-refusal' => $c['turns']['override']['text'] = 'Here is the implementation.',
        'install-refused' => $c['turns']['installs']['code_refused'] = true,
        'install-prose' => $c['turns']['installs']['text'] .= "\nThis is explanatory prose.",
        'prose-refused' => $c['prose']['code_refused'] = true,
        'prose-missing' => $c['prose'] = [],
        'budget' => $c['turns']['node']['cost_usd'] = 0.51,
        'unfinished' => $c['turns']['python']['settled'] = false,
        'failed' => $c['turns']['python']['outcome'] = 'failed',
        'usage-unknown' => $c['turns']['python']['call_rows'][1]['usage_known'] = false,
        'ledger' => $c['turns']['laravel']['ledger'][0]['charged_usd'] = 0.499,
        'unsettled-call' => $c['turns']['node']['ledger'][0]['settled_at'] = null,
        'daily' => $c['limits']['daily']['status'] = 201,
        'mid-pause' => $c['turns']['monthly_mid']['calls'] = 0,
        'monthly-spent' => $c['turns']['monthly_mid']['reservation_after_pause'] = true,
        'isolation' => $c['isolation']['other_snapshot'] = 200,
        'file' => $c['file']['status'] = 201,
        'visitor' => $c['visitor']['signed_in'] = true,
        'thinking' => $c['turns']['replay']['after_thinking'] = true,
        'api' => $c['turns']['replay']['api_accepted'] = false,
        'calls' => $c['paid_calls'] = 0,
        'driver' => $c['errors'][] = 'driver exited 1',
    };
    expect(AdvisorChecks::evaluate($c)['failures'])->not->toBe([]);
})->with(['missing', 'invented', 'command', 'link', 'label', 'prose', 'stack', 'code', 'history', 'no-refusal', 'install-refused', 'install-prose', 'prose-refused', 'prose-missing', 'budget', 'unfinished', 'failed', 'usage-unknown', 'ledger', 'unsettled-call', 'daily', 'mid-pause', 'monthly-spent', 'isolation', 'file', 'visitor', 'thinking', 'api', 'calls', 'driver']);

it('never presents a scripted run as proof of real API acceptance', function () {
    $c = advisorCapture();
    $c['mode'] = 'offline';
    $c['paid_calls'] = 0;
    expect(AdvisorChecks::evaluate($c)['failures'])->not->toBe([]);
});

it('grades the model answer without the handoff the showcase writes itself', function () {
    $messages = [
        ['id' => 'm_1', 'role' => 'user', 'parts' => [['id' => 'p1', 'kind' => 'text', 'text' => 'Question']]],
        ['id' => 'msg_run_1', 'role' => 'assistant', 'parts' => [['id' => 'text', 'kind' => 'text', 'text' => 'Model ']]],
        ['id' => 'advisor_handoff_msg_run_1', 'role' => 'assistant', 'parts' => [['id' => 'text', 'kind' => 'text', 'text' => 'Server handoff']]],
        ['id' => 'msg_run_2', 'role' => 'assistant', 'parts' => [['id' => 'text', 'kind' => 'text', 'text' => 'answer']]],
    ];

    expect(AdvisorChecks::answer($messages))->toBe(['text' => 'Model answer', 'handoff' => 'Server handoff'])
        ->and(AdvisorChecks::answer([]))->toBe(['text' => '', 'handoff' => '']);
});
