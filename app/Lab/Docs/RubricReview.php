<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use App\Lab\Tests\LabTest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Facades\PrismHarness;
use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\EnumSchema;
use Prism\Prism\Schema\NumberSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Media\Document;
use Throwable;

/**
 * Scores a document by LOOKING at it (document-builder plan 1.4).
 *
 * The reviewer gets what a demanding human reviewer would: the brief, the
 * expectation written before the work existed, facts read from the file, the
 * computed values of a workbook — and the rendered PDF itself. It never sees how
 * the document was built: judge the outcome, not the argument.
 *
 * What code can establish, code establishes: a file that is not a document trips
 * the `corrupt` gate here, before any model is asked; a render that could not run
 * leaves the review UNJUDGED rather than scoring a document nobody saw.
 */
final class RubricReview
{
    public function __construct(
        private readonly ?string $model = null,
    ) {}

    public static function fromConfig(): self
    {
        $model = config('lab.reviewer_model');

        return new self(is_string($model) && $model !== '' ? $model : null);
    }

    public function review(LabTest $test, ArtifactEvidence $evidence, Rendering $rendering, string $artifactPath, string $scope): RubricVerdict
    {
        if (! ArtifactRenderer::isOoxmlPackage($artifactPath)) {
            return RubricVerdict::judged([], ['corrupt'], [[
                'location' => 'file',
                'dimension' => 'correctness',
                'severity' => 'gate',
                'description' => 'The artifact is not an Office Open XML package; there is no document to review.',
            ]], 'Corrupt: not a document.');
        }
        if (! $rendering->ok) {
            return RubricVerdict::notJudged('The document could not be rendered, so it could not be looked at: '.$rendering->failure);
        }

        try {
            $session = PrismHarness::session($this->participant(), $scope);
            $session->usingMode('rubric_reviewer');
            if ($this->model !== null) {
                $session->usingModel($this->model);
            }

            $response = app(AgentRuntime::class)->sendStructured(
                $session,
                $this->prompt($test, $evidence, $rendering),
                self::schema(),
                additionalContent: [Document::fromRawContent((string) file_get_contents((string) $rendering->pdfPath), 'application/pdf', 'rendered-document.pdf')],
            );

            $doc = $response->structured();
            $usage = $response->response->usage->toArray();
        } catch (Throwable $e) {
            return RubricVerdict::notJudged('The reviewer could not be reached or answered outside the schema: '.$e->getMessage());
        }

        $gates = [];
        foreach ((array) ($doc['gates'] ?? []) as $gate => $hit) {
            if ($hit === true) {
                $gates[] = (string) $gate;
            }
        }

        return RubricVerdict::judged(
            (array) ($doc['scores'] ?? []),
            $gates,
            array_values(array_filter((array) ($doc['defects'] ?? []), 'is_array')),
            (string) ($doc['summary'] ?? ''),
            $usage,
        );
    }

    private function prompt(LabTest $test, ArtifactEvidence $evidence, Rendering $rendering): string
    {
        $observations = implode("\n- ", $evidence->forReview());
        $computed = $this->computedValues($rendering);

        return <<<TXT
        KIND: {$test->kind}. The attached PDF is the document as rendered ({$rendering->pages} page(s)).

        BRIEF (what was asked for):
        {$test->brief}

        EXPECTATION (written before the document existed):
        {$test->semantic}

        FACTS READ FROM THE FILE:
        - {$observations}
        {$computed}
        Score the document against the rubric. Look at every page.
        TXT;
    }

    /** A workbook's computed values, compactly, so calculations can be checked. */
    private function computedValues(Rendering $rendering): string
    {
        if ($rendering->sheets === []) {
            return '';
        }

        $out = "\nCOMPUTED VALUES (after recalculation; percentages as displayed):\n";
        foreach ($rendering->sheets as $name => $rows) {
            $out .= "Sheet \"{$name}\":\n";
            foreach (array_slice($rows, 0, 60) as $i => $row) {
                $cells = array_filter($row, static fn (string $v): bool => $v !== '');
                if ($cells !== []) {
                    $out .= '  row '.($i + 1).': '.implode(' | ', $row)."\n";
                }
            }
            if (count($rows) > 60) {
                $out .= '  ('.(count($rows) - 60)." more rows not shown)\n";
            }
        }

        return $out;
    }

    public static function schema(): ObjectSchema
    {
        $score = static fn (string $name, string $what): NumberSchema => new NumberSchema($name, $what.' 0-100.');

        return new ObjectSchema('rubric_review', 'A scored review of one rendered document.', [
            new ObjectSchema('scores', 'One score per dimension.', [
                $score('correctness', 'Content complete and accurate; numbers right; nothing required missing.'),
                $score('visual_design', 'Hierarchy, spacing, alignment, consistency, colour and type: does it look professionally designed?'),
                $score('editability', 'Built from real structure a person can edit: styles, formulas, tables, lists, editable text — not flattened.'),
                $score('audience_fit', 'Right density, tone and emphasis for the stated audience and purpose.'),
                $score('accessibility', 'Contrast, readable sizes, logical order, meaningful headings and labels.'),
            ], ['correctness', 'visual_design', 'editability', 'audience_fit', 'accessibility']),
            new ObjectSchema('gates', 'Hard failures. True only when clearly present.', [
                new BooleanSchema('missing_required_content', 'Required content from the brief is absent.'),
                new BooleanSchema('wrong_calculation', 'A total, formula result or stated figure is materially wrong.'),
                new BooleanSchema('broken_required_feature', 'A feature the brief requires is broken or faked.'),
                new BooleanSchema('clipped_or_unreadable', 'Content is cut off, overlapping, off the page, or unreadable.'),
            ], ['missing_required_content', 'wrong_calculation', 'broken_required_feature', 'clipped_or_unreadable']),
            new ArraySchema('defects', 'Specific defects, most severe first. Empty if none.', new ObjectSchema('defect', 'One defect.', [
                new StringSchema('location', 'Page/slide/sheet and element, e.g. "slide 3, title" or "Budget!B12".'),
                new EnumSchema('dimension', 'The dimension it costs.', array_keys(RubricVerdict::WEIGHTS)),
                new EnumSchema('severity', 'minor, major, or gate.', ['minor', 'major', 'gate']),
                new StringSchema('description', 'What is wrong and why it matters, in one sentence.'),
            ], ['location', 'dimension', 'severity', 'description'])),
            new StringSchema('summary', 'One or two sentences: the verdict a demanding reviewer would give.'),
        ], ['scores', 'gates', 'defects', 'summary']);
    }

    /** The lab's own participant -- the same row DocLabRunner uses. */
    private function participant(): Model
    {
        return User::firstOrCreate(
            ['email' => 'lab@flabs.local'],
            ['name' => 'flabs lab runner', 'password' => bcrypt(bin2hex(random_bytes(16)))],
        );
    }
}
