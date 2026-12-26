<?php

declare(strict_types=1);

namespace App\Lab\Tests;

use App\Lab\Docs\DocTools;
use App\Lab\Overseer\ReferenceImages;

/**
 * A test, ready to run: its brief and both expectations, as the runners read them.
 *
 * ## There is one of these, for every test
 *
 * flabs used to have three: a hardcoded flow `Scenario`, a hardcoded documents
 * `DocScenario`, and `lab_tests` rows for everything a person or the Overseer
 * wrote. The built-ins ran with no gate, no digest and no lanes; the rows had no
 * input payload. A brief is the spec of a test, so there is now one store and
 * this one shape -- the built-ins are rows like any other (`author = builtin`).
 *
 * ## What the runners read
 *
 * `id` is the test's KEY (`test-12`), which is what a run log, a report and a
 * coverage record have always named a test by. `brief` is what the builder is
 * given: the spec's words plus the descriptions of any reference images, read
 * when the run starts. The digest covers the image ids, never the description
 * text -- see `ReferenceImages::briefAddendum()`.
 */
final readonly class LabTest
{
    /**
     * @param  list<string>  $mustUseKinds
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>|null  $referenceGraph
     * @param  list<int>  $referenceIds
     */
    public function __construct(
        public int $testId,
        public string $id,
        public ?string $slug,
        public string $lab,
        public string $title,
        public string $brief,
        public string $structural,
        public string $semantic,
        public ?string $kind,
        public array $mustUseKinds,
        public bool $expectsPause,
        public array $input,
        public ?array $referenceGraph,
        public array $referenceIds,
        public string $digest,
        public string $status,
    ) {}

    /** @param array<string,mixed> $row a shaped `lab_tests` row, from `LabTests` */
    public static function fromRow(array $row): self
    {
        return new self(
            testId: (int) $row['id'],
            id: LabTests::key((int) $row['id']),
            slug: $row['slug'] ?? null,
            lab: (string) $row['lab'],
            title: (string) $row['title'],
            brief: (string) $row['brief'].ReferenceImages::briefAddendum($row['reference_ids']),
            structural: (string) $row['structural'],
            semantic: (string) $row['semantic'],
            kind: $row['kind'] === null ? null : (string) $row['kind'],
            mustUseKinds: array_values(array_map('strval', $row['must_use_kinds'])),
            expectsPause: (bool) $row['expects_pause'],
            input: $row['input'] ?? [],
            referenceGraph: $row['reference_graph'] ?? null,
            referenceIds: $row['reference_ids'],
            digest: (string) $row['digest'],
            status: (string) $row['status'],
        );
    }

    public function isDocuments(): bool
    {
        return $this->lab === TestSpec::LAB_DOCUMENTS;
    }

    public function isSites(): bool
    {
        return $this->lab === TestSpec::LAB_SITES;
    }

    /** The documents package this test's kind is written by. */
    public function package(): string
    {
        return DocTools::packageFor((string) $this->kind);
    }

    /** The prism-harness mode a documents builder runs in. */
    public function mode(): string
    {
        return $this->isSites() ? 'site_builder' : 'docs_'.$this->kind;
    }
}
