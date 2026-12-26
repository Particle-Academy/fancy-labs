# Optional premium-v4 image reference

`premium-v4` is a second hand-authored Ledgerline page for the approved image
brief, `saas-landing-site-images-v1`. It uses the four supplied assets and the
brief's existing facts. The supplied factory is added without changing v3.

It is selectable in the lane catalogue and follows the normal reference-page
runner. It cannot run against the brief without the supplied images. Its source
is included in the instrument fingerprint. Charlotte's quality target still
uses `premium-v3`, its existing document and its stored judgments; the reviewer
prompt and schema are unchanged. No migration adds a v4 lane to any test.

## A diagnostic without changing production requirements

The current live `lab:run --lane` path records a configured lane, and
`LabRuns::adhoc()` also calls that path. Neither is a diagnostic that leaves
production certification requirements untouched. Do not use either against the
live test merely to preview v4.

Rehearse in an isolated worktree with its own SQLite database. Resolve the
approved image brief there by its slug and use that database's test identifier,
which can differ from the live identifier. A reference lane with
`php:reference:premium-v4` and `--review-policy=checks --no-learnings` runs the
structural checks and capture without model review. It adds a lane only to that
private database. Keep reporting and learnings disabled. The worktree database
guard must remain enabled; never point this rehearsal at live credentials.

A paid visual review still needs separate owner approval. This slice runs no
paid review and does not add v4 to the list of references that can never make
a paid call. It also does not change the live approved test's lanes or make v4
part of its certification gate.

The integration fixture uses synthetic captures to test the runner contract.
It does not establish browser geometry or visual quality. The supplied page's
existing phone, tablet and desktop captures remain separate design evidence.
