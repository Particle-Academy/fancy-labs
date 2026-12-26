# Heuristics collector reference

`heuristics-collector-v1` is a scripted, zero-paid reference with one headless
browser. Install the exact `fancy-heuristics-js` candidate, approve the test,
then run it with `--review-policy=checks --no-learnings`. Its migration requests
approval; it does not grant it. No model lane or paid reviewer is eligible.

The candidate is built and packed in its retained installation. A fresh npm
consumer installs that tarball with scripts disabled. Its package version,
tarball integrity and installed JavaScript hashes are read back. The npm entry
may re-export a shared chunk; Chrome coverage measures every executed package
module and compares the actual script source with the installed bytes. The
global script-tag file is exercised independently and must contain no import.

The PHP server is a separate Composer consumer, using PixelHost's consumer
builder and an exact released fancy-heuristics version (default 0.9.0). A small
finite HTTP bridge calls the installed package's CORS middleware, EventCollector
and session rollup against its own SQLite database. It does not boot the lab,
load an environment file, use a shared database or earn PHP coverage credit.

Both browser builds check denied and granted consent, interaction taxonomy and
one-session totals, real SPA navigation (including two distinct token paths),
path and route-pattern redaction, an actual next-document referrer, exclusions
through navigation, a throwing custom rule, and the explicit false opt-out.
The checker reads raw HTTP bodies as well as stored rows. A server masking a
leaked body cannot make the browser pass. Positive opt-out controls contain
only made-up values. A real referrer is deliberately observed by the test;
browser Referer headers are not part of the collector's payload guarantee.

The same browser also runs all five `heuristics/collector` browser rows from
the published `fancy-conformance` 0.71.0 development dependency. The shipped
loader supplies the inputs and expected values; expectations never enter the
browser job. Each row has its own context and measured package execution, for
both built entries. Raw requests are projected to the shared wire expectations.
IDs, the five-row count and the suite version are recorded; a missing,
duplicated or unmeasured row fails. These are the default-denial, initial-view,
withdrawal, bounded-title/control-name and form-value privacy cases 0013-0017.

HeuristicsRunner shares the finite child-process environment, exit handling
and retained driver output with the Python browser reference. Driver, browser,
frontend and PHP host must finish cleanly. Bounds live in
`lab.heuristics_collector`; process timeouts are seconds and the quiet window
is milliseconds. The reference refuses when candidate bytes or identity change.

For native planted-defect controls, first retain a successful capture and its
PHP host record. Run `scripts/heuristics-collector-controls.php` with the capture
directory, host record and a fresh output directory. It makes independent
package copies, changes one guard, and requires the named control to fail with
complete transport. The unchanged copy must pass. These copies never enter the
registry and can never earn credit. The published 0.4.0 release is also a useful
negative control for address policy and browser-only import checks.

Pass `--shared-only` as the fourth argument to exercise the unchanged package
and five row-specific planted faults. Each package copy is independent. Only
the targeted row's site key triggers its fault; every other shared row and
legacy scenario must still pass. The checker requires exactly that one row to
fail, with complete transport and teardown. No fixture expectation changes.

The additive migration creates a new authored revision for an already-approved
collector definition and requests approval; it preserves historical words and
runs. The lab's test engine requires its development dependencies installed.

Only a complete passing receipt, verified again at lane persistence against the
selected tarball, earns `fancy-heuristics-js` credit at the exact commit. A
version probe, dependency closure, self-reported pass, missing module execution,
changed installed file or another commit earns nothing.
