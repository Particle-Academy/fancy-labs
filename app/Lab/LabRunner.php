<?php

declare(strict_types=1);

namespace App\Lab;

use App\Lab\Feedback\LabBuildError;
use App\Lab\Lanes\FlowMeasurementFault;
use App\Lab\Lanes\FlowRuntime;
use App\Lab\Lanes\LaneRuntime;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Tests\LabTest;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Registry\KindId;
use FancyFlow\Schema\FlowGraph;
use FancyFlow\Workflow;
use Prism\Harness\AgentRuntime;
use RuntimeException;
use Throwable;

/**
 * Runs one {@see LabTest}: the agent builds, the lab checks, the verdicts stay apart.
 *
 * ## The order is the whole design
 *
 * 1. The expectation already exists — it is a field on the scenario, written
 *    when the scenario was authored.
 * 2. The agent builds, holding the flow-authoring tools and nothing else.
 * 3. The graph is checked STRUCTURALLY by machine: does it parse, do its edges
 *    name real ports, does it run.
 * 4. The behaviour is checked SEMANTICALLY against the pre-set expectation.
 * 5. Both verdicts are reported separately, and a 0L is filed only if the run
 *    taught something that outlives it.
 *
 * ## The reviewer does not read the builder's reasoning
 *
 * {@see self::reviewSemantics()} is given the brief, the pre-set expectation and
 * the ACTUAL RESULT — and deliberately not the build transcript. A reviewer that
 * reads the builder's explanation is being asked to evaluate an argument rather
 * than an outcome, and a fluent wrong argument beats a terse right one every
 * time. This is the same failure the pre-set expectation exists to prevent, one
 * layer up: judging output you have already been told how to interpret.
 *
 * ## What the lab refuses to do
 *
 * It does not retry a failed build and report the retry. A harness that quietly
 * takes the best of three runs is measuring its own persistence.
 */
final class LabRunner
{
    private ?array $engineEvidence = null;

    private ?array $engineIdentity = null;

    public function __construct(
        private readonly Coverage $coverage = new Coverage,
        private readonly ?FlowRuntime $runtime = null,
    ) {}

    public function coverage(): Coverage
    {
        return $this->coverage;
    }

    /**
     * Judge a graph NOBODY'S AGENT BUILT -- the control.
     *
     * Runs a hand-authored reference through the identical checker. Without it
     * every red scenario is ambiguous between three causes: the agent built the
     * wrong thing, the engine or tools are broken, or the expectation is
     * unsatisfiable as written.
     *
     * If the reference passes and the agent fails, it is the agent. If the
     * reference fails too, it was never the agent -- and the lab has found a
     * defect in the thing it is supposed to be testing, or an expectation that
     * cannot be met. Either is more valuable than the verdict it replaces.
     *
     * This also tests the CHECKER. A checker that rejects a correct graph is
     * broken in the direction nobody notices, because its output still looks
     * like diligence.
     */
    public function runReference(LabTest $test, array $schema, \DateTimeInterface $now): RunReport
    {
        $this->engineEvidence = null;
        $this->engineIdentity = null;
        $import = Workflow::import($schema, registry: app(NodeKindRegistry::class));

        if (! $import->ok || $import->graph->nodes === []) {
            return new RunReport(
                test: $test,
                mode: 'reference',
                gap: null,
                structural: Verdict::fail(
                    'The reference graph did not import.',
                    array_map(static fn ($i): string => (string) $i->message, $import->issues),
                ),
                semantic: Verdict::unknown('No graph, so nothing to judge.'),
                kindsUsed: [],
                exported: $schema,
                transcript: '(reference flow — no agent involved)',
                filedAt: $now,
            );
        }

        $structural = $this->checkStructure($test, $import->graph, $schema);
        $kinds = $this->kindsIn($import->graph);

        if ($structural->passed()) {
            // A reference is authored to the expectation, so it can only ever
            // support the BUILD claim -- never the semantic one.
            $this->coverage->record($test->id, $kinds, semanticPassed: false);
        }

        return new RunReport(
            test: $test,
            mode: 'reference',
            gap: null,
            structural: $structural,
            // The reference is authored TO the expectation, so asking a model
            // whether it meets one is asking whether the author can read. The
            // control exists to check the STRUCTURE and the checker, and saying
            // so beats a pass that means nothing.
            semantic: Verdict::unknown('Reference flows are authored to the expectation; a semantic verdict on one measures nothing.'),
            kindsUsed: $kinds,
            exported: $schema,
            transcript: '(reference flow — no agent involved)',
            filedAt: $now,
            engineEvidence: $this->engineEvidence,
            engineIdentity: $this->engineIdentity,
        );
    }

    /**
     * Judge a build that has ALREADY happened.
     *
     * Split out so the watched (streamed) path and the batch path are judged by
     * the SAME code. A second judge for the UI would be a second answer to "is
     * this correct", and the two would agree until they did not -- with the page
     * and CI reporting different verdicts on one graph and nothing to say which
     * was right.
     *
     * @param  array{exported:?array<string,mixed>, transcript:string, refused:bool, error:?string}  $build
     */
    public function judge(LabTest $test, array $build, FlowTools $tools, \DateTimeInterface $now): RunReport
    {
        $this->engineEvidence = null;
        $this->engineIdentity = null;
        if ($build['exported'] === null) {
            return new RunReport(
                test: $test,
                mode: $tools->mode(),
                gap: $tools->gap(),
                // A REFUSAL is not a failed build: the agent never got to try,
                // and that is a fact about the brief rather than the tools.
                structural: $build['refused']
                    ? Verdict::unknown(
                        'The model declined the brief, so the agent never attempted a build. That is a '
                        .'finding about how the scenario is worded, not about the tools.',
                        ['transcript: '.$build['transcript']],
                    )
                    : Verdict::fail(
                        'The agent did not produce a workflow that could be exported and parsed.',
                        array_filter([$build['error'], 'transcript: '.$build['transcript']]),
                    ),
                semantic: Verdict::unknown('No graph was produced, so there was no behaviour to judge.'),
                kindsUsed: [],
                exported: null,
                transcript: $build['transcript'],
                filedAt: $now,
            );
        }

        $import = Workflow::import($build['exported'], registry: app(NodeKindRegistry::class));

        if (! $import->ok || $import->graph->nodes === []) {
            return new RunReport(
                test: $test,
                mode: $tools->mode(),
                gap: $tools->gap(),
                structural: Verdict::fail(
                    'The exported workflow did not import.',
                    array_map(static fn ($i): string => (string) $i->message, $import->issues),
                ),
                semantic: Verdict::unknown('No usable graph, so there was no behaviour to judge.'),
                kindsUsed: [],
                exported: $build['exported'],
                transcript: $build['transcript'],
                filedAt: $now,
            );
        }

        $graph = $import->graph;
        $structural = $this->checkStructure($test, $graph, $build['exported']);
        $kinds = $this->kindsIn($graph);

        $semantic = $structural->passed()
            ? $this->reviewSemantics($test, $build['exported'], $this->attemptRun($graph, $build['exported'], $test->input), $build['budgetSession'] ?? null)
            : Verdict::unknown(
                'The graph did not hold together structurally, so its behaviour was not judged. '
                .'A semantic verdict on a graph that cannot run would be a guess.',
            );

        if ($structural->passed()) {
            $this->coverage->record($test->id, $kinds, $semantic->passed());
        }

        return new RunReport(
            test: $test,
            mode: $tools->mode(),
            gap: $tools->gap(),
            structural: $structural,
            semantic: $semantic,
            kindsUsed: $kinds,
            exported: $build['exported'],
            transcript: $build['transcript'],
            filedAt: $now,
            engineEvidence: $this->engineEvidence,
            engineIdentity: $this->engineIdentity,
        );
    }

    /**
     * Structural check — machine-decided, no model involved.
     *
     * This is the half that must never be a judgement call. `validate_workflow`
     * and the engine already know the answer; asking a model to opine on it
     * would replace a fact with an opinion.
     */
    private function checkStructure(LabTest $test, FlowGraph $graph, array $exported): Verdict
    {
        $evidence = [];
        $problems = [];

        $nodeCount = count($graph->nodes);
        $edgeCount = count($graph->edges);
        $evidence[] = "graph: {$nodeCount} nodes, {$edgeCount} edges";

        if ($nodeCount === 0) {
            $problems[] = 'the workflow has no nodes';
        }

        $used = $this->kindsIn($graph);
        $evidence[] = 'kinds used: '.implode(', ', $used);

        foreach ($test->mustUseKinds as $required) {
            if (! in_array($required, $used, true)) {
                $problems[] = "the scenario requires `{$required}` and the graph does not use it";
            }
        }

        $run = $this->attemptRun($graph, $exported, $test->input);

        if (isset($run['infrastructure_error'])) {
            return Verdict::unknown($run['infrastructure_error'], $evidence);
        }

        // An engine with no executor for a kind the graph uses ran NOTHING. That
        // is a fact about the lane's engine, and reading it as a structural
        // failure would blame the graph for what the engine does not ship.
        if (($run['unsupported'] ?? []) !== []) {
            return Verdict::unknown(
                sprintf(
                    'The %s engine has no executor for %s, so this lane could not run the graph. That is about the engine, not the graph.',
                    LaneRuntime::current()->name,
                    implode(', ', $run['unsupported']),
                ),
                $evidence,
            );
        }

        $evidence[] = 'run: '.json_encode([
            'ok' => $run['ok'],
            'errors' => $run['errors'],
            'paused' => $run['paused'],
        ], JSON_UNESCAPED_SLASHES);

        // AN UNDELIVERED-EDGE WARNING IS A STRUCTURAL FAILURE HERE, even though
        // the engine only warns. The engine cannot refuse it -- a stored graph
        // may legitimately arrive mid-migration -- but an agent that has just
        // been handed the ports and still named one that publishes nothing has
        // made exactly the mistake the authoring API exists to remove.
        foreach ($run['warnings'] as $warning) {
            $problems[] = 'the engine warned: '.$warning;
        }

        // Every lane's engine warns about an edge that delivers nothing and a
        // route taken on a path that did not resolve, so "no warnings" is a
        // check that ran on any lane. Until fancy-flow#17 only PHP did, and a
        // pass elsewhere had to say it could not look. The engines are held to
        // one table (fancy-conformance `flow/run-diagnostics`), and
        // FlowLanesWarnAboutAGraphThatDeliversNothingTest fails if a lane's
        // pinned engine stops warning, since that would make this claim false.
        if ($test->expectsPause && ! $run['paused']) {
            $problems[] = 'the scenario expects the run to pause for a human and it ran to completion';
        }

        if (! $test->expectsPause && ! $run['ok'] && $run['errors'] !== []) {
            $problems[] = 'the run failed: '.implode('; ', $run['errors']);
        }

        return $problems === []
            ? Verdict::pass('The graph parses, uses the required kinds, and runs without warnings.', $evidence)
            : Verdict::fail(implode(' | ', $problems), $evidence);
    }

    /**
     * Semantic review, against the expectation written BEFORE the run.
     *
     * The reviewer gets the brief, the expectation and the result. It does NOT
     * get the build transcript -- see the class docblock.
     *
     * The result includes what each `lab_snapshot` recorded. The node returns
     * null by design, and before the snapshots were carried the reviewer read
     * `snap: null` and guessed: run 1385's python lane failed on evidence the
     * node and rust lanes passed on.
     */
    private function reviewSemantics(LabTest $test, array $exported, ?array $runOutcome, ?string $budgetSession = null): Verdict
    {
        if (isset($runOutcome['infrastructure_error'])) {
            return Verdict::unknown($runOutcome['infrastructure_error']);
        }
        unset($runOutcome['engine_evidence']);
        $prompt = <<<PROMPT
        You are reviewing whether a workflow does what was ASKED. You are not
        reviewing whether it is a valid graph — that has already been checked by
        machine, and it passed.

        THE BRIEF THE AUTHOR WAS GIVEN:
        {$test->brief}

        THE EXPECTATION, WRITTEN BEFORE THE WORKFLOW EXISTED:
        {$test->semantic}

        THE WORKFLOW THAT WAS PRODUCED:
        {$this->json($exported)}

        WHAT HAPPENED WHEN IT RAN:
        {$this->json($runOutcome)}

        A `lab_snapshot` node emits nothing by design, so its entry in `outputs`
        is null whether or not it ran. What each snapshot RECORDED is in
        `snapshots` (node, label, value; a value marked `truncated` is the start
        of its JSON), and `snapshots_omitted` counts any past the limit. Judge
        what was recorded from `snapshots`, never from a null output.

        Judge the workflow against the expectation above, and nothing else. The
        expectation was written first precisely so that a plausible-looking
        workflow cannot redefine what counts as correct.

        If the workflow is good but does something the expectation did not
        describe, say so explicitly — that is a finding about the expectation,
        and it is information rather than a pass or a fail.

        Answer with a single JSON object and no other text:
        {"outcome": "pass" | "fail", "reasoning": "<two or three sentences>", "evidence": ["<specific observations>"]}
        PROMPT;

        try {
            [$session, $context] = app(LabHarnessSessions::class)->open(
                'flow_reviewer', (string) (config('lab.reviewer_model') ?: config('lab.model')),
                $test->id, $budgetSession,
            );
            $response = app(AgentRuntime::class)->send($session, $prompt, toolNames: [], context: $context);
            LabBuildError::assertProviderFinished($response->response->finishReason, $context->budget->maxOutputTokensPerCall, $response->response->additionalContent['stop_reason'] ?? null);

            $decoded = json_decode($this->extractJson($response->text()), true);

            if (! is_array($decoded) || ! isset($decoded['outcome'])) {
                return Verdict::unknown(
                    'The reviewer did not return a usable verdict.',
                    [substr($response->text(), 0, 400)],
                );
            }

            $reasoning = (string) ($decoded['reasoning'] ?? '');
            $evidence = array_map(strval(...), (array) ($decoded['evidence'] ?? []));

            return $decoded['outcome'] === 'pass'
                ? Verdict::pass($reasoning, $evidence)
                : Verdict::fail($reasoning, $evidence);
        } catch (Throwable $e) {
            // A reviewer that could not run is UNKNOWN, never a failure. The
            // workflow is not at fault for the lab's own outage.
            return Verdict::unknown('The semantic review could not run: '.$e->getMessage());
        }
    }

    /**
     * Run the graph on the lane's engine.
     *
     * Unbound, that is fancy-flow-php in-process — every run before lanes. A
     * Node, Python or Rust lane runs the SAME exported schema, seeded the same
     * way, on its own engine; how each engine reports a pause, an error or an
     * undelivered edge is normalised by its runtime, so this checker reads one
     * shape whichever engine ran.
     *
     * @param  array<string,mixed>  $schema
     * @return array{ok:bool, errors:list<string>, warnings:list<string>, paused:bool, paused_detail:mixed, outputs:array<string,mixed>, unsupported:list<string>, snapshots:list<array<string,mixed>>, snapshots_omitted:int}
     */
    private function attemptRun(FlowGraph $graph, array $schema, array $props = []): array
    {
        // A judgement cannot recover execution credit after an unmeasured
        // attempt. A new public judge/reference call resets this evidence.
        if (($this->engineEvidence['provenance'] ?? null) === 'flow-attempt-unmeasured') {
            $measurement = is_array($this->engineEvidence['measurement'] ?? null) ? $this->engineEvidence['measurement'] : [];
            $reason = is_string($measurement['reason'] ?? null) && $measurement['reason'] !== ''
                ? $measurement['reason']
                : 'The earlier Flow attempt was '.(($measurement['state'] ?? null) === 'unsupported' ? 'unsupported' : 'unmeasured')
                    .'; another execution in this judgement is refused.';

            return ['ok' => false, 'errors' => [], 'warnings' => [], 'paused' => false, 'paused_detail' => null,
                'outputs' => [], 'unsupported' => [], 'snapshots' => [], 'snapshots_omitted' => 0,
                'infrastructure_error' => $reason];
        }

        try {
            $answer = ($this->runtime ?? RuntimeExecutors::flow(LaneRuntime::current()->name))->run($schema, self::seedEntryNodes($graph, $props));
            if (is_array($answer['engine_identity'] ?? null)) {
                if ($this->engineIdentity !== null && $this->engineIdentity !== $answer['engine_identity']) {
                    throw new RuntimeException('The Flow engine identity changed between executions.');
                }
                $this->engineIdentity = $answer['engine_identity'];
            }
            if (is_array($answer['engine_evidence'] ?? null)) {
                $measured = $answer['engine_evidence'];
                if (($measured['provenance'] ?? null) === 'flow-attempt-unmeasured') {
                    $this->engineEvidence = $measured;
                    unset($answer['engine_evidence']);

                    return $answer;
                }
                $previous = $this->engineEvidence;
                $identity = array_flip(['name', 'version', 'reference']);
                if ($previous !== null && array_intersect_key($previous, $identity) !== array_intersect_key($measured, $identity)) {
                    throw new FlowMeasurementFault('The Flow engine changed between measured executions.', $measured);
                }
                $used = [];
                foreach ([...($previous['used_packages'] ?? []), ...$measured['used_packages']] as $entry) {
                    $key = $entry['ecosystem'].':'.$entry['name'];
                    if (isset($used[$key]) && $used[$key] !== $entry) {
                        throw new FlowMeasurementFault('A measured Flow dependency changed between executions.', $measured);
                    }
                    $used[$key] = $entry;
                }
                ksort($used);
                $observation = $measured['measurement'];
                $observations = [];
                foreach ([...($previous['observations'] ?? []), $observation] as $item) {
                    $observations[hash('sha256', json_encode($item, JSON_THROW_ON_ERROR))] = $item;
                }
                $this->engineEvidence = array_replace($measured, [
                    'used_packages' => array_values($used), 'observations' => array_values($observations),
                    'measurement' => array_intersect_key($observation, array_flip(['schema', 'phase', 'files', 'packages'])),
                    'execution_count' => ($previous['execution_count'] ?? 0) + 1,
                ]);
            }
            unset($answer['engine_evidence']);

            return $answer;
        } catch (FlowMeasurementFault $e) {
            $this->engineEvidence = array_replace($e->attempt, [
                'provenance' => 'flow-attempt-unmeasured', 'used_packages' => [],
                'measurement' => ['schema' => 'v8-functions-v2', 'state' => 'fault', 'reason' => $e->getMessage()],
            ]);

            return ['ok' => false, 'errors' => [], 'warnings' => [], 'paused' => false, 'paused_detail' => null,
                'outputs' => [], 'unsupported' => [], 'snapshots' => [], 'snapshots_omitted' => 0,
                'infrastructure_error' => $e->getMessage()];
        } catch (Throwable $e) {
            $this->engineIdentity = null;

            // The lane's engine could not be driven at all. Reported as a failed
            // run naming the runtime, never as a clean one.
            return [
                'ok' => false,
                'errors' => [LaneRuntime::current()->name.' engine: '.$e->getMessage()],
                'warnings' => [],
                'paused' => false,
                'paused_detail' => null,
                'outputs' => [],
                'unsupported' => [],
                'snapshots' => [],
                'snapshots_omitted' => 0,
            ];
        }
    }

    /**
     * Put the scenario's payload on every ENTRY NODE.
     *
     * `initialInputs` is keyed by node id, and the lab cannot know what the
     * agent named its trigger -- so the entry nodes are computed from the graph
     * (no incoming edges) and each is seeded.
     *
     * **`RunOptions(props:)` was the first attempt and it is refused here.**
     * Props are validated against the workflow's DECLARED inputs, and an
     * agent-built graph declares none, so every scenario failed with
     * `Unknown workflow input "id" — this workflow declares no inputs`. That
     * would have been a real constraint on the agent (declare inputs or fail)
     * smuggled in as a lab convenience -- the harness quietly changing what it
     * was testing.
     *
     * Seeding entry nodes asks nothing of the agent and tests the same graph.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string, array<string,mixed>>
     */
    public static function seedEntryNodes(FlowGraph $graph, array $payload): array
    {
        if ($payload === []) {
            return [];
        }

        $hasIncoming = [];
        foreach ($graph->edges as $edge) {
            $hasIncoming[$edge->target] = true;
        }

        $seeded = [];
        foreach ($graph->nodes as $node) {
            if (! isset($hasIncoming[$node->id])) {
                $seeded[$node->id] = $payload;
            }
        }

        return $seeded;
    }

    /** @return list<string> */
    private function kindsIn(FlowGraph $graph): array
    {
        $kinds = [];

        foreach ($graph->nodes as $node) {
            $kind = $node->kind();
            if ($kind !== null) {
                $kinds[] = KindId::bare($kind);
            }
        }

        $kinds = array_values(array_unique($kinds));
        sort($kinds);

        return $kinds;
    }

    /** The last `export_workflow` result in the transcript, decoded. */
    /**
     * Pull a JSON object out of text that may be fenced or prefaced.
     *
     * Deliberately conservative: the FIRST `{` to the LAST `}`. A model that
     * wrapped its answer in prose is common; one that emitted two objects is
     * not, and guessing between them would be worse than failing.
     */
    private function extractJson(string $text): string
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');

        if ($start === false || $end === false || $end < $start) {
            return $text;
        }

        return substr($text, $start, $end - $start + 1);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '(unencodable)';
    }
}
