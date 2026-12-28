<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LabAgentFlo\ScriptedTransport;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Anthropic;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Tests\TestCase;

/** Native harness seam only. This test does not claim agent-flo candidate credit. */
final class AgentFloHarnessBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private int $effects = 0;

    private function control(array $steps): array
    {
        require_once base_path('lanes/agent-flo/host/ScriptedTransport.php');
        config(['prism-harness.agent.modes.flo_boundary' => [
            'system_prompt' => 'Local consumer test.', 'tools' => ['lab_flo_effect'], 'skills' => [],
            'max_steps' => 4, 'requires_approval' => ['lab_flo_effect'],
        ]]);
        $this->app->make(PrismManager::class)->extend('agent-flo-script',
            static fn () => new Anthropic('test-only-agent-flo', '2023-06-01', ScriptedTransport::URL));
        $script = new ScriptedTransport($steps, 8, 65536, 1048576);
        $script->install();
        $this->app->make(ToolRegistry::class)->register((new Tool)->as('lab_flo_effect')->for('One real local effect.')
            ->withNumberParameter('amount', 'Increment')->using(function (int $amount): string {
                $this->effects += $amount;

                return 'effect:'.$this->effects;
            }));
        $session = $this->app->make(PrismHarness::class)->session(User::factory()->create(), 'flo-boundary')
            ->usingMode('flo_boundary')->usingProvider('agent-flo-script')->usingModel('lab-scripted');

        return [$session, $script, RunContext::root('flo_boundary_control', new RunBudget(maxSteps: 8))];
    }

    private function mainScript(): array
    {
        return [
            ['tools' => ['lab_flo_effect'], 'reply' => [['type' => 'tool_use', 'id' => 'effect_call', 'name' => 'lab_flo_effect', 'input' => ['amount' => 1]]]],
            ['tools' => ['lab_flo_effect'], 'results' => ['effect_call' => 'effect:1'], 'reply' => [['type' => 'text', 'text' => 'done']]],
        ];
    }

    public function test_the_real_harness_parks_the_scripted_call_and_executes_only_after_host_approval(): void
    {
        [$session, $script, $context] = $this->control($this->mainScript());
        $pending = $session->send('Apply one effect.', context: $context);
        $this->assertTrue($pending->awaitingApproval());
        $this->assertSame(0, $this->effects);
        $this->assertCount(1, $pending->pendingApprovals());
        $done = $session->approve($pending->pendingApprovals()[0], context: $context);
        $this->assertSame(1, $this->effects);
        $this->assertSame('done', $done->text());
        $this->assertFalse($done->awaitingApproval());
        $script->assertConsumed();
    }

    public function test_two_resumes_and_a_duplicate_approval_do_not_execute_the_approved_call_again(): void
    {
        // Idle continuation replies may be requested by send(''); none contains
        // another call. Their number is not the execution-once assertion.
        $idle = ['tools' => ['lab_flo_effect'], 'reply' => [['type' => 'text', 'text' => 'done']]];
        [$session, $script, $context] = $this->control([...$this->mainScript(), $idle, $idle, $idle]);
        $pending = $session->send('Apply one effect.', context: $context);
        $approval = $pending->pendingApprovals()[0];
        $session->approve($approval, context: $context);
        $this->assertSame(1, $this->effects);
        $session->send('', context: $context);
        $session->send('', context: $context);
        $session->approve($approval, context: $context);
        $this->assertSame(1, $this->effects);
        $this->assertGreaterThanOrEqual(2, $script->receipt()['scripted_http_requests']);
        $this->assertSame($script->receipt()['scripted_http_requests'], $script->receipt()['http_attempts']);
    }

    public function test_reusing_a_stored_call_is_refused_without_host_rows_or_repeated_effects(): void
    {
        $idle = ['tools' => ['lab_flo_effect'], 'reply' => [['type' => 'text', 'text' => 'done']]];
        [$session, $script, $context] = $this->control([...$this->mainScript(), $idle]);
        $pending = $session->send('Apply one effect.', context: $context);
        $approval = $pending->pendingApprovals()[0];
        $session->approve($approval, context: $context);
        $stored = null;
        foreach ($session->thread()->messages() as $message) {
            if ($message instanceof AssistantMessage && ($message->toolCalls[0]->id ?? null) === 'effect_call') {
                $stored = $message;
            }
        }
        $this->assertNotNull($stored);
        $before = $session->thread()->storedMessages()->count();
        $refusal = null;
        try {
            $session->thread()->record([$stored], toolNames: ['lab_flo_effect']);
        } catch (DuplicateToolCallId $error) {
            $refusal = $error;
        }
        $this->assertInstanceOf(DuplicateToolCallId::class, $refusal);
        $this->assertSame('duplicate_tool_call_id', $refusal->code());
        $this->assertSame($before, $session->thread()->storedMessages()->count());
        $this->assertSame(1, $this->effects);
        $session->approve($approval, context: $context);
        // The idle continuation adds its assistant reply, never the refused
        // call or a fabricated second outcome for it.
        $this->assertSame($before + 1, $session->thread()->storedMessages()->count());
        $messages = iterator_to_array($session->thread()->messages(), false);
        $last = $messages[array_key_last($messages)];
        $this->assertInstanceOf(AssistantMessage::class, $last);
        $this->assertSame('done', $last->content);
        $this->assertSame(1, $this->effects);
        $script->assertConsumed();
    }
}
