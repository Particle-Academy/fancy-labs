<?php

declare(strict_types=1);

namespace App\Lab;

/**
 * The two answers, kept apart.
 *
 * The owner's instruction was "both, never conflated in the output", and the
 * reason is that they fail independently and only one of them is usually the
 * problem:
 *
 * - **Structural** — is this a valid graph? Do the nodes exist, do the edges
 *   name real ports, does `validate_workflow` accept it, does it run without
 *   erroring? Machine-checkable, and the engine already answers most of it.
 * - **Semantic** — does it do what was ASKED? Not checkable from the schema at
 *   all: a flow can validate perfectly and answer a different question.
 *
 * A single score would hide which one failed, and that is the only part a reader
 * can act on. A structurally broken flow is a bug in the agent's use of the
 * tools; a semantically wrong one is a bug in its understanding of the brief.
 * Those go to different places.
 *
 * `unknown` is a real third state and not a rounding error. A semantic verdict
 * the lab could not reach — because the run never got far enough to have
 * behaviour to judge — must not be recorded as a failure. Reporting "semantics
 * wrong" for a flow that never ran is the same collapse as an unresolvable path
 * yielding `''`: two states, one value, and the reader sent somewhere useless.
 */
// IN ITS OWN FILE, because PSR-4 needs it there.
//
// This enum was declared inside `Verdict.php`. The autoloader maps
// `App\Lab\Outcome` to `app/Lab/Outcome.php`, which did not exist, so
// `Outcome` resolved only if `Verdict.php` had ALREADY been loaded by
// something else first. Every production path happened to construct a
// `Verdict` early, so it worked by accident of load order — and the first
// code path to reach `Outcome::Unknown` before a `Verdict` existed (a
// review replayed directly against a stored artifact) died with
// `Class "App\Lab\Outcome" not found`. A dependency on load order is a
// crash waiting for a new caller.
enum Outcome: string
{
    case Pass = 'pass';
    case Fail = 'fail';
    case Unknown = 'unknown';
}
