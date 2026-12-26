<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LabRunner;
use App\Lab\Tests\LabTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Usage;
use ReflectionMethod;
use Tests\TestCase;

final class FlowEvidenceReviewerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_actual_semantic_request_contains_results_but_no_native_profiler_payload(): void
    {
        Http::preventStrayRequests();
        $fake = Prism::fake([TextResponseFake::make()
            ->withText('{"outcome":"pass","reasoning":"The result matches.","evidence":["answer:42"]}')
            ->withUsage(new Usage(10, 5))]);
        $test = new LabTest(1, 'test-1', null, 'flow', 'Flow', 'Compute the answer.', 'It runs.', 'The answer is 42.', null, [], false, [], null, [], str_repeat('a', 64), 'approved');
        $outcome = ['ok' => true, 'outputs' => ['answer' => 42], 'snapshots' => [],
            'engine_evidence' => ['name' => '@particle-academy/fancy-flow', 'measurement' => [
                'sources' => [['path' => 'private-profiler-path-361', 'functions' => [['count' => 17]]]],
            ]]];

        $verdict = (new ReflectionMethod(LabRunner::class, 'reviewSemantics'))->invoke(new LabRunner, $test, [], $outcome);

        $this->assertTrue($verdict->passed(), $verdict->reasoning);
        $prompt = '';
        $fake->assertRequest(function (array $requests) use (&$prompt): void {
            $this->assertCount(1, $requests);
            foreach ($requests[0]->messages() as $message) {
                $prompt .= method_exists($message, 'text') ? $message->text() : (string) ($message->content ?? '');
            }
        });
        $this->assertStringContainsString('"answer": 42', $prompt);
        $this->assertStringNotContainsString('engine_evidence', $prompt);
        $this->assertStringNotContainsString('private-profiler-path-361', $prompt);
        $this->assertStringNotContainsString('"functions"', $prompt);
        $this->assertSame('private-profiler-path-361', $outcome['engine_evidence']['measurement']['sources'][0]['path'], 'Prompt filtering must not mutate the settlement evidence.');
    }

    public function test_a_measurement_fault_never_opens_a_semantic_model_call(): void
    {
        Http::preventStrayRequests();
        $fake = Prism::fake();
        $test = new LabTest(1, 'test-1', null, 'flow', 'Flow', 'Run.', 'Run.', 'Run.', null, [], false, [], null, [], str_repeat('a', 64), 'approved');
        $verdict = (new ReflectionMethod(LabRunner::class, 'reviewSemantics'))->invoke(new LabRunner, $test, [], [
            'ok' => false, 'infrastructure_error' => 'Lab Flow measurement fault: profiler refused.',
        ]);
        $this->assertSame('unknown', $verdict->outcome->value);
        $this->assertStringContainsString('measurement fault', $verdict->reasoning);
        $fake->assertCallCount(0);
    }
}
