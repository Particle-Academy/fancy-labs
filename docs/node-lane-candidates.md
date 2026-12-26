# Node lane candidates

`lab:install-candidate` builds the three Node document writers (`holy-sheet-js`,
`dark-slide-js`, `last-word-js`) and the `fancy-flow` Node engine in a fresh private
directory. A git install that merely records the commit is insufficient: these
packages need built output before Node can import them.

The source checkout must read back the requested full commit. Dependencies are
installed privately with lifecycle scripts disabled (`npm ci` when a source lock
exists, otherwise `npm install`). Only the explicit build script runs. Packing
and runtime installation also disable lifecycle scripts. The process environment
uses the kit's allowlist, with SQLite forced and host provider credentials removed.
No shared `node_modules`, package manifest or lockfile is changed.

Each install retains a distinct tarball and runtime even if the version and
tarball filename match a previous install. The recorded integrity must match the
runtime's npm metadata. All retained files, including generated and hidden locks,
are fingerprinted. A lane verifies the tree before and after each operation.
Its version probe must load an entry inside the selected package directory and
report the packed version. The resulting measured `used_packages` travels with
the writer/engine stack into `lab_lanes.used`; it is not re-derived from a later
candidate selection or the lab's shared modules.

Document processes import only the requested writer. An absent deck writer must
not prevent an installed workbook writer from executing. Flow processes route
their engine imports through the same retained runtime.
The retained lane loader refuses dependencies that resolve outside the runtime;
Node cannot silently fill a missing private dependency from an ancestor's shared
`node_modules`. Other fixture loaders keep their existing behavior.
Retained lanes require Node 22.15 or later for synchronous module hooks, including
CommonJS `require` and `createRequire`; older interpreters refuse these candidates
instead of accepting incomplete isolation. See the [Node module hook documentation](https://nodejs.org/docs/latest-v24.x/api/module.html#synchronous-customization-hooks).

`--restore` verifies and reselects the exact predecessor entry and bytes. It runs
no package manager and deletes no retained artifacts. With no prior candidate,
restoring removes only the selection entry; the unchanged release runtime becomes
visible again. A missing or altered predecessor, incomplete history, failed build,
or changed selection refuses rather than claiming success. Existing shared git
candidates have no exact retained history: preserve their state and dependency
snapshots and recover them explicitly before using this path. They never silently
fall back to shared modules.

The candidate root defaults to `storage/app/lanes/npm-candidates`, configurable
through `FLABS_NPM_CANDIDATES_ROOT`. Garbage collection recognizes the root and
retains selected candidates and their history under the existing rules. Builds
without a committed source lock can resolve different dependencies; restoration
still selects preserved bytes rather than attempting to reproduce that resolve.

Document lanes retain their existing review policy. A writer import/round-trip
control is not a substitute for an officially judged document run.
