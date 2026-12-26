<?php

declare(strict_types=1);

namespace LabAgentFlo;

use AgentFlo\AgentFlo;
use AgentFlo\FloScope;
use Illuminate\Foundation\Application;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use RuntimeException;

/** Native parent/child dispatch. The script supplies HTTP replies, never tool results. */
final class NativeSession
{
    public const CHILD_TOOLS = ['flo_list', 'flo_get', 'flo_runs', 'flo_run', 'flo_propose', 'list_node_kinds', 'describe_node_kind',
        'create_workflow', 'import_workflow', 'get_workflow', 'list_workflows', 'delete_workflow',
        'add_node', 'configure_node', 'connect_nodes', 'remove_node', 'remove_edge', 'validate_workflow', 'export_workflow'];

    public array $results = [];

    public array $wireResults = [];

    public ?string $delegation = null;

    public readonly Session $parent;

    private readonly string $id;

    private ?ToolApprovalRequest $approval = null;

    private ?RunContext $context = null;

    private readonly EffectLedger $effects;

    private array $stepBefore;

    private array $previousGroup = [];

    private int $completedGroups = 0;

    private array $groupHistory = [];

    private array $wireSteps = [];

    public function __construct(private readonly Application $app, Participant $person, private readonly FloScope $scope,
        private readonly array $limits, bool $bound = true)
    {
        $this->effects = $app->make(EffectLedger::class);
        $before = $this->effects->snapshot();
        $this->id = 'scenario_'.bin2hex(random_bytes(6));
        $this->parent = $app->make(PrismHarness::class)->session($person, $this->id)->usingMode('assistant');
        if ($bound) {
            $this->delegation = $app->make(AgentFlo::class)->bind($this->parent, $scope);
        }
        $this->effects->expect('bind', $before, ['delegations' => $bound ? 1 : 0]);
        $this->stepBefore = $this->effects->snapshot();
    }

    /** Each group is one model reply with real tool calls, possibly parallel. */
    public function run(array $groups, ?callable $onResult = null): array
    {
        $delegateCall = 'delegate_'.$this->id;
        $script = [['tools' => ['ops_agent'], 'reply' => function () use ($delegateCall): array {
            $this->advance('parent-ready', ['threads' => 1]);

            return [['type' => 'tool_use', 'id' => $delegateCall, 'name' => 'ops_agent', 'input' => ['task' => 'Perform the local consumer scenario.']]];
        }]];
        $seenIds = [];
        foreach ($groups as $group) {
            foreach ($group as $call) {
                if (! is_string($call['id'] ?? null) || isset($seenIds[$call['id']]) || ! in_array($call['name'] ?? null, self::CHILD_TOOLS, true)) {
                    throw new RuntimeException('Invalid native agent-flo scenario call.');
                }
                $seenIds[$call['id']] = true;
            }
            $script[] = ['tools' => $this->delegation === null ? [] : self::CHILD_TOOLS,
                'reply' => function (array $payload) use ($group, $onResult): array {
                    $this->completeGroup($payload);
                    $this->observe($payload, $onResult);
                    $this->previousGroup = $group;

                    return array_map(fn (array $call): array => ['type' => 'tool_use', 'id' => $call['id'],
                        'name' => $call['name'], 'input' => is_callable($call['args'] ?? null)
                            ? ($call['args'])($this->results) : (object) ($call['args'] ?? [])], $group);
                }];
        }
        $script[] = ['tools' => $this->delegation === null ? [] : self::CHILD_TOOLS,
            'results' => array_fill_keys(array_keys($seenIds), ''),
            'reply' => function (array $payload) use ($onResult): array {
                $this->completeGroup($payload);
                $this->observe($payload, $onResult);

                return [['type' => 'text', 'text' => $this->id.' child finished.']];
            }];
        $script[] = ['tools' => ['ops_agent'], 'results' => [$delegateCall => $this->id.' child finished.'],
            'reply' => function () use ($groups): array {
                $calls = array_sum(array_map('count', $groups));
                $this->advance('child-complete', ['messages' => 3 + 2 * count($groups),
                    'outcome_rows' => 1 + count($groups), 'outcomes' => 1 + $calls]);

                return [['type' => 'text', 'text' => $this->id.' parent finished.']];
            }];
        $transport = new ScriptedTransport($script, $this->limits['max_responses'],
            $this->limits['max_result_bytes'], $this->limits['max_evidence_bytes']);
        $transport->install();
        $context = $this->context = RunContext::root($this->id, new RunBudget(maxSteps: $this->limits['max_steps']));
        $pending = $this->parent->send('Run this local consumer scenario.', context: $context);
        $this->advance('parent-parked', ['messages' => 2]);
        if (! $pending->awaitingApproval() || count($pending->pendingApprovals()) !== 1
            || ($this->delegation !== null && $this->app->make(AgentFlo::class)->delegations()->find($this->delegation)->tools !== [])) {
            throw new RuntimeException('The parent delegation did not remain gated by host approval.');
        }
        $this->approval = $pending->pendingApprovals()[0];
        $done = $this->parent->approve($this->approval, context: $context);
        $this->advance('parent-complete', ['messages' => 1]);
        $transport->assertConsumed();
        if ($done->text() !== $this->id.' parent finished.') {
            throw new RuntimeException('The native parent/child loop did not finish.');
        }

        return ['delegation' => $this->delegation, 'results' => $this->results,
            'wire_results' => $this->wireResults, 'transport' => $transport->receipt(),
            'effect_groups' => count($groups), 'wire_steps' => $this->wireSteps,
            'tools' => $this->delegation === null ? [] : $this->app->make(AgentFlo::class)->delegations()->find($this->delegation)->tools];
    }

    /** Reuse only the server's original stored call, never caller-authored history. */
    public function replay(): array
    {
        if ($this->approval === null || $this->context === null || $this->delegation === null) {
            throw new RuntimeException('Replay requires a completed native delegation.');
        }
        $stored = null;
        foreach ($this->parent->thread()->messages() as $message) {
            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls as $call) {
                    if ($call->id === 'delegate_'.$this->id) {
                        $stored = $message;
                    }
                }
            }
        }
        if ($stored === null) {
            throw new RuntimeException('The native approved call was not stored.');
        }
        $before = $this->app->make(AgentFlo::class)->delegations()->find($this->delegation)->tools;
        $idle = ['tools' => ['ops_agent'], 'reply' => [['type' => 'text', 'text' => 'No further action.']]];
        $transport = new ScriptedTransport([$idle, $idle, $idle, $idle], $this->limits['max_responses'],
            $this->limits['max_result_bytes'], $this->limits['max_evidence_bytes']);
        $transport->install();
        $this->effects->perform('resume-1', ['messages' => 1], fn () => $this->parent->send('', context: $this->context));
        $this->effects->perform('resume-2', ['messages' => 1], fn () => $this->parent->send('', context: $this->context));
        $this->effects->perform('reapprove', ['messages' => 1], fn () => $this->parent->approve($this->approval, context: $this->context));
        $this->effects->perform('record-stored', ['messages' => 1], fn () => $this->parent->thread()->record([$stored], toolNames: ['ops_agent']));
        $this->effects->perform('reapprove-stored', ['messages' => 2, 'outcome_rows' => 1, 'outcomes' => 1], fn () => $this->parent->approve($this->approval, context: $this->context));
        $after = $this->app->make(AgentFlo::class)->delegations()->find($this->delegation)->tools;
        if ($before !== $after) {
            throw new RuntimeException('A replay executed the original agent-flo action again.');
        }

        return ['before' => $before, 'after' => $after, 'stored_call_id' => 'delegate_'.$this->id,
            'transport' => $transport->receipt()];
    }

    private function advance(string $phase, array $changes): void
    {
        $this->effects->expect($phase, $this->stepBefore, $changes);
        $this->stepBefore = $this->effects->snapshot();
    }

    private function completeGroup(array $payload): void
    {
        if ($this->previousGroup === []) {
            $this->advance('child-ready', ['threads' => 1, 'tasks' => 1, 'messages' => 2]);
            $this->checkWire($payload);

            return;
        }
        $proposals = $this->scope->isSystem() ? 0 : count(array_filter($this->previousGroup,
            static fn (array $call): bool => $call['name'] === 'flo_propose'));
        // StepCalls::text buffers messages until its finally block. No stored
        // message/outcome row is expected yet; the in-flight wire is checked now.
        $this->advance('child-step-'.$this->completedGroups, ['proposals' => $proposals]);
        $this->groupHistory[] = $this->previousGroup;
        $this->completedGroups++;
        $this->previousGroup = [];
        $this->checkWire($payload);
    }

    private function checkWire(array $payload): void
    {
        $messages = $payload['messages'] ?? [];
        if (count($messages) !== 1 + 2 * count($this->groupHistory) || ($messages[0]['role'] ?? null) !== 'user') {
            throw new RuntimeException('The native buffered message count differs at a tool boundary.');
        }
        $calls = [];
        $results = [];
        foreach ($this->groupHistory as $index => $group) {
            $assistant = $messages[1 + 2 * $index];
            $reply = $messages[2 + 2 * $index];
            $expected = array_column($group, 'id');
            $actualCalls = array_column($assistant['content'] ?? [], 'id');
            $actualResults = array_column($reply['content'] ?? [], 'tool_use_id');
            sort($expected);
            sort($actualCalls);
            sort($actualResults);
            if (($assistant['role'] ?? null) !== 'assistant' || ($reply['role'] ?? null) !== 'user'
                || array_unique(array_column($assistant['content'] ?? [], 'type')) !== ['tool_use']
                || array_unique(array_column($reply['content'] ?? [], 'type')) !== ['tool_result']
                || $actualCalls !== $expected || $actualResults !== $expected) {
                throw new RuntimeException('The native buffered call/outcome count differs at a tool boundary.');
            }
            $calls = [...$calls, ...$actualCalls];
            $results = [...$results, ...$actualResults];
        }
        $this->wireSteps[] = ['groups' => count($this->groupHistory), 'messages' => count($messages),
            'tool_calls' => $calls, 'tool_results' => $results];
    }

    private function observe(array $payload, ?callable $onResult): void
    {
        foreach (ScriptedTransport::results($payload) as $id => $text) {
            if (array_key_exists($id, $this->wireResults)) {
                if ($this->wireResults[$id] !== $text) {
                    throw new RuntimeException('A native result changed while replaying the scenario.');
                }

                continue;
            }
            $this->wireResults[$id] = $text;
            $value = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($value)) {
                throw new RuntimeException('A native agent-flo tool result is not structured data.');
            }
            $this->results[$id] = $value;
            if ($onResult !== null) {
                $onResult($id, $value, $this);
            }
        }
    }
}
