<?php

/*
 * The `agent-chat` benchmark's host side: what particle-academy/fancy-chat-php
 * leaves to its consumer, bound the way its README binds it. Required by laravel-router.php (the HTTP process,
 * under `php -S`) and worker.php (the queue worker that runs every turn), with
 * `$app` already created from the host's bootstrap/app.php.
 *
 * - actor: the page's `lab_actor` cookie, `kind:id` (`human:ada`, `agent:copilot`).
 *   The resolver is the HOST's; nothing in a request body can name an actor.
 * - access: every thread (the scenarios test who may DECIDE, not who may read).
 * - backend: fancy-chat-php's REAL HarnessBackend over a scripted Prism Harness
 *   session (LabSession: a real Session subclass yielding real g282.1 RunSteps
 *   and dispatching real run events, with only the model replaced), and the
 *   lab's own LabQuestionBackend for the question thread, which Harness has no
 *   step for (fancy-chat-php 0.2.0 ships no scripted backend), and for the
 *   thread whose approval the host appends while the turn still runs. No model is called and no provider key exists in this process:
 *   boot is refused if one is set.
 * - an Undoable (`lab-send`) that records every commit and revert.
 * - the KnowledgeBridge over a prism-graph store in the run directory, scoped
 *   by the host to the human the cookie names.
 * - listeners for ChatTurnSettled and ChatTurnParking.
 *
 * Everything the host observes goes to AC_EVENTS (chat-events.log), one JSON
 * line each. GATES: where a scenario must be observed mid-run, the scripted
 * agent writes AC_GATES/<name>.reached and waits for AC_GATES/<name>.open,
 * which the driver writes once it has looked.
 */

declare(strict_types=1);

use App\Lab\AgentChat\GraphExecutionStatement;
use FancyChat\Backend\AgentBackend;
use FancyChat\Backend\CancelOutcome;
use FancyChat\Backend\TurnInput;
use FancyChat\Events\ChatTurnParking;
use FancyChat\Events\ChatTurnSettled;
use FancyChat\FancyChat;
use FancyChat\Prism\HarnessBackend;
use FancyChat\Prism\KnowledgeBridge;
use FancyChat\Undoable;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Prism\Graph\Chunking\MarkdownChunker;
use Prism\Graph\Fact;
use Prism\Graph\Graph;
use Prism\Graph\Origin;
use Prism\Graph\Scope;
use Prism\Graph\ScopedGraph;
use Prism\Graph\Storage\BaseSchema;
use Prism\Graph\Storage\PdoGraphStore;
use Prism\Graph\Trust;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

/** @var Application $app */
const LAB_PROVIDER_KEYS = ['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY', 'MISTRAL_API_KEY', 'GROQ_API_KEY', 'XAI_API_KEY',
    'DEEPSEEK_API_KEY', 'OPENROUTER_API_KEY', 'VOYAGEAI_API_KEY', 'ELEVENLABS_API_KEY', 'PERPLEXITY_API_KEY', 'Z_API_KEY'];

foreach (LAB_PROVIDER_KEYS as $key) {
    if (is_string(getenv($key)) && getenv($key) !== '') {
        fwrite(STDERR, "refused: {$key} is set; the agent-chat host never holds a provider key\n");
        exit(78);
    }
}

function lab_chat_log(array $event): void
{
    $file = getenv('AC_EVENTS');
    if (is_string($file) && $file !== '') {
        file_put_contents($file, json_encode($event + ['at' => (int) (microtime(true) * 1000), 'pid' => getmypid()], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
    }
}

/** Pause the scripted agent until the driver has looked. */
function lab_chat_gate(string $name, array $info = [], int $timeoutMs = 90_000): void
{
    $dir = (string) getenv('AC_GATES');
    file_put_contents($dir.'/'.$name.'.reached', json_encode($info + ['pid' => getmypid()], JSON_UNESCAPED_SLASHES));
    lab_chat_log(['type' => 'gate', 'gate' => $name, 'state' => 'reached'] + $info);
    $deadline = microtime(true) + $timeoutMs / 1000;
    while (! is_file($dir.'/'.$name.'.open')) {
        if (microtime(true) > $deadline) {
            lab_chat_log(['type' => 'gate', 'gate' => $name, 'state' => 'timeout']);

            throw new RuntimeException("gate {$name}: the driver never opened it");
        }
        usleep(50_000);
    }
    lab_chat_log(['type' => 'gate', 'gate' => $name, 'state' => 'opened']);
}

/** The scenario a thread runs: `t_<scenario>_<n>`. */
function lab_chat_scenario(string $threadId): string
{
    return explode('_', $threadId)[1] ?? '';
}

/**
 * A Harness Session whose run is scripted. It extends the REAL Session (as
 * fancy-chat-php's own Harness tests do), so HarnessBackend is typed against
 * Harness's class; the parent constructor is skipped because it builds stores
 * and a model address, and the model is exactly what is not called.
 */
final class LabSession extends Session
{
    public function __construct(private string $threadId) {}

    public function key(): string
    {
        return 'harness:lab:'.$this->threadId;
    }

    public function run(): ?array
    {
        return null;
    }

    public function streamSteps(string $prompt, ?array $toolNames = null, array $additionalContent = [], ?RunContext $context = null): Generator
    {
        lab_chat_log(['type' => 'stream', 'thread' => $this->threadId, 'turn' => $context?->turnId, 'prompt' => $prompt]);

        yield from LabScripts::first($this->threadId, $this->key(), new LabSteps($context, 'run_'.substr(md5($this->threadId.($context?->turnId ?? '')), 0, 10)));
    }

    public function streamDecision(array $decisions, ?RunContext $context = null): Generator
    {
        lab_chat_log(['type' => 'resume', 'thread' => $this->threadId, 'turn' => $context?->turnId, 'actor' => $context?->actor,
            'decisions' => array_map(static fn ($d): array => ['approvalId' => $d->approvalId, 'approved' => $d->approved, 'reason' => $d->reason], $decisions)]);

        yield from LabScripts::resume($this->threadId, $this->key(), new LabSteps($context, 'run_'.substr(md5($this->threadId.($context?->turnId ?? '')), 0, 10), 100), $decisions, $context);
    }
}

/** Real RunSteps for one run, numbered without a gap. */
final class LabSteps
{
    private int $i = 0;

    public function __construct(public ?RunContext $context, public string $runId, private int $from = 1) {}

    /** @param array<string,mixed> $data */
    public function step(string $type, array $data = []): RunStep
    {
        $seq = $this->from + $this->i++;

        return new RunStep($this->runId, null, $this->runId, $this->context?->turnId, $seq, gmdate('Y-m-d\TH:i:s').'.'.str_pad((string) $seq, 6, '0', STR_PAD_LEFT).'Z', $type, $data);
    }
}

/** The scripted agent: what each scenario's run streams. */
final class LabScripts
{
    public static function first(string $thread, string $key, LabSteps $s): Generator
    {
        $run = $s->runId;
        $chat = app(FancyChat::class);
        $turn = (string) $s->context?->turnId;
        event(new RunStarted($key, $run, 'stream', 'lab', 'scripted', null, $run));
        $now = gmdate('Y-m-d\TH:i:s.000000\Z');

        switch (lab_chat_scenario($thread)) {
            case 'stream':
                yield $s->step(RunStep::STEP_START);
                yield $s->step(RunStep::THINKING, ['delta' => 'Looking up ']);
                yield $s->step(RunStep::THINKING, ['delta' => 'the deals.']);
                yield $s->step(RunStep::TOOL_CALL, ['toolCallId' => 'tc_deals', 'name' => 'search_deals', 'args' => (object) ['status' => 'open'], 'startedAt' => $now]);
                yield $s->step(RunStep::TOOL_RESULT, ['toolCallId' => 'tc_deals', 'ok' => true, 'result' => '3 deals: Acme, Globex, Initech', 'refused' => false, 'durationMs' => 120, 'durationExact' => true]);
                yield $s->step(RunStep::STEP_FINISH, ['text' => '']);
                yield $s->step(RunStep::STEP_START);
                yield $s->step(RunStep::TEXT, ['delta' => 'Found **three** ']);
                yield $s->step(RunStep::TEXT, ['delta' => 'deals.']);
                yield $s->step(RunStep::STEP_FINISH, ['text' => 'Found three deals.']);
                event(new RunFinished($key, $run, 'stop', 2, false, null, $run));
                break;

            case 'replay':
                yield $s->step(RunStep::TEXT, ['delta' => 'Part one. ']);
                lab_chat_gate('replay', ['thread' => $thread, 'turn' => $turn]);
                yield $s->step(RunStep::TEXT, ['delta' => 'Part two. ']);
                yield $s->step(RunStep::TEXT, ['delta' => 'Part three.']);
                yield $s->step(RunStep::STEP_FINISH, ['text' => '']);
                event(new RunFinished($key, $run, 'stop', 1, false, null, $run));
                break;

            case 'approve':
            case 'undo':
            case 'park':
                $scenario = lab_chat_scenario($thread);
                $approvalId = 'ap_'.$scenario.'_'.$turn;
                yield $s->step(RunStep::STEP_START);
                yield $s->step(RunStep::TOOL_CALL, ['toolCallId' => 'tc_'.$scenario, 'name' => 'send_email',
                    'args' => (object) ['to' => 'team@example.com'], 'startedAt' => $now]);
                yield $s->step(RunStep::APPROVAL_REQUEST, ['approvalId' => $approvalId, 'toolCallId' => 'tc_'.$scenario]);
                yield $s->step(RunStep::STEP_FINISH, ['text' => '']);
                if ($scenario === 'park') {
                    // The approval is raised and the stream not yet exhausted.
                    lab_chat_gate('park', ['thread' => $thread, 'turn' => $turn, 'approvalId' => $approvalId]);
                }
                event(new RunFinished($key, $run, 'pause', 1, true, null, $run));
                break;

            case 'retry':
                // Which attempt this is: the streams this thread already logged (this one included).
                $count = substr_count((string) @file_get_contents((string) getenv('AC_EVENTS')), '"type":"stream","thread":"'.$thread.'"') - 1;
                if ($count === 0) {
                    yield $s->step(RunStep::TEXT, ['delta' => 'Let me check']);
                    yield $s->step(RunStep::ERROR, ['error' => ['code' => 'provider_unavailable', 'message' => 'The model is unavailable.']]);
                    event(new RunFinished($key, $run, 'error', 1, false, null, $run));
                } else {
                    yield $s->step(RunStep::TEXT, ['delta' => 'Question 7 is answered now.']);
                    event(new RunFinished($key, $run, 'stop', 1, false, null, $run));
                }
                break;

            case 'length':
                yield $s->step(RunStep::TEXT, ['delta' => 'This answer is cut o']);
                event(new RunFinished($key, $run, 'length', 1, false, null, $run));
                break;

            case 'timeline':
                yield $s->step(RunStep::STEP_START);
                yield $s->step(RunStep::TOOL_CALL, ['toolCallId' => 'tc_lookup', 'name' => 'lookup_customer', 'args' => (object) ['name' => 'Acme'], 'startedAt' => $now]);
                yield $s->step(RunStep::TOOL_RESULT, ['toolCallId' => 'tc_lookup', 'ok' => true, 'result' => 'Customer Acme, id 7, OK-OUTPUT-MARKER', 'refused' => false, 'durationMs' => 80, 'durationExact' => true]);
                yield $s->step(RunStep::TOOL_CALL, ['toolCallId' => 'tc_invoice', 'name' => 'fetch_invoice', 'args' => (object) ['id' => 'INV-404'], 'startedAt' => $now]);
                yield $s->step(RunStep::TOOL_RESULT, ['toolCallId' => 'tc_invoice', 'ok' => false, 'error' => ['code' => 'not_found', 'message' => 'Invoice INV-404 does not exist.'], 'refused' => false, 'durationMs' => 200, 'durationExact' => true]);
                yield $s->step(RunStep::STEP_FINISH, ['text' => '']);
                yield $s->step(RunStep::TEXT, ['delta' => 'I could not find that invoice.']);
                event(new RunFinished($key, $run, 'stop', 2, false, null, $run));
                break;

            case 'markup':
                yield $s->step(RunStep::TEXT, ['delta' => "Here is **bold** text.\n\n<script>window.__labRan = 'script'</script>\n\n"]);
                yield $s->step(RunStep::TEXT, ['delta' => "<iframe src=\"https://evil.example/frame\"></iframe>\n\n<img src=\"nope.png\" onerror=\"window.__labRan = 'onerror'\">\n\n"]);
                yield $s->step(RunStep::TEXT, ['delta' => "[a link](javascript:window.__labRan='md-link') and <a href=\"javascript:window.__labRan='a-link'\">another</a>.\n\n<div onclick=\"window.__labRan = 'onclick'\" onmouseover=\"window.__labRan = 'hover'\">hover me</div>"]);
                yield $s->step(RunStep::STEP_FINISH, ['text' => '']);
                // Attachments the HOST places beside the reply: image parts whose refs
                // the page resolves as given, so only fancy-chat-ui's check stands
                // between a foreign ref and an <img>.
                $chat->append($thread, ['type' => 'message.created', 'turnId' => $turn, 'actor' => ['kind' => 'agent', 'id' => 'lab-host'], 'data' => ['message' => [
                    'id' => 'img_'.$turn, 'role' => 'assistant', 'parts' => [
                        ['id' => 'img_pr', 'kind' => 'image', 'ref' => '//evil.example/pixel.png', 'alt' => 'protocol-relative image'],
                        ['id' => 'img_bs', 'kind' => 'image', 'ref' => '/\\evil.example/pixel.png', 'alt' => 'backslash image'],
                        ['id' => 'img_ok', 'kind' => 'image', 'ref' => '/lab/pixel.png', 'alt' => 'same-origin image'],
                    ],
                ]]]);
                event(new RunFinished($key, $run, 'stop', 1, false, null, $run));
                break;

            default:
                yield $s->step(RunStep::TEXT, ['delta' => 'No scenario for this thread.']);
                event(new RunFinished($key, $run, 'stop', 1, false, null, $run));
        }
    }

    /** @param list<ToolApprovalResponse> $decisions */
    public static function resume(string $thread, string $key, LabSteps $s, array $decisions, ?RunContext $context): Generator
    {
        $run = $s->runId;
        $scenario = lab_chat_scenario($thread);
        $chat = app(FancyChat::class);
        foreach ($decisions as $d) {
            yield $s->step(RunStep::DECISION_RECORDED, ['approvalId' => $d->approvalId, 'verdict' => $d->approved ? 'approved' : 'denied', 'reason' => $d->reason, 'actor' => $context?->actor]);
        }
        $approved = $decisions !== [] && $decisions[0]->approved;
        yield $s->step(RunStep::STEP_START);
        yield $s->step(RunStep::TOOL_RESULT, $approved
            ? ['toolCallId' => 'tc_'.$scenario, 'ok' => true, 'result' => 'sent', 'refused' => false, 'durationMs' => 30, 'durationExact' => false]
            : ['toolCallId' => 'tc_'.$scenario, 'ok' => false, 'error' => ['code' => 'approval_denied', 'message' => 'denied'], 'refused' => true, 'durationMs' => 0, 'durationExact' => false]);
        if ($approved && $scenario === 'undo') {
            $chat->openUndo($thread, 'lab-send', 'Email to 3 people', 60_000);
            $chat->openUndo($thread, 'lab-send', 'Follow-up email', 6_000);
        }
        yield $s->step(RunStep::TEXT, ['delta' => ! $approved ? 'Not sent.' : ($scenario === 'undo' ? 'Sent. Either email can be undone for a moment.' : 'Sent.')]);
        yield $s->step(RunStep::STEP_FINISH, ['text' => '']);
        event(new RunFinished($key, $run, 'stop', 2, false, null, $run));
    }
}

/**
 * The question thread's backend: Harness has no question step, so the lab
 * scripts the turn itself (fancy-chat-php 0.2.0 ships no scripted backend).
 */
final class LabQuestionBackend implements AgentBackend
{
    /** @param  Closure(TurnInput): iterable<array<string, mixed>>  $script */
    public function __construct(private Closure $script) {}

    public function start(TurnInput $input): iterable
    {
        return ($this->script)($input);
    }

    public function cancel(string $threadId, string $turnId, string $mode, int $confirmWaitMs): string
    {
        return CancelOutcome::OK;
    }

    public function capabilities(): array
    {
        return ['steering' => false, 'cancel' => true, 'approvals' => true];
    }
}

/** HarnessBackend for every thread but the question's, which runs on LabQuestionBackend. */
final class LabBackend implements AgentBackend
{
    public function __construct(private HarnessBackend $harness, private LabQuestionBackend $questions, private LabQuestionBackend $early) {}

    public function start(TurnInput $input): iterable
    {
        return match (lab_chat_scenario($input->threadId)) {
            'question' => $this->questions->start($input),
            'prepark' => $this->early->start($input),
            default => $this->harness->start($input),
        };
    }

    public function cancel(string $threadId, string $turnId, string $mode, int $confirmWaitMs): string
    {
        return $this->harness->cancel($threadId, $turnId, $mode, $confirmWaitMs);
    }

    public function capabilities(): array
    {
        return $this->harness->capabilities();
    }
}

final class LabUndoable implements Undoable
{
    public function commit(string $actionId, string $threadId): void
    {
        lab_chat_log(['type' => 'undo', 'op' => 'commit', 'id' => $actionId, 'thread' => $threadId]);
    }

    public function revert(string $actionId, string $threadId): void
    {
        lab_chat_log(['type' => 'undo', 'op' => 'revert', 'id' => $actionId, 'thread' => $threadId]);
    }
}

/** @return array{kind:string, id:string, label?:string}|null the actor the page's cookie names */
function lab_chat_actor(Request $request): ?array
{
    $raw = $request->cookie('lab_actor');
    if (! is_string($raw) || preg_match('/^(human|agent):([a-z0-9_-]{1,32})$/', $raw, $m) !== 1) {
        return null;
    }

    return ['kind' => $m[1], 'id' => $m[2]] + ($m[1] === 'human' ? ['label' => ucfirst($m[2])] : []);
}

function lab_chat_graph(): Graph
{
    return new Graph(new PdoGraphStore(lab_chat_knowledge_pdo()));
}

function lab_chat_knowledge_pdo(): PDO
{
    $pdo = new PDO('sqlite:'.getenv('AC_KNOWLEDGE_DB'));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if (is_string(getenv('AC_GRAPH_EXECUTION')) && getenv('AC_GRAPH_EXECUTION') !== '') {
        $observer = getenv('AC_GRAPH_OBSERVER');
        if (! is_string($observer) || ! is_file($observer)) {
            throw new RuntimeException('Selected graph execution observer is missing.');
        }
        require_once $observer;
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [GraphExecutionStatement::class,
            [getenv('AC_GRAPH_EXECUTION'), (int) getenv('AC_GRAPH_BYTES'), (int) getenv('AC_GRAPH_EVENTS'), (int) getenv('AC_GRAPH_TRACE_DEPTH')]]);
    }

    return $pdo;
}

$app->afterBootstrapping(LoadConfiguration::class, static function ($app): void {
    $config = $app['config'];
    // Two processes write one SQLite file (the server and the worker).
    $config->set('database.connections.sqlite.busy_timeout', 15000);
    $config->set('database.connections.sqlite.journal_mode', 'wal');
    // The actor comes from the lab's own cookie, read raw: no session, no CSRF.
    $config->set('fancy-chat.middleware', []);
    $config->set('fancy-chat.store', 'database');
    // `php -S` serves one request at a time: a held stream must end quickly.
    $config->set('fancy-chat.sse.max_duration_ms', 1000);
    $config->set('fancy-chat.sse.heartbeat_ms', 300);
    $config->set('fancy-chat.sse.interval_ms', 50);
    $config->set('fancy-chat.poll.max_wait_ms', 1000);
    $config->set('fancy-chat.poll.interval_ms', 50);
    foreach (['anthropic', 'openai', 'gemini', 'mistral', 'groq', 'xai', 'deepseek', 'openrouter'] as $provider) {
        $config->set("prism.providers.{$provider}.api_key", '');
    }
});

$app->booted(static function () use ($app): void {
    $chat = $app->make(FancyChat::class);
    $questions = new LabQuestionBackend(static function (TurnInput $input): iterable {
        if ($input->kind === 'resume') {
            $q = $input->question ?? [];
            $values = $q['values'] ?? ($q['answer']['values'] ?? null);
            lab_chat_log(['type' => 'null-resume', 'thread' => $input->threadId, 'turn' => $input->turnId, 'values' => $values, 'question' => $q]);
            $day = is_array($values) ? ($values['day'] ?? null) : null;
            yield ['type' => 'message.created', 'data' => ['message' => ['id' => 'qa_'.$input->turnId, 'role' => 'assistant', 'parts' => [
                ['id' => 'p', 'kind' => 'text', 'format' => 'plain', 'text' => 'You chose '.($day === 'tue' ? 'Tuesday' : ($day === 'mon' ? 'Monday' : 'nothing')).'.'],
            ]]]];

            return;
        }
        yield ['type' => 'question.asked', 'data' => ['question' => [
            'questionId' => 'q_'.$input->turnId,
            'prompt' => 'Which day suits you?',
            'fields' => [['id' => 'day', 'type' => 'single', 'label' => 'Day', 'required' => true,
                'options' => [['id' => 'mon', 'label' => 'Monday'], ['id' => 'tue', 'label' => 'Tuesday']]]],
        ]]];
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    });

    // A backend's own approval is published together with the park, so nobody can
    // decide it earlier. An approval the HOST appends during the run is visible at
    // once: this turn raises one, waits for the human, and only then parks.
    $early = new LabQuestionBackend(static function (TurnInput $input) use ($chat): iterable {
        $approvalId = 'ap_prepark_'.$input->turnId;
        if ($input->kind === 'resume') {
            lab_chat_log(['type' => 'resume', 'thread' => $input->threadId, 'turn' => $input->turnId, 'actor' => null,
                'decisions' => array_map(static fn (array $a): array => ['approvalId' => $a['approvalId'], 'approved' => ($a['decision'] ?? null) === 'approve'], $input->approvals)]);
            yield ['type' => 'message.created', 'data' => ['message' => ['id' => 'pp_'.$input->turnId, 'role' => 'assistant', 'parts' => [
                ['id' => 'p', 'kind' => 'text', 'format' => 'plain', 'text' => 'Stored.'],
            ]]]];

            return;
        }
        $chat->append($input->threadId, ['type' => 'approval.requested', 'turnId' => $input->turnId, 'actor' => ['kind' => 'agent', 'id' => 'lab-host'], 'data' => ['approval' => [
            'approvalId' => $approvalId, 'title' => 'Allow remember_fact?',
            'options' => [['id' => 'allow', 'kind' => 'allow-once', 'label' => 'Allow'], ['id' => 'deny', 'kind' => 'reject-once', 'label' => 'Deny']],
        ]]]);
        lab_chat_gate('prepark', ['thread' => $input->threadId, 'turn' => $input->turnId, 'approvalId' => $approvalId]);
        yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
    });

    $chat->actor(static fn (Request $r): ?array => lab_chat_actor($r))
        ->access(static fn (Request $r, string $threadId, string $ability): bool => true)
        ->undoable('lab-send', new LabUndoable)
        ->backend(new LabBackend(new HarnessBackend(static fn (string $threadId): Session => new LabSession($threadId)), $questions, $early));

    Event::listen(ChatTurnSettled::class, static function (ChatTurnSettled $e): void {
        lab_chat_log(['type' => 'settled', 'thread' => $e->threadId, 'turn' => $e->turnId, 'outcome' => $e->outcome, 'reason' => $e->reason]);
    });
    Event::listen(ChatTurnParking::class, static function (ChatTurnParking $e) use ($chat): void {
        lab_chat_log(['type' => 'parking', 'thread' => $e->threadId, 'turn' => $e->turnId, 'ids' => $e->hitlIds, 'last_seq' => $chat->store()->lastSeq($e->threadId)]);
    });

    if (defined('LAB_CHAT_WORKER')) {
        return;
    }

    KnowledgeBridge::routes(new KnowledgeBridge(
        scope: static function (Request $r): ?ScopedGraph {
            $actor = lab_chat_actor($r);

            return $actor !== null && $actor['kind'] === 'human' && is_file((string) getenv('AC_KNOWLEDGE_DB')) ? lab_chat_graph()->scope(new Scope('lab', $actor['id'])) : null;
        },
    ));

    Route::get('/lab/health', static fn () => response()->json(['ok' => true]));
    // A same-origin image: the safe-markup scenario's control.
    Route::get('/lab/pixel.png', static fn () => response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), 200, ['Content-Type' => 'image/png']));
    Route::post('/lab/commit-undo', static fn () => response()->json(['committed' => app(FancyChat::class)->commitExpiredUndos()]));
    // A second settle of an already settled turn, through the host's own append.
    Route::post('/lab/resettle', static function (Request $r) {
        $thread = (string) $r->json('thread');
        $turn = (string) $r->json('turn');
        try {
            app(FancyChat::class)->append($thread, ['type' => 'turn.settled', 'turnId' => $turn, 'data' => ['turnId' => $turn, 'action' => 'finish']]);
            $result = 'appended';
        } catch (Throwable $e) {
            $result = 'refused '.($e instanceof FancyChat\ChatException ? $e->error : $e::class);
        }
        lab_chat_log(['type' => 'resettle', 'thread' => $thread, 'turn' => $turn, 'result' => $result]);

        return response()->json(['result' => $result]);
    });
    Route::post('/lab/knowledge/seed', static function () {
        $db = (string) getenv('AC_KNOWLEDGE_DB');
        @unlink($db);
        $pdo = lab_chat_knowledge_pdo();
        foreach (BaseSchema::statements('sqlite') as $sql) {
            $pdo->exec($sql);
        }
        $graph = new Graph(new PdoGraphStore($pdo));
        $ada = $graph->scope(new Scope('lab', 'ada'));
        $ada->ingest('handbook', 'file:///handbook.md', "# Refunds\n\nRefunds take 30 days.\n\n# Shipping\n\nShipping is free over 50.\n", new MarkdownChunker, new Origin(Trust::Document, 'ingest'), ['title' => 'Handbook', 'kind' => 'md']);
        $source = collect($ada->listSources()['items'])->firstWhere('title', 'Handbook')['sourceId'];
        $refund = collect($ada->listChunks($source)['items'])->first(static fn (array $c): bool => str_contains($c['text'], 'Refunds take'))['chunkId'];
        $ada->assert(new Fact('f_refund', 'acme', 'refund_window', '30 days', [$refund], '2026-01-01T00:00:00Z'));
        // Another owner's data, which ada must never see.
        $graph->scope(new Scope('lab', 'bob'))->ingest('secret', 'file:///secret.md', "# Secret\n\nRefunds take 99 days for bob.\n", new MarkdownChunker, new Origin(Trust::Document, 'ingest'), ['title' => 'Bob secret', 'kind' => 'md']);

        return response()->json(['seeded' => true]);
    });
});
