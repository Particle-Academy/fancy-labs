# The `connector-forward` lane

Test `connector-core-forward-v1`, kind `connector-forward`, reference
`connector-forward-v1`, builder `reference`, runtime `php`, review policy
`checks`. Zero paid: no model is called and nothing leaves the machine. It
certifies `fancy-connector-core`, one repo that publishes both
`particle-academy/fancy-connector-core` (Packagist) and
`@particle-academy/fancy-connector-core` (npm).

It exists for 0.16.0's forward parser (TypeScript `parseForward`, PHP
`Forward::parse`). That release fixes a production bug: a hand-forward from a
user's own alias was read as the sender.

## What runs

1. **The candidate.** `lab:install-candidate fancy-connector-core <sha>` keeps
   the tree at the commit (a `host-path` record). One repo means one record,
   and both twins are made from that tree.
2. **The PHP host.** `ConnectorForwardHost` is a bare Composer project. It
   requires the tree through a `path` repository, aliased to its release, and
   copies `lanes/connector-forward/host/php` in as `LabInbox\`.
3. **The Node host.** `ConnectorForwardFixture` copies the tree to scratch and
   builds it with the repo's own scripts (`npm install`, because the repo
   commits no lockfile, then `npm run build`). It packs it, deletes the
   scratch, installs the tarball from a `file:` dependency and copies in
   `lanes/connector-forward/host/js/inbox.mjs`. The read-back requires
   node_modules to hold the packed integrity.
4. **The drivers.** `drive.mjs` (V8 coverage on) and `drive.php` (the
   recording autoloader on) feed every scenario to their Inbox. Each Inbox
   stores the record in its own SQLite file and reads it back. A driver that
   exits non-zero is a capture error, even when it wrote complete JSON. The
   SQLite files are deleted after each driver exits.
5. **The checks.** `ConnectorForwardChecks` judges the capture. `used` must
   hold both packages, each credited to `fancy-connector-core` at the
   candidate commit: the Composer one from the class log and `lab-candidates.json`,
   the npm one from coverage and the fixture's packed integrity.

## The host's trust policy

The Inbox believes a forward only when the verified envelope address is one
of its users' aliases (`known_users` in `scenarios.json`), compared exactly,
ignoring case. A forward from anyone else is recorded from its envelope, and
so is a `none`, with nothing inferred. Both overlays carry the same rule, and
a test pins it in each.

## The steps

| Step | What it checks |
|---|---|
| `attribution` | 11 forwards from a user's alias: Gmail text and html-only, two Outlook layouts, a name-only From, Apple Mail, an attached .eml, a nested forward, a wrapped To, the provider `{text, html}` form from the second alias, and CRLF text. Each is parsed as its format and stored with the client's name, address, date and subject. |
| `none-passthrough` | 5 non-forwards. Each parses as `none` with every field null and is stored from its envelope as it arrived. A missing name stays null. |
| `trust` | 5 forwards from non-users: a stranger, a lookalike domain, a display name that is a user's address, and a client forwarding a block that names the owner. The forward must be detected, or the scenario tested nothing. The envelope sender is kept. |
| `parity` | For every scenario, both hosts store the same record and acted on the same parse. They are compared by the sha256 of each value's canonical JSON, which is also all that is kept of a value over 4 KB. |
| `hostile-time-bounds` | 6 hostile inputs, each answered and stored inside 1,500 ms on each twin. |
| `versions` | Both twins record a release, and it is the same one. |

## Discrimination

Each fixture in `tests/Fixtures/connector-forward/` is a real capture.
`ConnectorForwardBenchmarkTest` asserts that each adds exactly its findings
and fails exactly its step:

| Fixture | The one patch | Fails exactly |
|---|---|---|
| `run-good` | none (0.16.0 at `a88620d`) | nothing |
| `run-host-forwarder-as-sender` | both Inboxes ignore the parse: the production bug | `attribution` (all 11, both twins) |
| `run-host-trusts-anyone` | both Inboxes drop the known-user test | `trust` (all 5, both twins) |
| `run-host-invents-from-domain` | both Inboxes name a nameless sender from the domain | `none-passthrough` (2 scenarios, both twins) |
| `run-php-list-splits-on-comma` | the PHP package's list split ignores `;` | `parity` (2 scenarios) |
| `run-js-backtracking-trim` | the npm package trims an address with a backtracking regex | `hostile-time-bounds` (js, 41.6 s) |

Mutants pin each step alone, including a date drift, a `none` that guessed,
an undetected trust scenario, different releases and a twin that never
answered.

## Traps

- **One repo, two packages.** Every other fixture benchmark has a repo per
  twin. Installing the npm side as its own candidate would need a second
  record under the same repo key. Both twins come from the kept tree, so both
  are the same commit by construction.
- **The corpus is copied, not read from the candidate.** A candidate that
  moved its own `expected.json` would otherwise move the bar it is judged
  against.
- **A trust scenario must detect the forward.** Without that, a parser that
  found nothing would pass the trust check vacuously.
- **The 200,000-character hostile values are not stored.** Only their digests
  and sizes are kept, so a capture stays under 100 KB.
