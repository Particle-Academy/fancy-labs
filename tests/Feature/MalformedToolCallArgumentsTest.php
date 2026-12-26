<?php

declare(strict_types=1);

use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\FlowTools;
use App\Lab\Overseer\Chat\HarnessEvents;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\ToolCallArguments;
use App\Lab\WatchedBuild;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Testing\TextStepFake;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

/*
 * A model can send tool arguments that cannot be used: text that is not JSON,
 * or JSON that is not a map of named values. Since prism 0.152.0,
 * `ToolCall::arguments()` THROWS for such a call, and the stream still emits a
 * `ToolCallEvent` for it -- so every place that narrates a tool call by reading
 * its arguments turned one bad call into a crashed run or a dead chat stream.
 *
 * Each call site must record the call as malformed instead, and must never echo
 * the raw arguments: they are exactly the text that could not be read.
 */

uses(TestCase::class, RefreshDatabase::class);

const RAW_MARKER = 'raw-text-that-must-not-be-echoed';

function malformedCall(string $name = 'add_node', string $id = 'call-bad'): ToolCall
{
    // An unterminated object: not JSON, so arguments() throws.
    return new ToolCall($id, $name, '{"workflow_id": "'.RAW_MARKER.'"');
}

function stepWithCall(ToolCall $call): TextResponseFake
{
    return TextResponseFake::make()
        ->withSteps(collect([TextStepFake::make()->withToolCalls([$call])->withUsage(new Usage(100, 20))]))
        ->withUsage(new Usage(100, 20));
}

it('confirms the fixture is a call prism refuses to read', function (): void {
    expect(malformedCall()->hasMalformedArguments())->toBeTrue();
    expect(fn () => malformedCall()->arguments())->toThrow(PrismException::class);
});

it('maps a malformed ToolCallEvent to a tool.called flagged as malformed, without the raw arguments', function (): void {
    $events = (new HarnessEvents('thread-1', 'turn-1'))->map(new ToolCallEvent('e1', time(), malformedCall(), 'msg-1'));

    $called = collect($events)->firstWhere('type', 'tool.called');
    expect($called)->not->toBeNull();
    expect($called['data']['toolCallId'])->toBe('call-bad');
    expect($called['data']['name'])->toBe('add_node');
    expect($called['data']['args'])->toEqual(new stdClass);
    expect($called['data']['argsMalformed'])->toBeTrue();
    expect(json_encode($events))->not->toContain(RAW_MARKER);
});

it('leaves a well-formed tool.called exactly as it was', function (): void {
    $events = (new HarnessEvents('thread-1', 'turn-1'))->map(new ToolCallEvent('e1', time(), new ToolCall('call-ok', 'add_node', ['workflow_id' => 'w1']), 'msg-1'));

    expect($events)->toBe([['type' => 'tool.called', 'runId' => 'r_turn-1', 'data' => [
        'toolCallId' => 'call-ok', 'name' => 'add_node', 'args' => ['workflow_id' => 'w1'],
    ]]]);
});

it('maps a malformed ToolApprovalRequestEvent to an approval that says so, without the raw arguments', function (): void {
    $harness = new HarnessEvents('thread-1', 'turn-1');
    $events = $harness->map(new ToolApprovalRequestEvent('e1', time(), malformedCall(), 'msg-1', 'appr-1'));

    $requested = collect($events)->firstWhere('type', 'approval.requested');
    expect($requested)->not->toBeNull();
    expect($requested['data']['approval']['approvalId'])->toBe(HarnessEvents::APPROVAL_PREFIX.'appr-1');
    expect($requested['data']['approval']['argsMalformed'])->toBeTrue();
    expect(json_encode($events))->not->toContain(RAW_MARKER);
    expect($harness->awaitingApproval())->toBeTrue();
});

it('reads a resumed approval call without throwing, flagged and without the raw arguments', function (): void {
    // PrismOverseerHarness::decide() and OverseerBackend go through these two.
    expect(ToolCallArguments::failure(malformedCall()))->toBe('Tool call arguments for tool add_node are not valid JSON');
    expect(ToolCallArguments::failure(new ToolCall('ok', 'add_node', ['a' => 1])))->toBeNull();

    $approval = (new HarnessEvents('thread-1', 'turn-1'))->approval('appr-2', 'call-bad', 'add_node', [], true);
    expect($approval['data']['approval']['argsMalformed'])->toBeTrue();
    expect($approval['data']['approval']['summary'])->toContain('could not be read');

    $wellFormed = (new HarnessEvents('thread-1', 'turn-1'))->approval('appr-3', 'call-ok', 'add_node', ['a' => 1]);
    expect($wellFormed['data']['approval'])->not->toHaveKey('argsMalformed');
});

it('leaves a well-formed run-log entry exactly as it was', function (): void {
    expect(ToolCallArguments::logEntry(new ToolCall('ok', 'add_node', ['workflow_id' => 'w1'])))
        ->toBe(['tool' => 'add_node', 'arguments' => ['workflow_id' => 'w1']]);
});

it('records a malformed call in a watched flow build instead of failing the run', function (): void {
    Http::preventStrayRequests();
    PrismMcp::shouldReceive('server')->once()->with('flow')->andThrow(new RuntimeException('Offline fixture; native path.'));
    $tools = FlowTools::resolve();
    Prism::fake([stepWithCall(malformedCall())]);
    $log = RunLog::start('malformed-flow');

    $build = (new WatchedBuild)->run(LabTest::fromRow((new LabTests)->findBySlug('batch-scoring')), $tools, $log);

    expect($build['exception'])->toBeNull();
    expect($build['error'])->toBeNull();
    $entry = collect($log->entries())->firstWhere('type', 'tool_call');
    expect($entry)->not->toBeNull();
    expect($entry['tool'])->toBe('add_node');
    expect($entry['arguments'])->toBe([]);
    expect($entry['arguments_malformed'])->toBeTrue();
    expect(json_encode($log->entries()))->not->toContain(RAW_MARKER);
});

it('records a malformed call in a document build instead of failing the build', function (): void {
    Http::preventStrayRequests();
    Prism::fake([stepWithCall(malformedCall('write_document'))]);
    $log = RunLog::start('malformed-doc');
    $runner = new DocLabRunner(new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4)))));
    $test = new LabTest(
        testId: 0, id: 'malformed-doc', slug: null, lab: 'documents', title: 'Malformed call',
        brief: 'A memo.', structural: 'Any valid document.', semantic: 'Reads as a memo.', kind: 'document',
        mustUseKinds: [], expectsPause: false, input: [], referenceGraph: null, referenceIds: [], digest: '', status: 'approved',
    );
    foreach (['runId' => 'malformedrun', 'log' => $log, 'guidance' => '', 'model' => null, 'buildUsage' => []] as $property => $value) {
        (new ReflectionProperty($runner, $property))->setValue($runner, $value);
    }

    (new ReflectionMethod($runner, 'build'))->invoke($runner, $test);

    $entry = collect($log->entries())->firstWhere('type', 'tool_call');
    expect($entry)->not->toBeNull();
    expect($entry['tool'])->toBe('write_document');
    expect($entry['arguments'])->toBe([]);
    expect($entry['arguments_malformed'])->toBeTrue();
    expect(json_encode($log->entries()))->not->toContain(RAW_MARKER);
});
