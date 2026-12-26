<?php

declare(strict_types=1);

return [[
    'slug' => 'agent-flo-host-v1',
    'title' => 'agent-flo: scoped workflow proposals and native harness replay in an isolated consumer',
    'brief' => 'An independent Laravel consumer loads the selected agent-flo Composer commit. A parent delegates to Flo through the real Prism provider and prism-harness, with only HTTP model replies scripted. Run two tenants, two people, a system actor, a shared flow and a failed run carrying hostile text, using both the in-memory store and the real tenant-scoped FancyFlowPhpStore on private SQLite. Read and author through the real offered tools; stage an exact change for an authorized person, preserve taint and proposals after a fresh container, and demonstrate one decision and one execution under replay. No real model or external network is used. This tests the deterministic consumer contract, not whether a real model resists hostile instructions.',
    'structural' => <<<'TXT'
The PHP reference must use an independent Composer host with the exact selected agent-flo commit. Native Prism and Harness dispatch the actual tools, approvals and stored results; only the HTTP response transport and clock are controlled. Each store runs all checks; an absent or non-zero driver is an infrastructure failure.
- scope: the bound parent delegates and lists its own and shared flow, reads the allowed flow, and gets registry-generated kind knowledge including a host kind. The child offers no tools without a host binding. No tool accepts scope, actor or tenant arguments, and no approval tool is offered.
- privacy: another tenant's flow, run and proposal are indistinguishable from missing ids and disclose no private content.
- hostile-data: the exact hostile sentinel must first be observed in a real tool result. Run outputs and error are framed as untrusted data; the delegation is tainted before the result returns. Both change and after_run_data approval requirements apply. A fresh container over the same private SQLite file retains taint and an open proposal.
- proposal: native authoring tools import and edit the draft, then propose the exact graph and changed step. The existing flow is unchanged until the host's authorized person approves it. The approved graph is exact. System, unauthorized or foreign-tenant approvals write nothing; stale and expired proposals cannot apply.
- decisions: approve then reject, reject then approve, duplicate approvals and competing decisions have one winner, a reason for the losing decision, and at most one flow write. A failed store write leaves the proposal open.
- replay: host approval gates the parent's delegation. Approve the resulting proposal once, resume the parent twice and separately replay its stored approved call. The same staged action executes once and writes once. Untrusted client or agent data cannot become native assistant calls or approval records; host decisions use the stored pending id and arguments, authorized person and session decision API.
- vocabulary: safe developer vocabulary reaches the parent description and child's instructions; unsafe control text refuses.
- identity: before dispatch and after the scenarios, lock, installed metadata and actual non-provider source agree with the selected commit. Real observed package operations and checked effects are required; loading alone earns nothing. Record resolved Prism >=0.156.2 and Harness >=0.26.11 and refuse below either floor.
- bounds: all driver, step, scripted-response and evidence limits come from lab configuration; unexpected or exhausted replies fail explicitly. External model calls and spend are zero. No paid approval, spending cap or existing test is changed.
This reference makes no claim about real model reasoning, semantic prompt-injection resistance, production concurrency on PostgreSQL, provider API acceptance or real token/cost behaviour. PostgreSQL needs its own two-connection test with genuinely isolated test-only credentials.
TXT,
    'semantic' => 'A scripted zero-paid consumer control: the structural checks are the complete judgement. No model semantic verdict applies.',
]];
