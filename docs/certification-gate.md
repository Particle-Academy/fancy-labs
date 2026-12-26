# Inspecting and withdrawing release certificates

An approved test retains every package observed in its settled run history.
A failed run or an empty package record cannot remove a requirement. Amendments
and explicitly superseding tests inherit their predecessors' declared and
observed coverage, through the whole revision chain. Missing or cyclic lineage
refuses certification. An inherited pass never satisfies the current revision:
the current approved digest needs its own passing evidence at the release commit.
Policy-excluded lanes remain excluded.

One exception: when the owner removes a package from a test on purpose, an entry
in `App\Lab\Certify\RetiredCoverage` ends the inheritance. It names one package,
the exact predecessor definitions by digest, the test that replaced them, and
every ruling. It applies only while the replacement is itself required for the
package, never touches what the current revision declares or used, and is printed
by `--plan` and recorded in the certificate as `retired_coverage`. Adding an
entry is an owner decision.

The latest measured run at the requested commit decides its result. A later
unmeasured run blocks fallback to an earlier pass, even if another commit was
subsequently measured. A fresh passing measurement of the requested commit
resolves that gap. Benchmarks retain all requirements established by that
coverage and must pass as a whole.

Use a read-only plan before attempting certification:

```text
php artisan lab:certify react-fancy 6.29.1 <full-commit> --plan
php artisan lab:certify react-fancy 6.29.1 <full-commit> --plan --json
```

The plan names every required test, its coverage reasons and benchmarks, and
all refusals. Exit0 means the current evidence satisfies the gate; exit1 means
it does not. It never loads a signing key, fetches a certificate clone, signs,
publishes or creates a run. `--coverage` remains the package-wide inventory;
unlike `--plan`, it refreshes the certificate clone to inspect exemptions.

To withdraw an invalid published certificate:

```text
php artisan lab:certify-revoke react-fancy 6.29.1 <full-commit> --reason="Required test omitted from the gate."
```

This requires the exact package, version and commit currently published, plus
a single-line reason. Under the same clone lock as certification, it removes
the active certificate and adds a signed audit in one commit. The audit records
the withdrawn file's SHA256, identity, reason, time and lab commit. Its path is
`<package>/revocations/<version>-<file-sha256>.json`, so repeated withdrawals
after fresh evaluations preserve earlier records. Existing release readers
refuse the absent active file; no new certificate schema is assumed.

Success requires a fresh remote fetch proving both absence of the active file
and the exact signed audit bytes. Races retry at most three times, retaining
the original file and commit guard on every attempt. A changed certificate,
missing target, unsafe path, failed push or unverifiable readback refuses.
Nothing revokes or publishes automatically during a plan or deployment.

Re-certifying after withdrawal evaluates all current requirements from scratch.
It cannot restore the old test list. The historical audit remains even after a
new certificate passes. `/records/certificates` shows withdrawal reasons,
identities, file digests, signature/path checks and whether a current certificate
exists; it reads the local clone without fetching.
