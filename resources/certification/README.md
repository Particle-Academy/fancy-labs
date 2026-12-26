# Certification loading contracts

These are capability bounds. They never prove that code ran, earn coverage,
replace a measured commit or authorize a model call.

`CoverageApplicability` derives each configured lane's roots from the existing
runtime and benchmark catalogs. The graph browser uses the exact
`GraphRunner::BROWSER_PACKAGES` measurement allowlist. Other fixtures add the
same optional host services their code loads (the template document writer,
agent-chat's Harness/Graph backend and cowork's socket server). Runtime and
peer dependency edges come from `package-load-graph.json`; dev dependencies
are excluded. Its repository identities use the envelope's canonical remote
names, including the legacy FMS directory alias.

The package graph was generated from first-party source manifests, installed
distribution metadata and the already retained agent-chat host's Prism Graph
manifest. The generator executes no sibling code and reads no environment or
credential file. Input hashes and the exact generation script are retained in
`.ai/handoff/http-package-hosts-356-20261221/` of the Fancy envelope. Refresh and
review the graph when a runtime dependency or fixture loading path changes.
Unknown roots or dependencies refuse; installing a package does not create a
loading path automatically.

`advisor-runtime-loads.json` records actual already-declared non-provider HTTP
types across the complete zero-paid advisor corpus on the recorded showcase
head. Bootstrap providers and their inherited support are excluded. It includes
late listeners reached by following the model's package links. An observation
from a probe that stopped before those requests cannot remove their coverage.
Only the real run's provenance can earn candidate credit. No paid API replay or
official lab run is implied by this diagnostic corpus.

The public metadata fixture `tests/Fixtures/certification-loadability.json`
checks all 1,065 relations in a read-only snapshot: 537 measured requirements
and 528 whole-benchmark controls across 112 packages. Eight current paths are
explicitly unloadable: fancy-chat-prism-php/test89; fancy-auto-common/test7; and
Prism/Harness on sidecar tests100/101 and graph test117. They stay visible and
block certification until their coverage map is reviewed. No history is
deleted, no exemption is added, and no benchmark control is skipped.

The headless Node flow runner executes only the Flow `/engine`, `/registry`
and `/schema` entrypoints. The CMS renderer is a separate `/rich-input` opt-in;
the driver cannot execute it. `HeadlessFlowPackages` corrects dependency-closure
claims for this entrypoint instead of treating installed optional peers as
execution. The rule applies to every npm dependency claim, without a package
exemption. Real measured `used_packages` observations survive and require a
reviewed loading contract. Flow itself stays required and still needs an exact
candidate commit. The raw historical rows are untouched.

The retained V8 trace is in `tests/Fixtures/headless-flow-trace.json`.
`tests/js/headless-flow-loading.test.ts` traces the real installed runner on
startup, kind enumeration, a snapshot graph and an unsupported rich input.
Any newly executed first-party module makes it fail and requires contract
review. Six test7 relations were dependency claims, not execution evidence:
CMS UI, ECharts, document/file commons, screens and React Fancy. Their old
engine references are null; absence in those historical runs is UNPROVEN.

CMS UI, document commons, ECharts, file commons and React Fancy retain other
requirements. Screens had only that dependency claim; it now has no suite and
certification refuses it. A real screens test is queued rather than retaining
an impossible paid requirement.
