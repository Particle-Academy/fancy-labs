<?php

declare(strict_types=1);

namespace App\Lab;

use App\Lab\Feedback\LabBuildError;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Tests\LabTest;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\StreamEventType;
use Throwable;

/**
 * The agent's build, STREAMED — so a person can watch it work and steer it.
 *
 * `LabRunner::build()` waits for the whole answer and then reports. That is
 * right for CI and useless for watching: the interesting part of an agent
 * building a graph is the order it does things in, which tools it reaches for,
 * and where it changes its mind — all of which a final transcript flattens.
 *
 * This runs the request through Harness `stream()` and appends to a
 * {@see RunLog} as each event arrives, so the page can show the work in
 * progress and the graph filling in.
 *
 * ## What is recorded, and why not everything
 *
 * Tool calls, tool results, the model's own text, and a GRAPH SNAPSHOT after
 * every mutating call. Text deltas are accumulated and written once per step
 * rather than per token: a log with one entry per token is a log nobody reads,
 * and the poller would spend its budget on re-transferring prose.
 *
 * ## The guidance the human types
 *
 * `$guidance` is appended to the brief as an explicit, labelled instruction
 * rather than blended into it. A reader of the log must be able to tell what
 * the scenario asked for from what a person added mid-session — otherwise the
 * pre-set expectation quietly stops being the thing the run was judged against,
 * which is the one property this lab is built on.
 */
final class WatchedBuild
{
    /** Tools whose success changes the graph, so the snapshot is worth taking. */
    private const MUTATING = [
        'create_workflow', 'import_workflow', 'add_node', 'configure_node',
        'connect_nodes', 'remove_node', 'remove_edge',
    ];

    /**
     * @return array{exported:?array<string,mixed>, transcript:string, refused:bool, error:?string, exception:?Throwable, budgetSession:string}
     */
    public function run(LabTest $test, FlowTools $tools, RunLog $log, string $guidance = '', ?string $budgetSession = null): array
    {
        $log->append('started', [
            'test' => $test->id,
            'title' => $test->title,
            'toolMode' => $tools->mode(),
            'guidance' => $guidance !== '' ? $guidance : null,
        ]);

        // The expectations, on the record BEFORE the first token. A viewer must
        // be able to see they were written first -- that is the instrument.
        $log->append('expectation', [
            'structural' => $test->structural,
            'semantic' => $test->semantic,
            'mustUseKinds' => $test->mustUseKinds,
        ]);

        $workflowId = null;
        $exported = null;
        $transcript = [];
        $text = '';
        $refused = false;
        $budgetSession ??= 'flow-'.substr(hash('sha256', $log->runId), 0, 40);
        $streamFailure = null;
        $observerFailure = null;
        $streamFinish = FinishReason::Unknown;
        $stopReason = null;

        try {
            [$session, $context] = app(LabHarnessSessions::class)->open('flow_build', (string) config('lab.model'), $log->runId, $budgetSession, $tools);
            $stream = app(AgentRuntime::class)->stream($session, $this->prompt($test, $guidance), toolNames: $tools->names(), context: $context);

            foreach ($stream as $event) {
                // `type()` is a METHOD on the event class, not a property. The
                // first version read `$event->type`, which is always null -- so
                // every case fell through and a watched run recorded nothing but
                // its own opening entries while the agent worked perfectly.
                switch ($event->type()) {
                    case StreamEventType::ToolCall:
                        $call = $event->toolCall;
                        // A malformed call is recorded as such, not read: since
                        // prism 0.152.0 reading it throws, which ended the run.
                        $failure = ToolCallArguments::failure($call);
                        $args = $failure === null ? $this->arguments($call) : [];
                        if ($tools->observerIdentity($call->name) !== null && is_string($args['workflow_id'] ?? null)) {
                            $workflowId = $args['workflow_id'];
                        }

                        $transcript[] = '→ '.$call->name.($failure === null ? '' : ' (arguments could not be read)');
                        $log->append('tool_call', $failure === null
                            ? ['tool' => $call->name, 'arguments' => $args]
                            : ['tool' => $call->name, 'arguments' => [], 'arguments_malformed' => true, 'reason' => $failure]);
                        break;

                    case StreamEventType::ToolResult:
                        $toolResult = $event->toolResult;
                        $result = $this->resultText($toolResult->result);
                        $transcript[] = '← '.substr($result, 0, 200);

                        $log->append('tool_result', [
                            'tool' => $toolResult->toolName,
                            // Truncated for the LOG only -- the agent still sees
                            // the whole result. A 30KB kind listing in a live
                            // feed is unreadable and would dominate every poll.
                            'result' => substr($result, 0, 1200),
                            'truncated' => strlen($result) > 1200,
                            'success' => $event->success,
                        ]);

                        $identity = $tools->observerIdentity($toolResult->toolName);
                        if ($identity === null || ! in_array($identity['name'], [...self::MUTATING, 'export_workflow'], true)) {
                            break;
                        }

                        try {
                            if (! $event->success) {
                                // Ordinary tool failures can be retried by the
                                // model; the failed result is already logged.
                                // Clear older evidence until an export succeeds.
                                if ($identity['name'] === 'export_workflow') {
                                    $exported = null;
                                }
                                break;
                            }
                            $payload = FlowToolPayload::decode($result, $identity['name'], $identity['wire']);
                            if ($identity['name'] === 'export_workflow') {
                                $exported = FlowToolPayload::exported($payload);
                            } else {
                                $id = $payload['workflow_id'] ?? $workflowId;
                                if (! is_string($id) || $id === '') {
                                    throw LabBuildError::observer('the mutation returned no workflow identity');
                                }
                                $workflowId = $id;
                                $log->snapshotGraph($workflowId);
                            }
                        } catch (LabBuildError $e) {
                            // Never abandon the SDK generator: its usage and
                            // reservations must settle before we fail the build.
                            $observerFailure ??= $e;
                            $log->append('observer_error', ['tool' => $toolResult->toolName, 'message' => $e->getMessage()]);
                        }
                        break;

                    case StreamEventType::TextDelta:
                        $text .= $event->delta;
                        break;

                    case StreamEventType::StepFinish:
                        // Accumulated deltas written ONCE per step. One entry
                        // per token is a log nobody reads, and the poller would
                        // spend its budget re-transferring prose.
                        if (trim($text) !== '') {
                            $log->append('thought', ['text' => trim($text)]);
                            $text = '';
                        }
                        break;

                    case StreamEventType::Error:
                        $log->append('error', ['message' => (string) ($event->message ?? 'unknown')]);

                        // A stream the provider ENDED with an error is the lab not
                        // getting to run, not the agent failing to build. Raised,
                        // it lands in the catch below and the lane reports it.
                        // Harness 0.18 treats every provider ErrorEvent as
                        // terminal, including older core recoverable flags.
                        // Drain before raising so the bill still settles.
                        $streamFailure ??= LabBuildError::fromStream((string) ($event->errorType ?? 'error'), (string) ($event->message ?? 'unknown'));
                        break;

                    case StreamEventType::StreamEnd:
                        $streamFinish = $event->usage === null && ProviderFinish::canJudge($event->finishReason)
                            ? FinishReason::Unknown : $event->finishReason;
                        $stopReason = $event->additionalContent['stop_reason'] ?? null;
                        // The harness can forward a server-tool Pause end and
                        // continue. Judge that reason only after it is drained.
                        if ($streamFinish !== FinishReason::Pause) {
                            try {
                                LabBuildError::assertProviderFinished($streamFinish, $context->budget->maxOutputTokensPerCall, is_string($stopReason) ? $stopReason : null);
                            } catch (LabBuildError $failure) {
                                $streamFailure ??= $failure;
                            }
                        }
                        break;

                    default:
                        break;
                }
            }

            if (trim($text) !== '') {
                $log->append('thought', ['text' => trim($text)]);
            }
            if ($streamFailure !== null) {
                throw $streamFailure;
            }
            LabBuildError::assertProviderFinished($streamFinish, $context->budget->maxOutputTokensPerCall, is_string($stopReason) ? $stopReason : null);
            if ($observerFailure !== null) {
                throw $observerFailure;
            }
        } catch (Throwable $e) {
            // A REFUSAL is not a failed build -- the agent never got to try, and
            // that is a fact about the brief's wording rather than the tools.
            $refused = ! ($e instanceof RunNotPermitted || $e instanceof SiteBudgetRefused || $e instanceof LabBuildError)
                && str_contains(strtolower($e->getMessage()), 'refus');

            $log->append('error', ['message' => $e::class.': '.$e->getMessage()]);

            return [
                'exported' => null,
                'transcript' => implode("\n", $transcript),
                'refused' => $refused,
                'error' => $e->getMessage(),
                // The lane needs the exception itself, not only its message: a
                // build that THREW is the lab breaking, and it is reported.
                'exception' => $e,
                'budgetSession' => $budgetSession,
            ];
        }

        return [
            'exported' => $exported,
            'transcript' => implode("\n", $transcript),
            'refused' => $refused,
            'error' => null,
            'exception' => null,
            'budgetSession' => $budgetSession,
        ];
    }

    /** @return array<string,mixed> */
    private function arguments(object $call): array
    {
        // `ToolCall::arguments()` is a method on the value object; some
        // providers also expose the raw string. Both handled rather than
        // assumed, because a wrong guess here shows an empty argument list
        // beside a tool call that plainly had arguments.
        if (method_exists($call, 'arguments')) {
            $args = $call->arguments();
            if (is_array($args)) {
                return $args;
            }
            if (is_string($args)) {
                $decoded = json_decode($args, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return [];
    }

    private function resultText(mixed $result): string
    {
        return is_array($result)
            ? (json_encode($result, JSON_UNESCAPED_SLASHES) ?: '')
            : (string) $result;
    }

    private function prompt(LabTest $test, string $guidance): string
    {
        $prompt = $test->brief;

        if ($test->mustUseKinds !== []) {
            $prompt .= "\n\nThis workflow MUST use these node kinds: ".implode(', ', $test->mustUseKinds).'.';
        }

        if (trim($guidance) !== '') {
            // LABELLED, not blended. A reader of the log has to be able to tell
            // what the scenario asked for from what a person added, or the
            // pre-set expectation stops being what the run was judged against.
            $prompt .= "\n\nADDITIONAL GUIDANCE FROM THE OPERATOR:\n".trim($guidance);
        }

        return $prompt."\n\nFinish by calling `export_workflow`.";
    }

    public static function systemPrompt(): string
    {
        return <<<'PROMPT'
        You build fancy-flow workflows using ONLY the tools provided.

        Work in this order, and do not skip the first two steps:

        1. `list_node_kinds` to see what exists — including this application's
           own kinds, not just the built-in ones.
        2. `describe_node_kind` for every kind you intend to use, BEFORE you use
           it. This is where you learn a node's PORTS and the FIELDS it emits.
        3. `create_workflow`, then `add_node` / `configure_node` / `connect_nodes`.
        4. `validate_workflow`, and fix whatever it reports.
        5. `export_workflow` — always finish with this, or your work cannot be
           checked.

        Three things that will silently ruin a workflow if you guess at them:

        PORTS ARE NOT FIELDS. `sourceHandle` names an output PORT of the source
        node. It is not a field of that node's payload. An edge naming a port the
        node does not publish binds nothing at run time — it does not error, it
        delivers nothing, and the downstream template renders empty while being
        completely correct. If a node publishes a single output, leave
        `sourceHandle` off entirely.

        A NODE THAT DECLARES NO FIELDS IS UNKNOWN, NOT EMPTY. When
        `describe_node_kind` reports `emits.fields: null`, nobody has stated what
        that node emits — it does not mean it emits nothing. Do not refuse to
        reference it on that basis. `emits.fields: []` is the opposite: an
        explicit claim that there is nothing addressable there.

        A CONDITION THAT DOES NOT RESOLVE IS FALSE. `branch` routes on
        truthiness, and a `{{ }}` path naming a field that does not exist
        resolves to nothing, which is falsy — so the run takes the `false` port
        for a reason that has nothing to do with the data. Use the field names
        the brief gives you. A node's inputs arrive under `in` when they came
        along an edge, and at the top level when the payload was seeded onto an
        entry node.

        Prefer the smallest workflow that genuinely satisfies the brief. Extra
        nodes are not credit.
        PROMPT;
    }
}
