<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use LabAgentFlo\ScriptedTransport;
use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Anthropic;
use Prism\Prism\Tool;
use RuntimeException;
use Tests\TestCase;

class AgentFloTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $file = base_path('lanes/agent-flo/host/ScriptedTransport.php');
        if (is_file($file)) {
            require_once $file;
        }
    }

    public function test_native_prism_dispatches_the_real_tool_and_returns_its_actual_result(): void
    {
        $this->assertTrue(class_exists(ScriptedTransport::class), 'The isolated agent-flo HTTP script is missing.');
        $script = new ScriptedTransport([
            ['tools' => ['count_effect'], 'reply' => [['type' => 'tool_use', 'id' => 'call_effect', 'name' => 'count_effect', 'input' => ['amount' => 3]]]],
            ['tools' => ['count_effect'], 'results' => ['call_effect' => 'effect:3'], 'reply' => [['type' => 'text', 'text' => 'done']]],
        ], 8, 65536, 1048576);
        $script->install();
        $this->app->make(PrismManager::class)->extend('agent-flo-script', fn () => new Anthropic('test-only-agent-flo', '2023-06-01', ScriptedTransport::URL));
        $effect = 0;
        $tool = (new Tool)->as('count_effect')->for('A real local effect.')
            ->withNumberParameter('amount', 'Increment')->using(function (int $amount) use (&$effect): string {
                $effect += $amount;

                return 'effect:'.$effect;
            });

        $response = Prism::text()->using('agent-flo-script', 'lab-scripted')
            ->withPrompt('Call once')->withTools([$tool])->withMaxSteps(4)->asText();

        $this->assertSame(3, $effect);
        $this->assertSame('done', $response->text);
        $results = $response->steps->flatMap(static fn ($step): array => $step->toolResults)->all();
        $this->assertCount(1, $results);
        $this->assertSame('effect:3', $results[0]->result);
        $this->assertSame(2, $script->receipt()['scripted_http_requests']);
        $this->assertSame(0, $script->receipt()['external_model_calls']);
        $script->assertConsumed();
    }

    public function test_the_script_refuses_an_unexpected_endpoint_before_any_network_send(): void
    {
        $this->assertTrue(class_exists(ScriptedTransport::class), 'The isolated agent-flo HTTP script is missing.');
        $script = new ScriptedTransport([], 8, 65536, 1048576);
        $script->install();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected agent-flo model request');
        Http::get('https://not-the-script.invalid/');
    }

    public function test_a_missing_hostile_result_cannot_satisfy_the_script(): void
    {
        $this->assertTrue(class_exists(ScriptedTransport::class), 'The isolated agent-flo HTTP script is missing.');
        $script = new ScriptedTransport([
            ['tools' => [], 'results' => ['hostile_call' => 'HOSTILE_SENTINEL'], 'reply' => [['type' => 'text', 'text' => 'done']]],
        ], 8, 65536, 1048576);
        $script->install();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing actual tool result');
        Http::post(ScriptedTransport::URL.'/messages', ['model' => 'lab-scripted', 'messages' => [], 'tools' => []]);
    }

    public function test_a_rejected_http_attempt_is_still_visible_in_the_receipt(): void
    {
        $script = new ScriptedTransport([], 8, 65536, 1048576);
        $script->install();
        try {
            Http::post(ScriptedTransport::URL.'/messages', ['model' => 'lab-scripted', 'messages' => [], 'tools' => []]);
            $this->fail('An exhausted transport must refuse.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('exhausted', $error->getMessage());
        }
        $receipt = $script->receipt();
        $this->assertArrayHasKey('http_attempts', $receipt, 'Refused transport attempts must not disappear from before-provider checks.');
        $this->assertSame(1, $receipt['http_attempts']);
        $this->assertSame(0, $receipt['scripted_http_requests']);
    }

    public function test_a_new_native_scenario_replaces_the_previous_http_script(): void
    {
        foreach (['first', 'second'] as $text) {
            $script = new ScriptedTransport([['tools' => [], 'reply' => [['type' => 'text', 'text' => $text]]]], 8, 65536, 1048576);
            $script->install();
            $error = null;
            $response = null;
            try {
                $response = Http::post(ScriptedTransport::URL.'/messages', ['model' => 'lab-scripted', 'messages' => [], 'tools' => []]);
            } catch (RuntimeException $failure) {
                $error = $failure->getMessage();
            }
            $this->assertNull($error, 'A previous scenario intercepted the next native request.');
            $this->assertSame($text, $response->json('content.0.text'));
            $this->assertSame(1, $script->receipt()['http_attempts']);
            $script->assertConsumed();
        }
    }
}
