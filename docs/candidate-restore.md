# Restoring fixture candidates

## Transitive npm cores

`lab:install-candidate fancy-file-commons <sha>` retains a privately built,
script-free packed selection even though the lab does not directly depend on
that package. The same route supports `fancy-doc-commons` and
`fancy-auto-common`. Use plain installation for the agent-chat, job-board and
template-builder fixtures; a website's `--into=site-project` selection remains
independent and does not silently select a core for these consumers.

Browser fixtures include every selected core in their cache key, install its
tarball with scripts disabled, override transitive copies and bind Vite's
imports to that fixture. Every physical copy, its exact file inventory and
both npm ledgers must match the retained archive. A released substitute,
stale nested copy or changed selection refuses before candidate credit.

The job-board consumer derives a separate runtime from its retained candidate.
Install a retained `job-board` candidate first if one is not already selected.
The derivation replaces only selected core files and ledger entries, preserving
all other resolved files, nested dependencies and the original runtime. A core
with changed dependency requirements refuses; this overlay does not re-resolve
the graph. A compatible selected React peer can be used at the same time.

The existing lanes still measure own execution. A selected package earns
credit only when that measurement names it; installation or a dependency
closure earns none. Existing definitions and paid-run policy do not change.
`--restore` verifies and selects the exact predecessor entry and packed bytes,
without rebuilding, running npm or changing other selections. Shared lab
dependencies and website candidates are not changed. The packed store is
configured by `lab.shared_npm.root` (`FLABS_SHARED_NPM_ROOT`).

## FMS HTTP consumer

`lab:install-candidate laravel-feature-management-system <sha>` retains its
Composer tree under the Laravel-host candidate store. The separate
`fms-laravel-http-v1` reference requires that tree through a path repository in
an isolated host; it never changes shared Composer files. Both Composer records,
the retained snapshot, the installed bytes and the host's selected-commit marker
must agree. A released substitute refuses even if its HTTP answers look right.

Settlement rechecks the current selection, the original lane/job/result/exit
receipts and the frozen host observer. Only post-return parent calls during
the nonce-bound HTTP requests earn credit; startup classes and dependency
metadata do not. The quota counter is the consumer app's own serial storage,
not the subscription service's atomic increment. Restore uses the existing
verified history, preserving predecessor metadata, bytes and other selections
without resolving or reinstalling shared dependencies.

## Socket and Rust JSON consumers

`lab:install-candidate fancy-sockets <sha>` and
`lab:install-candidate fancy-ws <sha>` retain script-free npm tarballs. The
co-work lane's own socket mode installs them in a separate consumer tree;
the lab's dependencies and configured server commit are not modified.
Both npm ledgers, the packed files and the selected commit must match.
Selecting only `fancy-ws` requires a configured socket revision that already
depends on it. An incompatible server refuses instead of changing its
dependencies. Genie socket mode does not load or credit these selections.

The selected socket process resets precise V8 coverage after startup and
captures it after the lane's requests. A module import or version probe earns
no candidate credit. The host, selection, installed bytes and execution receipt
are verified again before usage is saved. Cache keys include all selected
artifacts and the measurement driver. A failed measurement refuses credit.

`lab:install-candidate fancy-json-rs <sha>` retains the crate source and builds
an isolated copy of the Rust Flow driver. Its Cargo patch binds the driver's
direct JSON dependency and Flow's transitive dependency to that same source.
The other locked dependencies remain unchanged. Cargo metadata, source bytes,
project inputs, binary and run identity must agree before parsing and writing
earn credit for the selected commit. A missing or stale driver never falls back
to the shared binary. Reinstall the candidate after changing the Rust driver
or pinned engine.

Rust restore verifies the saved source and runtime checkpoint independently of
later driver changes, then recovers the exact predecessor entry without a
network request or rebuild. A subsequent run still requires a driver built for
the current lab. Socket tarballs and Rust source/runtime checkpoints participate
in the normal nested history and tamper checks.

Host roots, Cargo cache, build jobs and build timeouts are configured through
`lab.rust_candidates.*`; the socket host build and measurement deadlines use
`lab.cowork.sockets.*`. These routes add no test definition or free model-run
eligibility. Use the existing reference lanes and the usual approval policy.

## Optional agent-chat knowledge candidate

`lab:install-candidate prism-graph <sha>` retains a Composer source tree without
changing the lab's shared vendor. The existing agent-chat host keys an optional
derived installation on its exact selection and source fingerprint. It first
builds the normal released host, then resolves only the selected graph with
`--minimal-changes`. The existing root constraint is preserved. Any other
package change refuses before installing that derived lock.

An unversioned source needs an explicit `--as=X.Y.Z` at installation, recorded
as candidate metadata. No version is guessed. A conflicting declared version
refuses before the selection changes, and certification refuses a version
different from the one the run installed. Composer scripts stay disabled for
the substitution. After the bytes are checked, the host removes its stale
package/service discovery caches and runs `artisan package:discover` explicitly,
so renamed, new or removed candidate providers follow the selected manifest.

Both Composer ledgers and all copied package files must identify the selected
tree. The real HTTP knowledge scenario records successful SQL operations from
the graph store's reflected source, without saving SQL text or bound values.
Source writes, listings, search and fact reads must all occur. Provider boot,
schema creation and class loading alone cannot earn candidate credit. Profile
bytes, event count and backtrace depth have configurable limits under
`lab.agent_chat.graph_execution`; exceeding a profile limit refuses rather than
silently truncating evidence. The worker rechecks selection, lock differences,
installed files and execution evidence before persisting usage.

Restoration uses the ordinary retained-artifact history below. Previous source
trees and isolated hosts remain intact; no shared Composer update runs. Without
a selected graph the existing released-host key, constraint and behaviour stay
the same. These checks do not sandbox arbitrary candidate code running under
the same operating-system account.

Ordinary builds retain older selected graph hosts; the existing idle `lab:gc`
cache policy collects eligible old hosts. A failed cache check preserves its
evidence and names the host folder to remove before running again.

## Template consumers

`lab:install-candidate fancy-expr <sha>` retains the Composer source and a
script-free npm tarball from the same commit. Both artifacts participate in the
exact predecessor fingerprint. Template quote, builder, saved-screen and courses
hosts use the selected expression artifact instead of a released dependency.
The courses host also substitutes selected `fancy-template` and `fine-print`
trees. These selections are optional: without one, each consumer keeps its
normal released dependency. Python template parity is a package suite, not a lab
lane, so this route installs no Python environment.

Host and fixture cache keys include their selections. Composer locks, installed
metadata and copied bytes must agree; npm ledgers and every packed file must
agree. Runtime class logs and browser/Node execution coverage determine credit.
The saved-screen Node recorder resets coverage after importing, so a dependency
that was only imported earns nothing. Its saved document has no expression
directive: the installed expression bytes are verified, but neither runtime is
credited for that dependency. A loaded PHP class is also not execution proof.
Selection and bytes are rechecked before
the worker persists usage. A missing, changed or released copy fails closed.

`php artisan lab:install-candidate <repo> <commit>` preserves the previously
recorded fixture candidate before installing its replacement. The new entry
contains its exact predecessor and SHA-256 fingerprints of that entry and its
artifact. PHP source trees, npm tarballs packed for fixture projects, and isolated
npm/Python fixture environments are supported. Every replacement gets its own directory, so reinstalling a commit
or packing two commits with the same npm version cannot overwrite the baseline.

`php artisan lab:install-candidate <repo> --restore` verifies the saved artifact
before replacing the current entry with that exact predecessor. Repeated swaps
unwind one at a time. No network request, package rebuild or artifact deletion
is needed to restore a retained fixture. If the first installation explicitly
recorded that no candidate existed, restore removes only that entry and reports
that artifact files remain. Referenced predecessors remain protected from normal
`lab:gc` collection; unreferenced files are collected under the normal policy.

Legacy entries have no trustworthy record of their predecessor. Restore refuses
them instead of assuming there was no release and deleting the candidate. A
missing, changed, unreadable or misplaced artifact also causes refusal. Preserve
the candidate entry and files, then recover from an independently verified
snapshot in a coordinated release window. Installing a new supported fixture
over a valid legacy candidate records that candidate as the new restore target.

Sidecar and HTTP guard npm candidates install into their own runtime directories;
the fixture's ESM imports resolve there, and coverage refuses a first-party module
from another directory. Python candidates use fresh virtual environments seeded
with verified copies of the lanes environment's existing site-packages, retaining
the fixture's approved framework versions. pip replaces the candidate only inside
that copy, and PEP 610 is read back before publishing its state. No shared npm or
Python environment is changed. Python runs disable bytecode writes (including
under isolated `-I` execution), so execution does not alter retained bytes.

A replacement over a legacy shared npm/Python candidate first verifies its actual
installed version and integrity/PEP 610 commit and fingerprints the preserved
installation. Restore returns its exact entry only while those bytes still match.
The isolated predecessor's full environment is verified before selection and
restore. A changed shared baseline refuses; it is never silently reinstalled or
overwritten. Legacy entries still cannot restore an unknown earlier predecessor.
An unreadable, linked or otherwise unverifiable dependency tree also refuses.
Shared Composer candidates use the exact dependency snapshots described below.
Other non-fixture npm/Cargo release restores retain their existing
behavior. `--into=site-project` is a separate path and is unchanged.

Candidate operations lock the shared state file's adjacent `.lock` file for
the whole transaction, then atomically publish and read back state. Do not
remove the lock file. A competing command waits up to 30 seconds, then refuses
with a retry message. Failed installations retain the preceding state and
artifact; staged files can remain for later garbage collection. No restore
command can reconstruct a predecessor that was already lost by an older version.

Candidate cleanup follows the installer's complete fixture-root registry, plus
the kit-host candidate store. A path referenced by a live entry or any nested
restore record keeps its whole containing candidate environment, including its
dependencies, regardless of age. Only old unreferenced candidates enter the
normal GC plan; fresh installations stay. Unreadable candidate records keep all
candidates, and the existing containment and link refusals still apply. Shared
lanes virtualenvs and working fixture projects are outside that candidate sweep.

The lane job persists the npm provenance already measured by the fixture runner
from its selected environment. It does not replace that evidence with a lookup
in the shared node_modules or a later candidate state. Nonempty npm coverage
without the runner's measured provenance records an explicit error and cannot
certify the missing package. The job skips npm state when a run reports no npm
coverage.

`holy-sheet-py` document candidates also use retained Python environments,
stored beside the configured lanes venv under `<python_venv>-candidates`.
Workbook schema, validation, writing, reading and package provenance use the
selected interpreter. Restore changes only the verified candidate selection;
it does not reinstall the previous PyPI version. Both private and shared
document Python runs use `-I -B`, so ambient Python paths and bytecode writes
cannot replace or modify the measured environment. A writer imported from
outside that venv refuses. The new candidate store follows the normal GC policy,
including complete nested-predecessor retention. Other document writers keep
their existing installation path. Old shared entries without recorded exact
history refuse unchanged and need an independently verified recovery snapshot.

When no earlier candidate entry exists, the installation also fingerprints the
whole shared Python fallback, including bytecode. It checks those bytes again
before publishing the candidate and before returning to that fallback. If
another operation changes them, restore refuses and preserves the current
candidate selection and changed shared files. An intact private predecessor can
still be restored without selecting the shared fallback.

Document lanes retain their existing review policy: `--review-policy=checks`
is refused for documents. Selecting a reference builder does not enable a
checks-only document run. Use the normal document review policy; this restore
change does not add a new judging mode.

## Shared Composer candidates

For a package installed into the lab's own Composer tree, installation first
preserves `composer.json`, `composer.lock`, the complete `vendor` tree,
`bootstrap/cache` and `public/vendor`. This includes original absence, empty
directories, mode bits and generated autoload/discovery bytes. Internal file
links retain their literal targets; directory links, junctions, links outside
their component and other unverifiable objects refuse before installation.

The same candidate-state lock covers the snapshot, Composer operation,
readback of the exact requested SHA and publication of the new entry. A failed
install or wrong SHA restores the verified pre-install dependency and selection
bytes, or reports a recovery refusal and retains its journal. It never reports
success for an unverified rollback.

`--restore` verifies the saved record and full baseline, then checks that the
current dependency tree still matches that installation. It stages the baseline,
retains the outgoing components and swaps the verified files into place. No
Composer command, version-range resolution, download or autoload regeneration
runs during restore. The previous candidate entry and original raw selection
bytes are restored when other entries have not changed; unrelated candidate
entries are preserved. A failure during the swap recovers the outgoing state
only while its bytes and selection still match this transaction. Unexpected
foreign changes cause a loud refusal, with every recovery tree retained.

Because Composer candidates share the whole dependency tree, restore different
Composer packages in reverse installation order. A newer installation's bytes
must never be overwritten by restoring an older package first. Existing legacy
entries without an exact snapshot cannot reconstruct a prior baseline and
refuse restore unchanged. Installing a new candidate over one preserves the
exact current files and legacy entry as its predecessor; that does not create
the legacy entry's missing earlier history.

Recovery records live under `storage/app/composer-candidate-history`. They are
private recovery evidence, outside normal fixture-candidate GC. Do not delete
them, their outgoing trees or a `pending.json` marker. An interrupted transaction
blocks subsequent Composer candidate operations until its evidence is reviewed
in a coordinated window. Snapshots consume disk space; installation and restore
require room for verified copies and refuse when space is insufficient. No
automatic cleanup or recovery override is provided. Coordinate all other
Composer writes with candidate operations; the lock serializes the public lab
installer, not external package-manager invocations.

## Python source verification and exact shared recovery

Shared Python candidate installation preserves the entire configured venv and
the raw candidate registry before invoking pip. Restore swaps back that verified
snapshot without pip, PyPI, a version-range resolution or bytecode regeneration.
The venv must be an independent physical directory inside the application.
Preserved files include source timestamps, modes, bytecode and literal link
targets. `lib64 -> lib` is admitted only at the venv root. Interpreter links in
`bin/python`, `python3`, versioned aliases and CPython 3.14's exact `𝜋thon`
(U+1D70B) alias must resolve to the configured trusted Python interpreter; its
file hash is pinned in the recovery record. Similar-looking names are refused.
The 3.14 alias is defined in [CPython's venv source](https://github.com/python/cpython/blob/v3.14.0/Lib/venv/__init__.py#L295-L296).
Other directory aliases, junctions and external targets refuse.

If installation fails and its rollback also fails, recovering the outgoing
candidate tree does not count as restoring the baseline. The pending journal
remains blocking. Every ecosystem's candidate operation refuses while either a
Python or Composer recovery is unfinished. Keep the journal and every recovery
tree for an operator to inspect; there is no recovery override. New installations
can preserve a legacy entry and its exact current files, but cannot invent that
entry's missing earlier history. Shared Python packages unwind in reverse order.

Both shared and retained Python installs freeze a fresh raw Git source plan
before pip changes the environment. An isolated `-I -S -B` process reads the
selected commit's blobs and static `pyproject.toml` entry points. The existing
approved pip generates independent expected launcher bytes in a private
directory before installation, including the Windows executable wrapper. Each
pip operation alone gets `SOURCE_DATE_EPOCH=315532800` (the first ZIP date), so
the wrapper's ZIP timestamp is deterministic. This does not change the owner's
environment or any run budget. The expected plan's SHA-256 is held across pip.

pip uses `--force-reinstall --no-deps --no-cache-dir` with Git line-ending
conversion disabled. The fixture's seeded dependencies retain their original
source timestamps and bytes. A second isolated process reads metadata without
initialising site-packages, checks the exact repository and commit, compares
installed source with root/src Git blobs, verifies launcher content against the
pre-install template, and checks any Python bytecode against its verified
source. Duplicate ownership, unrecorded package files, changed expectations,
dynamic launcher declarations and unverifiable packaging transformations
refuse. Compact source plans and readback receipts remain with the candidate or
transaction. A retained environment's existing artifact fingerprint protects
those receipts and its complete installed tree.

This establishes correspondence with a selected source commit and preserves the
captured installation. It is not a sandbox for hostile package build code: pip
and the installer run under the same operating-system account. Coordinate other
package-manager writes; the lab state lock cannot serialize external commands.
