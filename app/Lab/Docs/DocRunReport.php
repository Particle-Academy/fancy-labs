<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use DateTimeInterface;

/**
 * One document run, with the two verdicts kept apart.
 *
 * Mirrors `RunReport` rather than reusing it: that one is the flow
 * lab's report and carries `kindsUsed`, which is a fact about node kinds and
 * means nothing here. Widening it to serve both would put a nullable field on
 * every flow report to describe a document, and a shared type whose halves are
 * each irrelevant to the other reads as one concept when it is two.
 */
final readonly class DocRunReport
{
    /**
     * @param  list<string>  $observations  what was found in the artifact
     */
    public function __construct(
        public LabTest $test,
        public Verdict $structural,
        public Verdict $semantic,
        public array $observations,
        public bool $readAsPlain,
        public ?string $artifactPath,
        /**
         * The run directory the artifact lives in.
         *
         * Carried because the DOWNLOAD is a different HTTP request from the run,
         * and `Artifacts` is scoped per request — so a route that rebuilt one to
         * find the file looked in a brand-new empty directory and 404'd. The
         * filename alone is not an address.
         */
        public ?string $artifactRun,
        /**
         * The document READ BACK with our own reader, for the page to render.
         *
         * This is the half of the ecosystem the lab could not otherwise reach.
         * A writer is only half a pair, and nothing here touched a reader — so a
         * reader could be entirely broken and every brief would still report
         * clean. Sending the read-back schema means the viewer on the page
         * renders what our reader RECOVERED, not what the agent submitted.
         *
         * Null when the read failed, which is itself the finding: a document our
         * own reader cannot open is a broken pair however well it scored.
         *
         * @var array<string,mixed>|null
         */
        public ?array $readBack,
        /** Why the read failed, when it did. */
        public ?string $readBackError,
        public string $transcript,
        public DateTimeInterface $filedAt,
        /**
         * The exception the BUILD threw, when it threw: the lab broke before
         * it could judge anything. A lane settles that as failed-with-an-error
         * and reports it as a [0L], rather than as a verdict about the writer.
         */
        public ?\Throwable $labError = null,
        /**
         * The professional verdict (RubricReview): score, dimensions, gates,
         * defects, and what the build and the review cost. Null when no
         * document was produced.
         *
         * @var array<string, mixed>|null
         */
        public ?array $rubric = null,
    ) {}

    /**
     * A run is clean only when BOTH verdicts pass.
     *
     * `unknown` is not a pass. A semantic verdict the lab could not reach — a
     * run that produced no document to judge, a reviewer that could not be
     * called — is an open question, and counting open questions as successes is
     * how a harness starts reporting green for runs nobody judged.
     */
    public function isClean(): bool
    {
        return $this->structural->passed() && $this->semantic->passed();
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'test' => $this->test->id,
            'title' => $this->test->title,
            'kind' => $this->test->kind,
            'package' => $this->test->package(),
            'structural' => [
                'outcome' => $this->structural->outcome->value,
                'reasoning' => $this->structural->reasoning,
                'evidence' => $this->structural->evidence,
            ],
            'semantic' => [
                'outcome' => $this->semantic->outcome->value,
                'reasoning' => $this->semantic->reasoning,
                'evidence' => $this->semantic->evidence,
            ],
            'observations' => $this->observations,
            'read_as_plain' => $this->readAsPlain,
            'rubric' => $this->rubric,
            // The path, not the bytes. A red verdict is an opinion; the file is
            // evidence, and being able to open it is most of what makes a
            // finding actionable.
            'artifact' => $this->artifactPath === null ? null : basename($this->artifactPath),
            'artifact_run' => $this->artifactRun,
            'read_back' => $this->readBack,
            'read_back_error' => $this->readBackError,
            'clean' => $this->isClean(),
            'filed_at' => $this->filedAt->format(DATE_ATOM),
        ];
    }
}
