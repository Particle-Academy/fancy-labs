# Python execution and historical observations

Captured Python hosts emit `flabs.python-behaviour.v1`. The report preserves
`installed` distribution identities and imported `distributions` for diagnosis;
only `behaviour.distributions` supplies package use. A distribution needs function
entries in a judged request or Fun Lab step, exact loaded source hashes, unique
RECORD ownership, matching installed metadata and PEP610 origin. Registry code
can cover a package with a null reference but cannot certify a candidate commit.

Module/class initialization and calls made by an import loader are excluded.
Application setup finishes before measurement starts. Async contexts and
`asyncio.to_thread`/AnyIO propagate the judged context. A raw `threading.Thread`
must explicitly use `coverage.bind(callback)` inside the judged context; an
unrelated task/thread does not gain credit by overlapping a request. Only calls
before that judged window closes count. Native-only code has no Python function
entry and gets no invented import credit. This is a trusted host instrument,
not a security sandbox against a package that deliberately forges interpreter
state. Arguments, locals, request bodies and return values are never collected.

Missing/incomplete measurements, changed profiler state, missing/tampered source
or metadata, ambiguous ownership and code outside the selected environment fail
closed. The report is validated again in PHP before use is persisted. Installed
candidate environments remain independent; selecting a document candidate does
not replace a dependency in another retained Python environment. Joint behavior
needs an explicitly derived joint environment, not a shared pip upgrade.

Old import reports remain historical evidence. New measurement cannot erase
them automatically. `database/data/python_coverage_corrections.php` is an
append-only source-controlled audit list, with individual approval message,
exact test revision/digest/run/lane/package tuple, original artifact hash and
the stored-report/use-list fingerprints. The reader verifies the targets and
artifacts consumed by each package plan, filters only the named legacy observation,
and refuses its consuming package on changed/missing bindings or modern execution
reports. Global health stays visible on every plan and on the certificates ledger;
unrelated packages may certify with a warning. `lab:certify --coverage-health --json`
checks all events read-only and exits nonzero if any is unhealthy. Raw rows and artifacts
are retained. Other/later use, declared requirements, benchmark requirements and
revision inheritance remain in the existing310 union. Zero coverage still
blocks certification. Preserve every existing event prefix when reviewing a
later change; do not edit or remove an event.

The original reviewed source-audit bundle is retained byte-for-byte at
`docs/coverage/python-setup-2026-11-20.json` (its original proposal status is
historical). Approval of its three individual events was Genie message
``. The corrected test99 observations
registered an optional Holy Sheet exception handler but never called a workbook
API. A real candidate commit in an import report does not change that fact.
The approved requirement delta is Holy Sheet Python `[6,18,99]` to `[6,18]`,
nothing else; no package becomes uncovered. Before deployment, recheck the
per-package delta read-only and stop on drift. Any later historical correction
needs its own evidence and individual review.

`lab:certify --plan --json` includes `python_corrections` and global
`python_correction_health`; text plans and `--coverage` print warnings, and
`/records/certificates` shows the same events and health alerts.

Canonical bindings are separate append-only records in
`database/data/python_coverage_canonical_bindings.php`. The original three events
and their old approval hashes stay unchanged. Their new canonical report/use
fingerprints were individually re-approved in message
``; the metadata-only review packet is
`docs/coverage/python-canonical-2026-11-20.json` (its proposal label is historical).
Plans expose `python_canonical_bindings`, and the certificate ledger shows the
separate approval. A missing or mismatched canonical binding refuses its consumer;
there is no fallback to the old input-order hash.

`flabs.canonical-json.v1` is an application-defined format, not JCS. It sorts
UTF-8 object keys bytewise and preserves array order, JSON types and empty object
versus array. Strings use fixed Unicode/slash encoding without Unicode
normalization. Nonzero decimal numbers use an exact coefficient/exponent form
without floating-point conversion (`1.2300` becomes `123e-2`); all zeros become `0`.
Duplicate decoded keys, malformed input, input over 8 MiB, depth 128 or 10,000 nodes, number
tokens over 1,024 bytes and absolute exponents over 10,000 refuse. Bindings hash
the original JSON column text. PHP-decoded transport proofs use objects rather
than associative arrays so `{}` cannot silently turn into `[]`, and detect any
lossy number decode. Original raw reports stay outside the repository.

The original PostgreSQL `json` column ordering must be tested through the actual
health command and reader on an isolated PostgreSQL database. JSONB-normalized
exports and SQLite alone do not establish that read path. A deploy also requires
the deployed reader's read-only health check against live PostgreSQL to exit 0
with all three events healthy. The worktree database guard remains unchanged.
The document Python writers already call their explicit writer APIs; their
direct writer provenance is unchanged. PHP loaded-class coverage is a separate
investigation and is not changed here.
