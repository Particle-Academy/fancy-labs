<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use App\Lab\Feedback\LabBuildError;
use App\Lab\Lanes\LaneRuntime;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Outcome;
use App\Lab\ProviderFinish;
use App\Lab\RunLog;
use App\Lab\Spend\StreamTiming;
use App\Lab\Tests\LabTest;
use App\Lab\ToolCallArguments;
use App\Lab\Verdict;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Facades\PrismHarness;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Usage;
use Throwable;

/**
 * Runs one {@see LabTest}: the agent writes, the lab reads the bytes.
 *
 * ## The order is the whole design
 *
 * 1. Both expectations already exist — they are fields on the scenario, written
 *    when it was authored.
 * 2. The agent builds, holding one writer and the schema for it, and nothing
 *    else.
 * 3. The artifact is checked STRUCTURALLY by machine: does it open, are the
 *    parts there, does every relationship resolve.
 * 4. Observations are read from the ARTIFACT.
 * 5. The behaviour is judged SEMANTICALLY against the pre-set expectation, from
 *    those observations.
 * 6. Both verdicts are reported separately.
 *
 * ## The reviewer never sees the schema, or the build
 *
 * It is given the brief, the pre-set expectation and observations taken from
 * the bytes — deliberately not the document schema the agent submitted, and not
 * the build transcript.
 *
 * Both omissions are load-bearing and for different reasons. Withholding the
 * transcript stops the reviewer evaluating an argument instead of an outcome; a
 * fluent wrong explanation beats a terse right one every time. Withholding the
 * schema is the sharper one: a schema that reads rich and a document that
 * renders plain are indistinguishable to anything that stops before the writer,
 * and this estate has shipped that exact defect twice — a workbook writer that
 * discarded an entire table, and a deck writer that ignored the fonts it was
 * given. A reviewer reading the request would have passed both.
 *
 * ## What the lab refuses to do
 *
 * It does not retry a failed build and report the retry. A harness that quietly
 * takes the best of three runs is measuring its own persistence.
 */
final class DocLabRunner
{
    /** Unique per run, so no two trials share a conversation. */
    private string $runId = '';

    /**
     * Where progress is streamed, when the caller is watching.
     *
     * Optional on purpose: the artisan command and the offline tests run
     * without one, and a runner that REQUIRED a log would make the cheapest way
     * to exercise it the one that needs the most scaffolding.
     */
    private ?RunLog $log = null;

    /** A human's steer, kept apart from the brief so the log can show both. */
    private string $guidance = '';

    /** The build's tokens, summed over every step of the stream. @var array<string, mixed> */
    private array $buildUsage = [];

    private string $buildModel = '';

    /** The semantic review's tokens, so a replay (`docs:replay-review`) can say what it cost. @var array<string, mixed> */
    private array $reviewUsage = [];

    /** The lane and run this runner books its spend under; null outside a lane (replays). */
    private ?int $laneId = null;

    private ?int $labRunId = null;

    public function __construct(
        private readonly Artifacts $artifacts,
        private readonly StructuralCheck $structural = new StructuralCheck,
        private readonly SpendLedger $ledger = new SpendLedger,
    ) {}

    /**
     * Book every paid call under this lane (`documents-run:<run>`, `lane-<id>`).
     *
     * Document runs used to book nothing: their cost was only readable from the
     * build and review cost in a lane's activity, so they were invisible to the
     * spend tracker and no budget could refuse them.
     */
    public function forLane(int $laneId, int $runId): self
    {
        $this->laneId = $laneId;
        $this->labRunId = $runId;

        return $this;
    }

    private function spendSession(LabTest $test): string
    {
        return $this->labRunId !== null ? 'documents-run:'.$this->labRunId : "docs-lab:{$test->id}:{$this->runId}";
    }

    private function spendSubject(LabTest $test): string
    {
        return $this->laneId !== null ? 'lane-'.$this->laneId : 'test-'.$test->id;
    }

    /** Refuse a paid call BEFORE it runs when it would take a session or a lab budget past its cap. */
    private function assertRoom(LabTest $test, string $purpose, string $model, float $estimateUsd): void
    {
        StreamTiming::reservationTtlSeconds();
        $this->ledger->assertRoomFor($this->spendSession($test), $estimateUsd, ['purpose' => $purpose, 'model' => $model, 'subject' => $this->spendSubject($test)]);
    }

    /** @param array<string, mixed> $usage */
    private function book(LabTest $test, string $purpose, string $model, array $usage, float $reservedUsd, bool $estimated = false): void
    {
        if (($usage === [] && ! $estimated) || $model === '') {
            return;
        }
        try {
            if ($estimated) {
                $observed = $usage === [] ? null : TokenCost::of($model, $usage);
                $this->ledger->recordCost($this->spendSession($test), $purpose, $model, max($reservedUsd, $observed ?? 0),
                    [...$usage, 'cost_estimated' => true, 'usage_known' => false, 'settlement' => 'interrupted_stream_reserved_maximum', 'observed_usage_cost_usd' => $observed],
                    $this->spendSubject($test), $reservedUsd);
            } else {
                $this->ledger->record($this->spendSession($test), $purpose, $model, $usage, $this->spendSubject($test), $reservedUsd);
            }
        } catch (Throwable $e) {
            // The call has happened; a booking that fails is a lab defect to
            // report, never a reason to throw the document away.
            report($e);
        }
    }

    /**
     * The model that builds, when a lane names one. Null uses the harness's
     * configured model. The REVIEWER is never changed by this: every lane is
     * judged by the same reviewer, which is what makes lanes comparable.
     */
    private ?string $model = null;

    /**
     * The CONTROL: judge a hand-authored reference document instead of a build.
     *
     * When a documents lane goes red the first question is whether the agent
     * failed or the lab is broken, and this answers it through the same writer,
     * reader and checker a build goes through -- on the lane's runtime, so a
     * control on the node lane tests the node writer too. No model is called.
     *
     * - `premium` must pass structurally AND read as carrying presentation: it
     *   proves the checker CAN say yes.
     * - `plain` must open cleanly AND read as carrying none: it proves the
     *   checker can say no.
     *
     * Each is a verdict in the report's own two slots, so a control lane reads
     * like any other lane: clean means the lab is working.
     */
    public function control(LabTest $test, string $which, DateTimeInterface $now, ?RunLog $log = null): DocRunReport
    {
        $kind = (string) $test->kind;
        $plain = $which === 'plain';
        $schema = $plain ? ReferenceDocuments::plain($kind) : ReferenceDocuments::premium($kind);
        $runtime = RuntimeExecutors::documents(LaneRuntime::current()->name);

        $path = $this->artifacts->pathFor($kind.'-'.($plain ? 'plain' : 'premium'), DocTools::extensionFor($kind));

        try {
            $runtime->write($kind, $schema, $path);
        } catch (Throwable $e) {
            return new DocRunReport(
                test: $test,
                structural: Verdict::fail("The {$which} reference did not write: ".$e->getMessage(), [$e::class]),
                semantic: Verdict::unknown('No document was produced, so there was nothing to judge.'),
                observations: [],
                readAsPlain: false,
                artifactPath: null,
                artifactRun: null,
                readBack: null,
                readBackError: null,
                transcript: "(control: the {$which} reference -- no agent involved)",
                filedAt: $now,
            );
        }

        $log?->append('wrote', ['file' => basename($path), 'bytes' => @filesize($path) ?: 0]);

        $parts = Artifacts::partsOf($path);
        $structural = $this->structural->judge($kind, $parts);
        $evidence = ArtifactEvidence::from($kind, $parts);

        $readBack = null;
        $readBackError = null;
        try {
            $readBack = $runtime->read($kind, $path);
        } catch (Throwable $e) {
            $readBackError = $e->getMessage();
        }

        // A plain document is EXPECTED to miss the presentation bar. For it the
        // structural question is only whether the file opens and reads back.
        if ($plain && $readBackError === null && $readBack !== null) {
            $structural = Verdict::pass(
                'The plain reference opens and reads back. It is expected to miss the presentation bar.',
                [$structural->reasoning],
            );
        }

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning]);

        // What the control is FOR, as its semantic verdict.
        $semantic = $plain
            ? ($evidence->isPlain()
                ? Verdict::pass('The plain reference reads as carrying no presentation, so the checker can say no.')
                : Verdict::fail('The plain reference was NOT read as plain: the checker cannot tell an unstyled document from a designed one.', $evidence->forReview()))
            : ($evidence->isPlain()
                ? Verdict::fail('The premium reference was read as plain: the checker cannot see presentation that is there.', $evidence->forReview())
                : Verdict::pass('The premium reference reads as carrying presentation, so the checker can say yes.'));

        $log?->append('semantic', ['outcome' => $semantic->outcome->value, 'reasoning' => $semantic->reasoning]);

        return new DocRunReport(
            test: $test,
            structural: $structural,
            semantic: $semantic,
            observations: $evidence->forReview(),
            readAsPlain: $evidence->isPlain(),
            artifactPath: $path,
            artifactRun: basename($this->artifacts->directory()),
            readBack: $readBack,
            readBackError: $readBackError,
            transcript: "(control: the {$which} reference -- no agent involved)",
            filedAt: $now,
        );
    }

    public function run(LabTest $test, DateTimeInterface $now, ?RunLog $log = null, string $guidance = '', ?string $model = null): DocRunReport
    {
        $this->model = $model;
        $this->buildUsage = [];
        $this->buildModel = '';

        // One trial, one conversation.
        //
        // A harness session is addressed by participant AND scope, and the same
        // address resolves the same durable thread — which is exactly right for
        // an assistant and exactly wrong for a lab. Scoped by scenario id, every
        // run replayed every previous run: the workbook thread reached **3,580
        // messages**, so the agent was being handed thousands of turns of its
        // own earlier attempts and the reviewer's criticism of them before it
        // saw the brief.
        //
        // The verdicts drifted accordingly, and the drift read as a finding
        // about holy-sheet. Four runs on fresh scopes used typed columns and
        // frozen panes 4/4; the contaminated ones used neither.
        //
        // A run id in the scope makes each trial independent, which is what
        // "the lab does not retry and report the retry" is supposed to mean.
        $this->runId = bin2hex(random_bytes(6));
        $this->log = $log;
        $this->guidance = $guidance;

        $transcript = '';

        try {
            $transcript = $this->build($test);
        } catch (Throwable $e) {
            return new DocRunReport(
                test: $test,
                structural: new Verdict(
                    Outcome::Fail,
                    'The build did not complete: '.$e->getMessage(),
                    [$e::class],
                ),
                // NOT a semantic failure. Nothing was produced, so there is no
                // behaviour to judge — and recording "semantics wrong" for a
                // document that was never written sends a reader to debug the
                // agent's taste when the problem was that it never got to
                // finish.
                semantic: new Verdict(Outcome::Unknown, 'No document was produced, so there was nothing to judge.'),
                observations: [],
                readAsPlain: false,
                artifactPath: null,
                artifactRun: null,
                readBack: null,
                readBackError: null,
                transcript: $transcript,
                filedAt: $now,
                labError: $e,
            );
        }

        $this->log?->append('built', ['transcript' => mb_substr($transcript, 0, 2000)]);

        $written = $this->artifacts->latest();

        if ($written === null) {
            return new DocRunReport(
                test: $test,
                structural: new Verdict(
                    Outcome::Fail,
                    'The agent finished without ever calling the writer, so no document exists.',
                    ['no artifact was written'],
                ),
                semantic: new Verdict(Outcome::Unknown, 'No document was produced, so there was nothing to judge.'),
                observations: [],
                readAsPlain: false,
                artifactPath: null,
                artifactRun: null,
                readBack: null,
                readBackError: null,
                transcript: $transcript,
                filedAt: $now,
            );
        }

        $this->log?->append('wrote', [
            'file' => basename($written['path']),
            'bytes' => @filesize($written['path']) ?: 0,
        ]);

        $parts = Artifacts::partsOf($written['path']);
        $structural = $this->structural->judge($test->kind, $parts);

        $this->log?->append('structural', [
            'outcome' => $structural->outcome->value,
            'reasoning' => $structural->reasoning,
        ]);

        // Read it back with OUR OWN reader, so the page renders what the kit
        // recovered rather than what the agent submitted. A writer is half a
        // pair; until now nothing in the lab touched the other half, so a broken
        // reader was invisible to every brief.
        $readBack = null;
        $readBackError = null;

        try {
            // Read back by the SAME runtime that wrote it. A Node lane's document
            // read back by PHP would test a cross-read, which is a different
            // question; each lane answers for its own writer-and-reader pair.
            $readBack = RuntimeExecutors::documents(LaneRuntime::current()->name)->read($test->kind, $written['path']);
        } catch (Throwable $e) {
            $readBackError = $e->getMessage();
        }
        // Rendered BEFORE the evidence is read, once, for both reviewers: a
        // workbook's formulas carry no cached results (holy-sheet writes none),
        // so the recalculated values are what lets the semantic reviewer check a
        // total at all. A failed render leaves them "(not computed)", said as such.
        $rendering = $this->render($written['path']);
        $evidence = ArtifactEvidence::from($test->kind, $parts, $rendering->sheets);

        $this->log?->append('evidence', ['observations' => $evidence->forReview()]);

        $semantic = $this->review($test, $evidence);

        $this->log?->append('semantic', [
            'outcome' => $semantic->outcome->value,
            'reasoning' => $semantic->reasoning,
        ]);

        $rubric = $this->rubric($test, $evidence, $written['path'], $rendering);

        return new DocRunReport(
            test: $test,
            structural: $structural,
            semantic: $semantic,
            observations: $evidence->forReview(),
            readAsPlain: $evidence->isPlain(),
            rubric: $rubric,
            artifactPath: $written['path'],
            artifactRun: basename($this->artifacts->directory()),
            readBack: $readBack,
            readBackError: $readBackError,
            transcript: $transcript,
            filedAt: $now,
        );
    }

    /**
     * The agent's turn, through the harness.
     *
     * The mode carries the authority: `docs_workbook` holds the workbook writer
     * and the workbook schema, and nothing else. That is why a spreadsheet
     * brief cannot be answered with a slide deck — not because the prompt asks
     * nicely, but because the tool is not there.
     */
    private function build(LabTest $test): string
    {
        $session = PrismHarness::session($this->participant(), "docs-lab:{$test->id}:{$this->runId}");
        $session->usingMode($test->mode());

        if ($this->model !== null) {
            $session->usingModel($this->model);
        }
        // The model the build actually runs on: the lane's, or the harness default.
        $this->buildModel = (string) ($session->model() ?? config('prism-harness.agent.model') ?? '');

        // Guidance is appended as a LABELLED instruction rather than folded
        // into the brief, so the transcript always shows which words were the
        // agreed expectation and which were a person's steer on the day.
        $prompt = $this->guidance === ''
            ? $test->brief
            : $test->brief."\n\nADDITIONAL INSTRUCTION FROM THE OPERATOR (not part of the agreed brief):\n".$this->guidance;

        // STREAMED, and every tool call narrated as it happens — the same
        // entries the flow lab's watched build writes. It used to `send()` and
        // log nothing between "brief handed over" and "built", so a person
        // watching a two-minute document build saw no sign of the agent at all.
        $text = '';
        $transcript = [];

        // The build is a stream whose cost is only known afterwards: it is held
        // to the model's per-document ceiling before it starts, and booked at
        // actual complete usage on success. Interrupted usage is incomplete,
        // so failure consumes at least that admitted maximum, marked estimated.
        $estimate = SpendLedger::ceilingFor($this->buildModel) ?? (float) config('spend.document_build_estimate_usd', 1.50);
        $this->assertRoom($test, 'doc_build', $this->buildModel, $estimate);

        $completed = false;
        try {
            $this->stream($session, $prompt, $text, $transcript);
            $completed = true;
        } finally {
            $this->book($test, 'doc_build', $this->buildModel, $this->buildUsage, $estimate, estimated: ! $completed);
        }

        if (trim($text) !== '') {
            $this->log?->append('thought', ['text' => trim($text)]);
            $transcript[] = trim($text);
        }

        return implode("\n\n", $transcript);
    }

    /** @param list<string> $transcript */
    private function stream(mixed $session, string $prompt, string &$text, array &$transcript): void
    {
        $finish = FinishReason::Unknown;
        $failure = null;
        $stopReason = null;
        foreach (app(AgentRuntime::class)->stream($session, $prompt) as $event) {
            if ($event instanceof ToolCallEvent) {
                // A malformed call is recorded as such, not read: since prism
                // 0.152.0 reading it throws, which ended the whole build.
                $this->log?->append('tool_call', ToolCallArguments::logEntry($event->toolCall));
            } elseif ($event instanceof ToolResultEvent) {
                $result = is_string($event->toolResult->result)
                    ? $event->toolResult->result
                    : (string) json_encode($event->toolResult->result);
                $this->log?->append('tool_result', [
                    'tool' => $event->toolResult->toolName,
                    'result' => substr($result, 0, 1200),
                    'truncated' => strlen($result) > 1200,
                ]);
            } elseif ($event instanceof TextDeltaEvent) {
                $text .= $event->delta;
            } elseif ($event instanceof ErrorEvent) {
                // The provider ended the build. Not "no document was written":
                // the lab never got to run. See LabBuildError.
                $this->log?->append('error', ['message' => $event->message]);

                $failure ??= LabBuildError::fromStream($event->errorType, $event->message);
            } elseif ($event instanceof StreamEndEvent) {
                $finish = $event->usage === null && ProviderFinish::canJudge($event->finishReason)
                    ? FinishReason::Unknown : $event->finishReason;
                $stopReason = $event->additionalContent['stop_reason'] ?? null;
                // Pause can be an intermediate end while the runtime resumes
                // a server tool. All other bad endings remain sticky.
                if ($finish !== FinishReason::Pause) {
                    try {
                        LabBuildError::assertProviderFinished($finish, stopReason: is_string($stopReason) ? $stopReason : null);
                    } catch (LabBuildError $error) {
                        $failure ??= $error;
                    }
                }
            }
            if ($event instanceof StepFinishEvent && $event->usage instanceof Usage) {
                $this->buildUsage = self::addUsage($this->buildUsage, $event->usage->toArray());
            }
            if ($event instanceof StepFinishEvent && trim($text) !== '') {
                $this->log?->append('thought', ['text' => trim($text)]);
                $transcript[] = trim($text);
                $text = '';
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        LabBuildError::assertProviderFinished($finish, stopReason: is_string($stopReason) ? $stopReason : null);
    }

    /**
     * The professional verdict: render the document, look at it against the
     * rubric, and say what the build and the look cost.
     *
     * This is the score the document-builder work is measured by. It used to
     * exist only in a side command, so a lane -- the thing a person runs and
     * watches -- never showed it, and the two could not be compared.
     *
     * @return array<string, mixed>
     */
    private function rubric(LabTest $test, ArtifactEvidence $evidence, string $path, Rendering $rendering): array
    {
        $buildCost = $this->buildUsage === [] ? null : TokenCost::of($this->buildModel, $this->buildUsage);

        // RubricReview falls back to the harness default when no reviewer model is set.
        $reviewerModel = (string) (config('lab.reviewer_model') ?: config('prism-harness.agent.model') ?: '');
        $reviewEstimate = (float) config('spend.document_review_estimate_usd', 0.25);

        try {
            $this->assertRoom($test, 'doc_rubric', $reviewerModel, $reviewEstimate);
            $verdict = RubricReview::fromConfig()->review($test, $evidence, $rendering, $path, "docs-lab-rubric:{$test->id}:{$this->runId}");
        } catch (Throwable $e) {
            $verdict = RubricVerdict::notJudged('The rubric review could not run: '.$e->getMessage());
        }
        $this->book($test, 'doc_rubric', $reviewerModel, $verdict->usage, $reviewEstimate);

        $reviewCost = $verdict->usage === [] || $reviewerModel === '' ? null : TokenCost::of($reviewerModel, $verdict->usage);
        $score = $verdict->score();
        $dimensions = $verdict->dimensions;
        $out = $verdict->toArray() + [
            'score' => $score,
            // The bar the work is held to: overall >= 85 with visual design and
            // audience fit each >= 80.
            'professional' => $score !== null && $score >= 85
                && ($dimensions['visual_design'] ?? 0) >= 80
                && ($dimensions['audience_fit'] ?? 0) >= 80,
            'build_model' => $this->buildModel,
            'build_usage' => $this->buildUsage,
            'build_cost' => $buildCost,
            'review_cost' => $reviewCost,
        ];

        $this->log?->append('rubric', [
            'score' => $score,
            'professional' => $out['professional'],
            'gates' => $verdict->gatesHit,
            'not_judged_because' => $verdict->notJudgedBecause,
            'build_cost' => $buildCost,
            'review_cost' => $reviewCost,
        ]);

        return $out;
    }

    /** Render once; a renderer that throws is a failed render, never a crash. */
    private function render(string $path): Rendering
    {
        try {
            $rendering = ArtifactRenderer::fromConfig()->render($path, dirname($path).DIRECTORY_SEPARATOR.'rendered');
        } catch (Throwable $e) {
            $rendering = Rendering::failed('The render could not run: '.$e->getMessage());
        }

        $this->log?->append('rendered', $rendering->ok
            ? ['pages' => $rendering->pages]
            : ['failure' => $rendering->failure]);

        return $rendering;
    }

    /**
     * Two usage arrays added field by field.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private static function addUsage(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            if (is_int($v) || is_float($v)) {
                $a[$k] = ($a[$k] ?? 0) + $v;
            } elseif (! array_key_exists($k, $a)) {
                $a[$k] = $v;
            }
        }

        return $a;
    }

    /**
     * The semantic verdict.
     *
     * Runs on its OWN session in the `reviewer` mode, which holds no tools at
     * all. It is deliberately not declared as a subagent of the builder: a
     * builder that can invoke its own reviewer is a builder that can argue with
     * the judge.
     */
    private function review(LabTest $test, ArtifactEvidence $evidence): Verdict
    {
        $prompt = <<<TXT
        A document was produced for this brief:

        {$test->brief}

        The expectation, written BEFORE the document existed:

        {$test->semantic}

        These observations were read from the FILE THAT WAS WRITTEN — not from
        the request that produced it:

        - {$this->bullets($evidence->forReview())}

        Did the document meet the expectation? Answer with a single line
        beginning PASS or FAIL, then one sentence of reasoning citing the
        observations you relied on. Judge only what the observations show; if
        they are insufficient to tell, say UNKNOWN and name what is missing.
        TXT;

        try {
            $session = PrismHarness::session($this->participant(), "docs-lab-review:{$test->id}:{$this->runId}");
            $session->usingMode('reviewer');
            // The judge is chosen, not inherited: without this the documents
            // reviewer ran on the harness default and FLABS_REVIEWER_MODEL changed
            // nothing here (the flow path already honoured it). Every lane is
            // still judged by the same model — this only makes it the one asked for.
            $reviewerModel = config('lab.reviewer_model');
            if (is_string($reviewerModel) && $reviewerModel !== '') {
                $session->usingModel($reviewerModel);
            }
            $bookedModel = (string) ($session->model() ?? config('prism-harness.agent.model') ?? '');
            $reviewEstimate = (float) config('spend.document_review_estimate_usd', 0.25);
            $this->assertRoom($test, 'doc_semantic', $bookedModel, $reviewEstimate);

            $response = app(AgentRuntime::class)->send($session, $prompt);
            $answer = trim($response->text());
            $this->reviewUsage = $response->response->usage->toArray();
            $this->book($test, 'doc_semantic', $bookedModel, $this->reviewUsage, $reviewEstimate);
        } catch (Throwable $e) {
            // A reviewer that could not be reached is an OPEN QUESTION, never a
            // failure. Recording an unreachable judge as "the document was bad"
            // is how a lab starts reporting defects it never observed.
            return new Verdict(
                Outcome::Unknown,
                'The reviewer could not be reached: '.$e->getMessage(),
                $evidence->observations,
            );
        }

        $outcome = match (true) {
            str_starts_with(strtoupper($answer), 'PASS') => Outcome::Pass,
            str_starts_with(strtoupper($answer), 'FAIL') => Outcome::Fail,
            default => Outcome::Unknown,
        };

        return new Verdict($outcome, $answer === '' ? 'The reviewer returned nothing.' : $answer, $evidence->observations);
    }

    /** @param list<string> $lines */
    private function bullets(array $lines): string
    {
        return implode("\n        - ", $lines);
    }

    /**
     * Who the harness session belongs to.
     *
     * A lab run has no logged-in user, and a harness session is addressed by
     * participant, so the lab owns one. It is a real row rather than a null
     * object because the durable half of a session is a database record keyed by
     * participant — a synthetic id that no row backs would write state nothing
     * can ever read back.
     */
    private function participant(): Model
    {
        return User::firstOrCreate(
            ['email' => 'lab@flabs.local'],
            ['name' => 'flabs lab runner', 'password' => bcrypt(bin2hex(random_bytes(16)))],
        );
    }
}
