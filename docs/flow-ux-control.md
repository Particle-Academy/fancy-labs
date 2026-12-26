# FlowRunnerUx control

`flow-ux-v1` is a checks-only Node reference for batch-scoring **test 7**. It
runs the committed `batch-scoring` reference through the existing Flow checker,
then exercises the released `/ux` API in the same private resolved runtime:

- An echo effect runs once through `runFlow` and returns its exact result.
- auto-common publishes the expected actor, source, action, target and payload.
- After unsubscribe, a second effect still runs but the listener receives nothing.
- Precise V8 coverage starts **after imports**. Both Flow and auto-common must
  execute their own functions from the expected source hashes. Module evaluation
  alone earns no credit. Functions belonging to nested dependencies also cannot
  count as the enclosing package's own code.

The reference does not call a model or semantic reviewer. It does not change
test 7's words, existing model lanes, graph checker, budgets or historical rows.
Its semantic verdict remains unknown, as for other authored graph controls.

## Candidate selection

With an auto-common candidate, retain its exact packed artifact using the
existing site-project installer. A shared candidate without that pack, conflicting
commits, changed integrity or changed dependency constraints refuses instead of
using the release. Unrelated candidates do not change the control.

The source is the retained selected Flow runtime, or the lab's release install
when Flow has no candidate. The control copies its resolved dependencies, replaces
only auto-common and its two npm ledger entries, and fingerprints all other
resolved bytes. It never resolves dependencies or runs npm hooks. It leaves the
source, candidates and restore history untouched. A cached derived runtime is
verified again before reuse and after execution.

When the lab is available, the operator can run this reference explicitly:

```sh
php artisan lab:run test-7 --lane=node:reference:flow-ux-v1 --review-policy=checks
```

This is not the default paid model queue. No other reference or runtime receives
the checks-only exception. The stored test must be approved and match its digest.
Without a selected candidate, measured releases have null commit references and
cannot certify a candidate commit.

## Receipts and limits

Receipts are under `lab.flow_ux.root/runs`, with the exact selected commit,
artifact integrity, source/runtime fingerprints, function ranges and source
hashes. A failed control has no measured package credit. A version probe or
dependency closure is not execution evidence.

The lab-owned `flow_ux` configuration exposes preparation and control timeouts
(120 seconds each), measured functions per package (256), source size (10 MiB),
and packed content size/count (64 MiB and 4096 files). All have `FLABS_FLOW_UX_*`
environment overrides. These limits do not alter any paid-run spending cap.

The local focused tests include five planted defects: dropped effect, wrong
activity payload, ignored unsubscribe, release-byte fallback at the same version,
and import-only auto-common forwarding the actual functions to another package.
Each must fail with no measured credit.

## Ordinary Node engine and writer roots

The other Node lanes retain root-only compatibility credit for `fancy-flow`,
`holy-sheet-js`, `dark-slide-js` and `last-word-js`. Their version probe verifies
one root and captures its runtime/candidate identity. It never credits the
dependency closure. The root becomes eligible only after the **same lane**
completes a matching native graph run or a document write that produces its file.
An unsupported or crashed graph, validation without a write, a failed/missing
write, a different candidate, or completion in another lane earns no root credit.

The lane stores `root_execution` with the operation, lane id, root and matching
binding. State is discarded when the lane ends. Normal settlement, direct commit
lookup and legacy fallback all require that completion. Previously stored,
unmarked observations are preserved.

This is compatibility evidence of a completed native operation, **not** the
post-import own-function measurement used by `flow-ux-v1`. A separate follow-up
will migrate the four roots one at a time; each root's compatibility credit is
removed in the same change that supplies measured own execution for it.
