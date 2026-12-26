# Audit log consumer test

`audit-log-host-v1` is a `laravel-host` site test with the single zero-paid
`php:reference:audit-log-v1` lane. Its `audit-log` benchmark explicitly declares
`fancy-audit-log`, so a newly approved definition appears in the certificate plan
before its first run. Approval is requested by the migration, never granted by it.

The host is an isolated starter-kit archive plus the selected Composer candidate
and an additive consumer overlay. A run has its own SQLite database, storage and
loopback PHP server. The canonical app, lab dependencies and candidate registry
are unchanged. No model or semantic reviewer is called.

The HTTP client uses two seeded users and Fortify's real login route. Each
performs a failed sign-in, a successful sign-in and an invoice transaction. The
consumer derives tenancy from its authenticated user, binds a restrictive read
policy only on the intended read endpoint, and leaves an explicit endpoint on
the package's default deny policy. Both own and foreign reads are checked.

Separate fresh consumer applications run the full `audit-log:verify` command,
alter one stored entry, erase a synthetic person, put back an erased value, and
prune an old prefix. Raw SQL snapshots cover all five audit tables; the checks
inspect values and identity fields, not SQLite free pages or backups. The
erasure control applies to the audit package's tables, not the consumer's user
table. The documented keyed pseudonym may remain only when it matches the
erasure table; the original identity, values and salts must be gone. The backup
control restores a complete original personal row, including its salt and
identity, before requiring `erasure_undone`. A controllable clock ages entries before pruning without rewriting
sealed timestamps. Full output and native command exit codes are retained.

Candidate preparation verifies the retained artifact. The cache includes its
commit and byte digest. After capture, the loaded package's measured reference,
Composer lock/installation metadata and installed files must agree with that
selection. A mismatch is red and earns no candidate credit.

The focused checker tests use explicitly synthetic observations. They are not
substitutes for a native run or package-level planted defects. Native validation
must run the exact selected package and record the resulting `used` tuple.
