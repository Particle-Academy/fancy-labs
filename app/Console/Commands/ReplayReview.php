<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\ArtifactRenderer;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\Docs\DocTools;
use App\Lab\Docs\TokenCost;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Console\Command;
use ReflectionClass;

/**
 * Re-judge a STORED artifact with the current evidence reader.
 *
 * Built to answer one question honestly: when the evidence reader changes, does
 * a verdict change because of the READER, or because a new agent run produced a
 * different document? Re-running the brief would conflate the two — the agent is
 * the largest source of variance in the lab. Replaying the review against the
 * same bytes isolates the reader.
 *
 * It calls the runner's own `review()` through reflection rather than a copy of
 * its prompt, because a copied prompt is a second definition of what the
 * reviewer is asked, and the two would drift.
 *
 * Only the semantic review runs: no build, no render, no rubric. With `--test`
 * the brief, expectation and kind come from the stored test, so a lane's own
 * document is re-judged against exactly what the lane was judged against. The
 * verdict is printed, never written back to the lane: a replay is a measurement
 * of the reader, not a new result for the run.
 */
final class ReplayReview extends Command
{
    protected $signature = 'docs:replay-review {path : a document the lab wrote (.pptx, .docx or .xlsx)}
        {--test= : a lab_tests id; brief, expectation and kind are read from it}
        {--kind= : deck, document or workbook (default: the test\'s kind, else deck)}
        {--brief= : the brief text, when no --test is given}
        {--semantic= : the pre-set semantic expectation, when no --test is given}';

    protected $description = 'Re-run ONLY the semantic reviewer on a stored artifact, using the current evidence reader';

    public function handle(): int
    {
        $path = (string) $this->argument('path');
        if (! is_file($path)) {
            $this->error("No such file: {$path}");

            return self::FAILURE;
        }

        $test = $this->option('test') !== null
            ? LabTest::fromRow(app(LabTests::class)->find((int) $this->option('test')))
            : null;
        $kind = (string) ($this->option('kind') ?: $test?->kind ?: DocTools::KIND_DECK);

        $test ??= new LabTest(
            testId: 0,
            id: 'replay',
            slug: null,
            lab: 'documents',
            title: 'Replayed review',
            brief: (string) $this->option('brief'),
            structural: '',
            semantic: (string) $this->option('semantic'),
            kind: $kind,
            mustUseKinds: [],
            expectsPause: false,
            input: [],
            referenceGraph: null,
            referenceIds: [],
            digest: '',
            status: 'replay',
        );

        // A workbook is recalculated first, as a lane does, so its formulas carry
        // results. Rendered into a temp directory: a replay leaves the stored
        // run exactly as it was.
        $computed = [];
        if ($kind === DocTools::KIND_WORKBOOK) {
            $rendering = ArtifactRenderer::fromConfig()->render($path, sys_get_temp_dir().DIRECTORY_SEPARATOR.'flabs-replay-'.bin2hex(random_bytes(4)));
            $computed = $rendering->sheets;
            $this->line('RECALCULATED: '.($rendering->ok ? 'yes' : 'no ('.$rendering->failure.')'));
        }

        $evidence = ArtifactEvidence::from($kind, Artifacts::partsOf($path), $computed);

        $runner = new DocLabRunner(new Artifacts(dirname($path)));
        $reflection = new ReflectionClass($runner);

        // A FRESH scope, for the reason DocLabRunner documents at length: a
        // reused scope replays every earlier review into this one.
        $reflection->getProperty('runId')->setValue($runner, bin2hex(random_bytes(6)));

        $verdict = $reflection->getMethod('review')->invoke($runner, $test, $evidence);

        /** @var array<string, mixed> $usage */
        $usage = $reflection->getProperty('reviewUsage')->getValue($runner);
        $model = (string) (config('lab.reviewer_model') ?: config('prism-harness.agent.model') ?: '');
        $cost = $usage === [] || $model === '' ? null : TokenCost::of($model, $usage);

        $this->line('OUTCOME: '.$verdict->outcome->value);
        $this->line('REVIEWER: '.($model === '' ? 'unknown' : $model));
        $this->line('USAGE: '.json_encode($usage));
        $this->line('COST: '.($cost === null ? 'unknown' : '$'.number_format($cost, 4)));
        $this->line('');
        $this->line(wordwrap($verdict->reasoning, 110));

        return self::SUCCESS;
    }
}
