<?php

declare(strict_types=1);

// Reviewed frozen words, read-only flabs/public snapshot 2026-12-24.
// Any change requires an explicit new reviewed digest in FlowUxReference.
return [
    'lab' => 'flow',
    'kind' => null,
    'title' => 'Lane check: batch scoring on four engines (Haiku)',
    'brief' => 'Build a workflow that starts manually, loads the "customers" lab fixture, iterates over its rows, scores each row for accuracy and completeness, asserts that scoring produced a total, and records a snapshot only when that assertion passes.',
    'structural' => 'The graph imports, uses the required kinds, and runs.',
    'semantic' => 'Rows are scored after they are loaded, the assertion checks the score total, and the snapshot hangs off the assertion passing rather than running unconditionally.',
    'must_use_kinds' => ['for_each', 'lab_assert', 'lab_fixture', 'lab_score', 'lab_snapshot', 'manual_trigger'],
    'expects_pause' => false,
    'reference_ids' => [],
    'input' => [],
];
