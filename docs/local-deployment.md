# Local deployment data

Copy `local/lab.example.json` to the ignored `local/lab.json`, or set
`FLABS_LOCAL_CONFIG` to another private JSON file. The example contains invented
identities only. A missing file supplies empty lists. Never commit the real
file, its denylist, or a copy in a test fixture. A custom path must be outside
the checkout or covered by a local Git ignore rule.

Owner identity continues to use `COUNCIL_OWNERS` from the environment. Keep
that key configured during deployment; its values are never committed. Empty
configuration or a removed owner's stale session grants no owner action.

The retired voting pages, APIs, consumer seed and clerk watcher are removed.
The change-council dependency, historical tables and shared passkey audit remain.
The existing consumer-seed migration identity is kept as an inert migration,
so fresh installs seed nobody and deployed ledgers are not rerun or rolled back.

`python_coverage` contains deployment-specific, reviewed correction records,
canonical bindings and the trusted reviewer map. When moving an existing
deployment, preserve these records and bindings exactly: changing their values
invalidates the approval fingerprints. Empty policy does not fabricate credit.

The `denylist` contains strings that must never occur in tracked files. The
native privacy test reads it from this same local file and reports file and line
locations without printing the entries. Without the file or without entries it
reports a skip, so an unconfigured installation cannot claim a privacy pass.

The mirrored co-work migration recognizes the previous migration ledger identity
by its fingerprint. An existing deployment does not repeat that amendment. A
separate migration creates audited, awaiting-approval revisions for changed brief
digests using the private `terminology` replacement map. It starts from the
current database definition so later approved checks cannot be lost. It keeps
approved historical rows intact and never approves a revision.

## Approval reply provenance

`approval_answers.zero_paid` and `approval_answers.advisor` retain private reply
identifiers for future approval audit records. The public ruling references and
eligibility rules are unchanged. Missing reply provenance omits the optional
answer field; it never invents an inbox reply. Configured values must be
non-empty strings. Existing approvals and their digests are read unchanged.

## Local findings

`kit_site_findings.records` supplies the recorded findings and their check
scopes, and `kit_site_findings.markdown` supplies the optional prose. A missing
configuration is an empty list and an explicit empty page. It does not excuse
any failing check. Malformed or duplicate records refuse rather than silently
losing findings. Keep the deployment's original records and prose when moving
an existing lab; no known-red mark, audit event or approved test is rewritten.

Historical operating notes and generated `.ai/learnings` are private deployment
artifacts and are ignored by Git. Keep them in the private archive; the public
source is current application guidance, not a copy of past run transcripts.
