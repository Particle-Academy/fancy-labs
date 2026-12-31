# flabs — the Fancy Dev Kit lab

[![Fancified](art/fancified.svg)](https://particle.academy)

A lab for the bleeding edge of Fancy. It asks one question and keeps the
answer: **can an agent actually build what we ship it the tools for?** Two labs
ask it: the **Flow lab** (a working `fancy-flow` workflow, from the
flow-authoring MCP tools) and the **Documents lab** (a workbook, deck or
document, from the holy-sheet, dark-slide and last-word writers). The
**Websites lab**, at `/sites`, runs published Charlotte over fancy-cms pages.

Website inspection observes declared islands until their boxes are unchanged
in two readings, alongside its network-idle wait. Both waits record elapsed
time and whether the limit was reached; measurements still run at the limit,
and absent or empty islands fail. Configure `FLABS_KIT_SITE_ISLAND_TIMEOUT_MS`
and `FLABS_KIT_SITE_NETWORK_IDLE_TIMEOUT_MS` (both default 15000), and
`FLABS_KIT_SITE_ISLAND_SAMPLE_MS` (default 50). Intentionally hidden islands
still have to prove their declared rule.

Deterministic consumer references also exercise selected package candidates
without model calls. The trading core reference imports the packed public Node
API and checks exact decimals, order approval, cumulative reports, timestamps
and position arithmetic. Its commit credit requires original completed receipts,
verified installed bytes and functions measured executing after startup. It has
no venue, strategy or UI order-book coverage, and covers one inverse close.

The `react-native-expo-v1` reference installs a selected packed
`react-native-fancy` candidate into a fresh Expo consumer. It type-checks the
public API, builds Android and iOS JavaScript bundles and runs 18 native
component cases in light and dark themes. Packed files, both installed npm
ledgers, the loaded CommonJS entry and the ESM source in both platform bundles
must agree. Credit also requires both successful `android` and `ios` jobs in
the latest Device tests attempt for that exact commit. A missing, queued,
cancelled or skipped job is not proven; unreachable GitHub is unknown. Neither
can earn credit. The receipt retains the workflow URL, attempt and job results.
This does not test a real phone, TalkBack or VoiceOver.

The native reference uses Expo, React Native, SVG, Lucide, jest-expo and React
Native Testing Library only inside its consumer. They are not dependencies of
the lab application. It disables Expo telemetry and needs no cloud account,
local emulator, Android SDK or Mac. Set `FLABS_NATIVE_UI_ROOT` for retained
candidate artifacts; run receipts use the usual kit-site artifact directory.
the `FLABS_NATIVE_UI_COMMAND_TIMEOUT`, `CASE_TIMEOUT_MS`, `MAP_BYTES`,
`RECEIPT_BYTES`, `DEVICE_TIMEOUT`, `DEVICE_RESPONSE_BYTES`, `DEVICE_MAX_RUNS` and
`DEVICE_MAX_JOBS` settings (each with the `FLABS_NATIVE_UI_` prefix) bound its
commands and evidence. Expo and Jest use one worker each.

The lab IS the site. `routes/web.php` puts it on `/` rather than behind a
starter-kit welcome page, and it runs as the Genie-managed site `flabs.gen`.

> This is **not** the Fancy Dev Kit Laravel starter kit. It was scaffolded from it
> and has since become its own application. If you want the starter kit, it
> lives in [`fancy-starter-kit`](https://github.com/Particle-Academy/fancy-starter-kit)
> — `laravel new --using=particle-academy/fancy-starter-kit`.

Deployment identities and coverage policy belong in the ignored
`local/lab.json` file, optionally selected with `FLABS_LOCAL_CONFIG`.
The committed example uses invented identities; a missing file supplies empty
lists. See [local deployment data](docs/local-deployment.md) for setup, preserving
historical coverage approvals, and the local denylist check before publication.

Crash reports stay in the local ledger until `issue_repo` is set in that private
file or `FLABS_ISSUE_REPO` is set. Choose a private issue repository for crash
details. Notifications and finding review requests also require `feedback_agent`
or `FLABS_FEEDBACK_AGENT`, plus the local Genie connection settings. Environment
values win, including an empty value that disables a destination. With no issue
repository configured, the page and Overseer say so; neither an issue nor an
error notification is sent. The reporting switch does not select a destination.

## Runtime layout and source history

The supported runtime uses the Fancy workspace envelope: this application is
registered at `repos/fancy-labs`, with sibling package repositories available to
its consumer lanes. A standalone clone is restricted to local SQLite by the
database guard. Do not relax that guard to reach a shared database.

The web interface deliberately acts as the configured owner and is intended
for trusted local use. Keep it off untrusted networks. Publishing this source
is separate from exposing a running lab.

This public repository starts with a fresh root. Earlier source history and
operating notes remain in a private archive. Existing signed certificates keep
their original lab commit: they still verify against the independently pinned
public keys, but this new history cannot reproduce or display those old source
commits. New certificates identify the new instrument revision.

See [CONTRIBUTING.md](CONTRIBUTING.md) for changes and
[SECURITY.md](SECURITY.md) for private vulnerability reporting.

## What it measures

### Websites foundation

The sites builder uses published `particle-academy/charlotte` 0.3.0 through
prism-harness. Its nine tools include the structured brief and free page checks,
alongside revision-pinned CMS reads and writes. `cms_finish` marks a draft ready;
the lab then freezes that exact revision for review. The host locks
the lane while loading, applying and saving the package's `PageSession`; both
live and frozen documents use `PageJson` so empty objects remain objects.
Model arguments cannot select an actor or another lane, and raw `richtext`
is not an authored type.

The installed CMS pair is `particle-academy/fancy-cms` 0.8.1 and
`@particle-academy/fancy-cms-ui` 0.13.0. Charlotte is installed from Packagist;
`@particle-academy/charlotte-ui` is unpublished, so the existing Fancy CMS editor
is the surface. `cms_icons({query,cursor})` searches the package's full closed
Lucide catalogue, returning at most 20 names under `catalogue`, plus an opaque
revision. It never supplies SVG paths or mutates the page. Search before choosing
an icon name; writes still use the native operation/validation spine.

`cms_assets()` lists only the current brief's pinned, measured synthetic images:
handles, alt text and dimensions. The host retains the manifest and file hashes.
It has no generation, upload or filesystem capability.
Use the literal `image.props.asset` handle; the host resolves signed same-origin
sources, intrinsic dimensions and responsive variants for both PHP and the live
React editor. Raw source URLs, cross-brief handles, authored responsive metadata
and CSS image fetches are refused atomically for humans and agents. Empty image
placeholders remain inert. [Import/storage contract](docs/site-assets.md).

Live UI snapshots preload only their selected package glyphs beside the document
at the same revision, so the generic editor renders any allowed name without
shipping the full glyph set in its client bundle. Glyph data stays outside the
PageDoc and all agent tool results. The premium reference uses the same native
icons/frame/shape vocabulary for its desktop-only decorative hero, feature and
quote icons; phone/tablet retain the copy-first hero. Local PHP/React captures
also check exact markup, styles and geometry at all three review widths.

Captures read a short-lived signed render URL outside session middleware.
The response serves only the frozen PHP-rendered page, with scripts disabled,
same-origin images and a nonce-protected stylesheet. Capture markup makes all
images eager without changing the saved PageDoc. A later human edit stays in live state and
cannot alter the review snapshot. `SitePageCapture` uses the published
prism-browser SDK to request full, unclipped PNGs and measured facts at 375,
768 and 1280 px. An unfinished page, undeclared origin or failed capture
throws rather than supplying empty evidence. Configure the sidecar token and
exact capture origins in `.env`, install its locked dependencies and Chromium,
and register `php artisan prism-browser:serve` with Genie's processes tool.

Capture asset evidence records the brief manifest and master/variant hashes.
Variant selection is computed from the closed manifest `sizes` grammar and the
SDK's fixed DPR 1, then verified against its actual `PageFacts` image measurements
before storage or review. Published `prism-browser` 0.3.0 is required and every
site capture sets `requireImages: true`: a missing/undecoded image is refused
before any screenshot is returned. The lane remains unjudged, with bounded
failed-source diagnostics that omit signed query capabilities. There is no
capture script or receipt endpoint in flabs.
`SiteSpendBudget` persists call reservations under a shared session lock: at
most $10 including reviews, $1 per Sonnet build page and $0.25 per Haiku build
page. It settles the harness's priced USD through `SpendLedger`, with review
cost under a separate purpose. Pending calls retain their worst-case reservation
after a crash or unknown usage. The harness must admit each provider call before
sending it. Harness 0.15 supplies per-call admission and the published G-111
observer that reserves and settles each call in the durable host account.
`RunLaneJob` dispatches sites lanes through `SiteLabRunner`: build with CMS
tools, require `cms_finish`, run page checks, capture and persist the three
images, then review that evidence. Charlotte's published queue dispatcher uses
the sync connection inside that existing queued lane job. A public
`TurnContextFactory` supplies its per-lane budget, pricing and durable observer;
Charlotte composes its own runner and harness runtime. The host never copies
Charlotte's model loop.
Approved tests use full draft autonomy; nothing in the lab publishes. Original
brief prose is retained verbatim in Charlotte's summary/source facts; required
content remains subject to the unchanged semantic rubric.

Charlotte 0.3 continues an output-limited response up to
`charlotte.max_continuations` times (default 3), sharing the original host context
and its step/cost limits. Calls retain the 4096-token output ceiling. Exhaustion
of that continuation limit is recorded as an unjudged builder completion failure
(`output_limit`), with no quality score. New run provenance includes the effective
continuation limit; historical results retain their recorded instruments.
The builder deliberately uses Anthropic medium thinking effort, passed through
Charlotte's `effort` provider option to `output_config.effort`. The reviewer keeps
its existing options. New provenance records this builder setting; comparisons
with older runs must state this parameter difference. Output and spend limits
are unchanged.

The Review selector offers **Checks and captures only (zero paid)** for reference
lanes. It runs Charlotte's deterministic checks and normal captures, skips both
model roles, and records null scores with an unjudged semantic result. The same
policy is available through the normal queue API as `review_policy: "checks"`
and through `lab:run --review-policy=checks --lane=php:reference:premium`.
Invalid policies, model lanes and RSI contexts are refused before queuing.

Missing, clipped or unmeasured captures
leave the page unjudged. Measured phone overflow overrides a passing model
verdict. `site_reviewer` has no tools and a closed five-dimension/five-gate
response schema. The lane records the CMS, capture and harness package versions
and the shipped guide hash.

The production model gateways use the published harness runtime for builder
streams, structured reviews and development-only improvement proposals. Each
role has a fresh conversation and a shared durable budget; the builder receives
only its own page's native CMS tools. Provider and HTTP-stub tests exercise the
runner and SDK integration. Real reviewer calibration and scored builds still
require gateway review and the managed browser sidecar setup.

`php artisan sites:prove-reviewer` queues a normal run of three premium
repeats, the plain reference and six single-defect specimens. After the worker
settles them, inspect with `php artisan sites:prove-reviewer --run=ID`.
Exit codes are 0 proven, 1 failed, 2 pending or invalid; queuing alone never
passes calibration. Premium repeats must all meet the bar, vary by at most
five points and preserve identical captures per width. Plain and each defect
must be distinguished, every capture must still match its stored SHA256, and
all lanes must name the same packages, guide and reviewer model.

New image proofs use explicit `*-v3` reference identities. The premium uses all
four approved images, native clipped feature crops and factual text chips. Its
responsive hero, trial actions, section links and proof band use the published
CMS primitives. The plain control uses the same four handles. Original and v2
identities still render their original documents, including v2's native feature
panels. Inspection accepts each complete generation and refuses mixed versions;
refining a reference never rewrites previous runs or their preserved captures.
All three image generations have actual three-width browser coverage via
`node tests/browser/site-reviewed-images.mjs` and the same command with `v2`
and `v3`. `SiteReviewerProof::queue(referenceVersion: 2)` explicitly queues v2;
legacy image and non-image proofs remain available through the existing flags.

Before paid calibration, `npm run test:site-reference-browser` renders the
reference with the installed PHP and React CMS renderers in local Chromium.
It checks layout, visible brief facts, anchors, overflow and renderer parity;
PNGs and metrics go to `storage/framework/testing/site-reference/current/`.
It boots no application/database and makes no model calls. The premium must
still earn the unchanged rubric; local geometry checks are not a visual score.

The lane inspector shows the same three PNGs, dimensions, gates, located
defects, page checks and separate build/review/session costs. The session cap
comes from the reported owner configuration, including any pending reservation.

The `site_improver` mode has no tools. `SiteImprovement` validates one literal
guide replacement or one capability gap, cited only to supplied development
lanes. `SiteRsiDecision` computes acceptance independently: development must
improve, or hold while build cost falls; held-out scores cannot fall; no new
gate may fail. Unjudged/unpriced results and changed briefs/models refuse
acceptance. Three stable complete passes of the same guide and package stack
are required at the quality bar. Durable pass orchestration is the next step;
these rules do not edit package files or launch a private evaluation loop.

Each run snapshots the installed guide and package metadata before model work.
A worker whose cached mode no longer contains that exact published guide
refuses with `guide_mode_stale`; restart workers after installing a candidate.
The snapshot includes hashes of the renderer/checker/reviewer instruments,
pricing and builder policy so pass comparisons can detect changed conditions.

`SiteRsi::start` requires a passed reviewer-proof run and queues the twelve
baseline briefs as ordinary runs. The session retains the 9/3 split and brief
digests. It reuses the proof's budget root, so calibration and later RSI work
share the same cap. `SiteRunContext` is attached within the normal run-creation
transaction before dispatch; an immediate queue worker sees the correct root.
Queued passes check their guide, package stack and models before each admitted
call. A changed context stops new calls while actual admitted costs still
settle. Repeating start reads the saved session without requeueing. Proposal,
candidate-trial and decision orchestration are the next integration step.

A scenario is a plain-English brief ("route a message by intent, and remember
what you decided"). The lab hands it to an agent along with the flow-authoring
MCP tools and nothing else — no example graph, no schema dump — then judges
what comes back on two axes that are deliberately kept apart:

- **Structural** — is this a valid graph? Do the ports line up, does it
  validate, would the engine run it?
- **Semantic** — does it do the thing that was asked?

They separate because they fail separately. A graph can be immaculate and
answer the wrong question, and that is a different defect from one that will
not load. Collapsing them into one verdict loses the distinction exactly when
you need it.

Alongside the verdicts it tracks **node-kind coverage**: which kinds the agent
has built with at all, and which it has built with *in a workflow that then
passed*. The universe of kinds is read from the live `NodeKindRegistry`, never
from a hand-kept list — a second copy of the registry is a list that goes stale
without telling anyone. Kinds that cannot be covered (`note`, and friends) are
NAMED as uncoverable rather than quietly dropped from the denominator.

Seven flow scenarios ship built in (`Scenarios::builtin()`), each with a
hand-authored reference graph (`ReferenceFlows`).

### Whole kit sites (`charlotte-full-kit`)

A `site` test (kind `site`) is a whole website served by the **golden kit
host**: the starter kit at its pinned commit with every published kit package
installed (`resources/kit-site/kit.json`), the lab's host overlay
(`resources/kit-site/host`), and any release candidates, built with SSR and
source maps. One build serves every run; each run gets its own data directory,
sqlite database and storage, on loopback ports.

```bash
php artisan lab:kit-host                         # build or describe the golden host
php artisan lab:kit-host --check-kit=status.json # every published package installed or excluded?
php artisan lab:run docs-site-kit-v1 --review-policy=checks
php artisan lab:install-candidate react-fancy <sha> --into=site-project
php artisan lab:certify --coverage
```

`lab:certify <repo> <version> <commit> --plan --json` reports the configured
loading lanes for every measured requirement. If no lane can load the package,
it refuses with that reason instead of suggesting another impossible candidate
run. Historical measurements and whole-benchmark controls stay in the plan;
the capability check never earns a pass. Headless Flow dependency-closure
claims are corrected by the executed entrypoint contract, with a real V8
regression; historical null-reference absence remains unproven. The reviewed
runtime/peer contracts and the full inventory fixture are described in
`resources/certification/README.md`.

Phase 1 runs only the zero-paid reference lane (`php:reference:kit-v1`): the
brief's committed reference site, inspected in one headless browser
(`lanes/node/kit-site/inspect.mjs`) for render, console and network, axe-core,
contrast, keyboard and the brief's acceptance items. It calls no model, so it
settles as a control on its structural verdict. What a run USED is what LOADED
(V8 coverage through source maps, plus a recording PHP autoloader), never the
lockfile. Recorded findings are supplied by local deployment data and shown at `/sites/findings`.

### Website-quality judging (`app/Lab/Judging`)

The rubric of `.ai/knowledge/website-quality-benchmarks.md` section 7: twelve
gates decided by code, eleven weighted criteria scored by a judge panel (two
rubric phrasings, at least 3 judges from at least 2 model families, panel
median, Krippendorff's alpha per criterion), and two rounds of change requests
scored toward or away from the target. Every judge call is a fresh context
holding only the criterion, the frozen brief checklist and the artifacts;
every score is appended to `judging_scores` with its model, rubric, prompt hash
and input hashes, and cannot be edited.

```bash
php artisan judging:rubrics                                   # list and freeze the rubric versions
php artisan judging:checklist saas-landing-kit-v1             # the frozen brief checklist
php artisan judging:collect --reference --brief=saas-landing-kit-v1   # a scoring point: serve, inspect, 12 gates (zero paid)
php artisan judging:collect --lane=<id> --round=0             # a lane's DONE site
php artisan judging:score <point> --gateway=recorded --recording=<file>
php artisan judging:change-request <lane> 1 --tester=<who> --text-file=<f> --items-file=<f.json>
php artisan judging:round <lane> 1 ...                        # SAT, FIX, deltas, regressions, A, M, verdict
php artisan judging:defects <brief> --by=<who> --reason=<why> --collect
php artisan judging:estimate --points=<ids> --judges=<ids>    # worst-case price, calls nothing
php artisan judging:matrix --points=<ids> --judges=<ids> ...  # judge x variant x repeat, then judging:select
```

Paid judging (`--gateway=harness`) goes through prism-harness and the spend
ledger (purpose `site_judge`, under the sites session cap) and is refused
without `--approval=<q_...> --answer=<msg_...> --cap=<usd>`. One approval
authorises one run, and a plan estimated over its cap is refused before its
first call. The page for one lane is `/judging/lanes/{id}`.

**Third-party dependency:** gate G9 (HTML validity) uses **html-validate
11.21.0** (MIT), approved by the owner for the lab sidecar only on 2026-11-12
(ForceTheQuestion `q_8f0358c6`). It is pinned exactly in
`lanes/node/judging/package.json` and its lockfile, installed with
`npm ci --ignore-scripts --prefix lanes/node/judging`, and recorded with its
transitive packages in `lanes/node/judging/NOTICE`.

### Service tokens to a sidecar (`sidecar-auth`)

The use case fancy-service-token exists for: a Laravel app calls its own
sidecar, signing every call, and the sidecar refuses anything else before it
reads the body. Two approved tests, `sidecar-auth-python-v1` and
`sidecar-auth-node-v1`, bundled as the `sidecar-auth` benchmark, each with one
zero-paid lane:

```bash
php artisan lab:install-candidate fancy-service-token <sha>
php artisan lab:install-candidate fancy-service-token-py <sha>
php artisan lab:install-candidate fancy-service-token-js <sha>
php artisan lab:run sidecar-auth-python-v1 sidecar-auth-node-v1 --review-policy=checks
```

- **The host** is the starter kit (the golden host's commit) with
  `particle-academy/fancy-service-token` required from the candidate's source
  tree and nothing else (`App\Lab\Sidecar\SidecarHost`, `storage/app/sidecar`).
  It is not the golden kit host: that is shared by every kit lane and keyed on
  its candidates, and the signer is unpublished, so kit.json cannot name it.
- **The sidecars** are real processes on loopback: `lanes/sidecar/python/sidecar.py`
  (FastAPI with `ServiceTokenMiddleware`) and `lanes/sidecar/node/sidecar.mjs`
  (`node:http` with the package's middleware). The host driver,
  `lanes/sidecar/host-driver.php`, runs inside the host and sends every
  scenario through the host's HTTP client.
- **The checks** (`App\Lab\Sidecar\SidecarChecks`, `LeakScan`) are listed in the
  briefs (`database/data/sidecar_briefs.php`). "Before the body is read" is a
  counter in each sidecar, read when the response starts; the accepted calls
  are its positive control.
- **Third-party code, fixture only.** FastAPI and Starlette are the frameworks
  the Python leg exists to integrate with, so they fall under the framework
  carve-out (envelope RULES.md, owner 2026-10-06) as runtime dependencies of
  this lab FIXTURE, never of the lab: pinned in
  `lanes/sidecar/python/requirements.txt` and installed into the lanes venv by
  `lab:lanes-install`. They bring their own dependencies with them (measured
  2026-11-12: pydantic, pydantic-core, anyio, idna, typing-extensions,
  typing-inspection, annotated-types, annotated-doc, opentelemetry-api).
  No ASGI server is used: `sidecar.py` carries its own small HTTP server,
  because it is also the instrument that counts body bytes. Nothing else
  third-party was added.

### Passkeys (`passkeys`)

The use case the three passkey packages exist for: an app's users enrol
passkeys and sign in with them. A browser app built with
`@particle-academy/fancy-passkeys-ui` (`lanes/passkeys/app`) talks to a Laravel
host (the starter kit with `particle-academy/fancy-passkeys`) or a Node host
(`lanes/passkeys/node-host.mjs` with `@particle-academy/fancy-passkeys`), and is
driven in the sidecar's headless browser with Chromium's virtual WebAuthn
authenticator (CDP). Two approved tests, `passkeys-laravel-v1` and
`passkeys-node-v1`, bundled as the `passkeys` benchmark, each with one zero-paid
lane:

```bash
php artisan lab:install-candidate fancy-passkeys-php <sha>
php artisan lab:install-candidate fancy-passkeys-js <sha>
php artisan lab:install-candidate fancy-passkeys-ui <sha>
php artisan lab:run passkeys-laravel-v1 passkeys-node-v1 --review-policy=checks
```

- **Scenarios** (`lanes/passkeys/driver.mjs`, judged by `App\Lab\Passkeys\PasskeysChecks`):
  register then sign in at `https://passkeys.test:<port>` and at
  `http://lab.localhost:<port>`; the manager surface shows a new passkey; a
  replayed assertion (refused as `challenge_not_found`, and again under a fresh
  challenge); a wrong-origin assertion signed at `http://evil.lab.localhost`;
  a cloned credential with its counter reset (refused as the redacted
  `verification_failed` and flagged `clonedAt`); a second passkey, a staged
  revoke, the revoked one refused and the other still signing in; an
  IP-literal origin refused in the browser and as a relying party.
- **Origins without a download.** `*.localhost` resolves to loopback in
  Chromium itself. `passkeys.test` (RFC 2606) is mapped with
  `--host-resolver-rules`, and its per-run self-signed certificate (made with
  PHP's openssl, `App\Lab\Passkeys\PasskeysCertificate`) is trusted by SPKI pin,
  because WebAuthn refuses a page with a certificate error.
- **Candidates** go where the fixtures load them, never into the lab's own
  `node_modules` (an install there prunes every other `--no-save` candidate):
  the PHP one is a source tree the host requires by path; the npm ones are
  packed tarballs the fixture project (`App\Lab\Passkeys\PasskeysFixture`,
  `storage/app/passkeys/fixture/<key>`) installs, read back by integrity.
- **Coverage is derived from what loaded**: the host's PHP class log, the Node
  host's V8 coverage, and the browser's V8 coverage mapped through the bundle's
  source maps. `/records/kit-host` shows the host, the fixture and their build
  logs; the run page shows every scenario with its screenshot.
- **Third-party code.** `@simplewebauthn/server` and `@simplewebauthn/browser`
  (13.3.x, the peers the candidates are tested against) are installed into the
  fixture project only; they and `web-auth/webauthn-lib` are owner-approved
  (envelope `.ai/knowledge/third-party-allowlist.md`, 2026-11-13).
- **The Python leg, `passkeys-python-v1` (draft, awaiting approval).** The same
  scenarios and checks, all of them, with fancy-passkeys-py as the server:
  `lanes/passkeys/python-host.py` on the standard library's HTTP server
  (`lanes/python/json_host.py`) and the package's SQLite stores, run by the
  candidate's own virtualenv. The host records which package functions its requests
  ran; `App\Lab\Certify\PythonCandidate` checks that against the candidate, and a run
  that cannot prove it fails and credits nothing.

  ```bash
  php artisan lab:install-candidate fancy-passkeys-py <sha>
  php artisan lab:run passkeys-python-v1 --review-policy=checks
  ```

### Co-work (`cowork`)

Two people share one live UI (CC-fancy-0037): two HEADLESS browser peers, one
browser and a context per peer, run a browser app built with
`@particle-academy/agent-integrations` (the co-work client) and
`@particle-academy/fancy-query/socket`, against the starter kit with
`particle-academy/fancy-cowork`, over Genie's WebSockets service (Sockudo,
Pusher protocol) and the real presence channel. One approved test, `cowork-laravel-v1`, bundled as the `cowork`
benchmark, with one zero-paid lane:

```bash
php artisan lab:install-candidate fancy-cowork-php <sha>
php artisan lab:install-candidate agent-integrations <sha> --into=site-project
php artisan lab:install-candidate fancy-query <sha> --into=site-project
php artisan lab:run cowork-laravel-v2 --review-policy=checks
```

- **Scenarios** (`lanes/cowork/driver.mjs`, judged by `App\Lab\Cowork\CoworkChecks`,
  each its own step): nothing works until configured (start, join, intent and
  channel auth refused `cowork.unconfigured.identity`; `cowork:doctor` exits
  non-zero naming each unbound contract); consent `none`, `notify` and `accept`;
  ranked control, where the lower rank's REAL keyboard and clicks (Playwright's
  trusted input) are blocked and pointer movement is not, handed back at `idleMs`
  (probed 400 ms either side) and blocked again on the next action; follow, drive
  with and without control, and independent views (no cursor across routes, a
  cursor on a shared one); masked password and card values never in any captured
  websocket frame, `/cowork` body or the other page, with an unmasked value as the
  capture's control; and the server's own denials (off-origin 422, oversize 413,
  over a configured rate 429, a host middleware's 403).
- **The host** is `SidecarHost::forCowork()` (`storage/app/cowork/hosts/<key>`): the
  starter kit and the fancy-cowork-php candidate tree by path, nothing else (the owner
  refused `laravel/reverb` and `pusher/pusher-php-server`, q_63a8ab0c). Its own tree:
  the lab's composer.json is never touched. `lanes/cowork/laravel-router.php` binds
  the host contracts from the scenario the driver writes, or nothing (`CW_BIND=none`),
  and points broadcasting at the package's own `fancy-pusher` driver.
- **The default socket server is fancy-sockets, from a pinned git commit.**
  `App\Lab\Cowork\SocketServer` builds Particle-Academy/fancy-sockets at
  `FLABS_COWORK_SOCKETS_COMMIT` (a full SHA) into
  `storage/app/cowork/sockets/<sha>` once. Each run starts its own process on a
  free loopback port with one app made for that run, and stops it afterwards.
  The app reaches the server in a file deleted once read; the connection reaches
  the host and driver as process environment only, never the job or result.
  The tree must be a clean checkout of the commit or the run refuses. The run
  credits that exact fancy-sockets commit. Its server-stamped whisper sender
  lets ordinary presence use `direct` routing. The mirrored scenarios still exercise
  their explicit `server` routing.
- **Genie's shared WebSockets service remains an explicit option.** Set
  `FLABS_COWORK_SOCKETS=genie` to use the shared `websockets` engine and its
  injected `REVERB_*` connection. A missing connection refuses before anything
  builds. Presence uses `server` routing because Sockudo does not stamp whisper
  senders. No connection secret is written to the job, a log or a result.

  ```bash
  php artisan lab:run cowork-laravel-v2 --review-policy=checks
  FLABS_COWORK_SOCKETS=genie php artisan lab:run cowork-laravel-v2 --review-policy=checks
  ```
- **The client candidates come from the kit site project.** agent-integrations is
  also certified by human-plus-copilot, so both benchmarks read ONE candidate
  record (`--into=site-project`); the fixture (`App\Lab\Cowork\CoworkFixture`,
  `storage/app/cowork/fixture/<key>`) installs those tarballs, read back by
  integrity, and never touches the lab's package.json or node_modules.
- **Coverage is derived from what loaded**: the host's PHP class log and the
  browsers' V8 coverage through the bundle's source maps. `/records/kit-host` shows
  the host, the fixture and their build logs.
- **The Node leg, `cowork-node-v1` (draft, awaiting approval).** The same scenarios
  and checks with `@particle-academy/fancy-cowork` (fancy-cowork-js) as the server:
  `lanes/cowork/node-host.mjs`, copied into its own host project
  (`App\Lab\Cowork\CoworkNodeHost`, `storage/app/cowork/node-host/<key>`) that installs
  the packed candidate and nothing else. It binds the contracts from the same scenario
  file as the Laravel router, answers `--doctor` with the package's `doctor()`, and
  publishes through the package's `broadcast` callback with its own HMAC-signed POST to
  the service's HTTP events API (fancy-cowork-js ships no publisher; no SDK). Its
  `NODE_V8_COVERAGE` credits fancy-cowork-js:

  ```bash
  php artisan lab:install-candidate fancy-cowork-js <sha>
  php artisan lab:run cowork-node-v1 --review-policy=checks
  ```
- **The Python leg, `cowork-python-v1` (draft, awaiting approval).** The same scenarios
  and checks, all of them, with fancy-cowork-py as the server:
  `lanes/cowork/python-host.py` on `lanes/python/json_host.py`, run by the candidate's own
  virtualenv, credited as the passkeys Python leg is. It publishes with the package's
  `PusherPublisher`. The default fancy-sockets connection is loopback HTTP.
  With Genie selected, the
  host opens TLS through that class's `connect` option: Python 3.13 refuses a
  certificate with no Authority Key Identifier, which Genie's local one lacks.
  The chain and host name remain verified.

  ```bash
  php artisan lab:install-candidate fancy-cowork-py <sha>
  php artisan lab:run cowork-python-v1 --review-policy=checks
  ```
- **Mirrored co-work (draft amendment, awaiting approval).** Eight more named
  steps run on the page's `?mode=mirrored` (useCoworkSession with inline objects rebuilt
  every render, sharedFields, bindCoworkDom, ranked scope `session` with a rank
  function, presenceRouting server, a presence channel joined a second before the
  transport attaches): mutual follow on one route, the shared composer both ways
  (textarea and contenteditable, final value accepted), session-scope ranking through
  the real client, inline objects stable, the early-joined channel, a late join seen
  without a reload, and the starter leaving then the session expiring (plan section 11,
  Live presence and expiry, idle configured to 6 s). They come from mirrored's bug report;
  cowork-laravel-v2 revision 2 carries them, and it runs once a person approves it.
- **With Genie selected, presence goes through the server**
  (`presenceRouting: 'server'`): Genie's Sockudo never stamps a whisper's sender,
  and the client drops
  an unattributable whisper by design, so cursors and field activity are `cursor` /
  `activity` intents the server stamps. Each is one publish, and on this host (PHP's
  built-in server, one request at a time, a fresh TLS handshake to the service per
  publish; `PHP_CLI_SERVER_WORKERS` is refused on Windows: "forking is not supported
  on this platform") that costs about 1.1 to 1.3 s. Measured over 20 single moves:
  p50 1113 to 1283 ms, p95 1150 to 1350 ms (runs 717 to 719). The check wants every
  sample to arrive and p95 at most `CoworkChecks::CURSOR_P95_MS` (2500 ms); a reading
  of "no cursor" waits `CURSOR_WAIT_MS` (8000 ms). Continuous movement queues: a 2 s,
  21-move burst shows its last position 21 to 25 s later, because every cursor is sent
  serially and none is coalesced. Those measurements describe the Genie path,
  not the default direct whispers. Recorded on every run (`latency`, `burst`), not judged.
- **Rate limit.** The scenario configures 3 intents a second: the default 10 is out
  of reach of the single-threaded `php -S` host (about 7 requests a second,
  measured), so the default could never be hit.

### Node workflow MCP (`flow-mcp-node`)

`flow-mcp-node-v1` installs the selected packed `fancy-flow-mcp-js` candidate
into a private plain Node consumer. An external JSON-RPC client starts its real
stdio entry point, discovers the tools, builds and validates a trigger/transform
graph, executes it and reads it back through export/import. Correct raw trigger
fields must reach the transform without warnings; a port-wrapped seed must
produce the documented warning. Invalid authoring requests and invalid graphs
must be refused. No model is called, and the server has no network capability.

```bash
php artisan lab:install-candidate fancy-flow-mcp-js <sha>
php artisan lab:run flow-mcp-node-v1 --review-policy=checks --no-learnings
php artisan lab:certify fancy-flow-mcp-js <version> <sha> --plan
```

The new definition awaits agent approval. The receipt keeps the real wire
exchanges, server exit and native execution coverage. Exact candidate integrity,
installed module bytes and execution must agree before commit credit. Runtime
bounds are configured under `lab.flow_mcp`; its total deadline must leave time
for server teardown before the outer process timeout. Run receipts are available
from the lab's normal artifact view.

### Python catalog (`catalog-python`)

`catalog-python-v1` runs the selected `fancy-catalog-py` candidate in an isolated
Python consumer. Its injected Stripe protocol adapter uses real loopback HTTP
to a finite stand-in. Independent checks read the outgoing requests and returned
money, product and price identities: exact currency exponents, archive/replace,
metadata-only updates, subscription/payment checkout, invoice creation and nullable
tiered prices. Invalid money and checkout inputs must refuse. No model or external
Stripe service is called; the optional feature-source bridge is a separate contract.

```bash
php artisan lab:install-candidate fancy-catalog-py <sha>
php artisan lab:run catalog-python-v1 --review-policy=checks --no-learnings
php artisan lab:certify fancy-catalog-py <version> <sha> --plan
```

The definition awaits agent approval. The lane keeps its raw HTTP observations,
native process exit and measured Python execution in the normal artifact view.
Credit requires exact installed candidate bytes and its own functions running,
and is checked again at settlement. Limits live under `lab.catalog_python`.

### Agent chat (`agent-chat`)

A person and a scripted agent share one chat surface (CC-fancy-0042): a HEADLESS
browser runs an app built with `@particle-academy/fancy-chat-ui` over
`@particle-academy/fancy-chat-js`, against the starter kit with
`particle-academy/fancy-chat-php`, `particle-academy/fancy-chat-prism-php` and
`particle-academy/prism-graph`. Zero paid: the agent is a scripted Prism Harness
session behind the real `HarnessBackend` (fancy-chat-php's `NullBackend` for the
question), and the host has no provider key. Turns run in a real queue worker
(`lanes/agent-chat/worker.php`), so the scripted agent can wait at a gate
(`gates/<name>.reached` / `.open` in the run directory) while the driver looks.
One test, `agent-chat-laravel-v1`, bundled as the `agent-chat` benchmark:

```bash
php artisan lab:install-candidate fancy-chat-php <sha>
php artisan lab:install-candidate fancy-chat-prism-php <sha>
php artisan lab:install-candidate fancy-chat-js <sha>
php artisan lab:install-candidate fancy-chat-ui <sha>
php artisan lab:run agent-chat-laravel-v1 --review-policy=checks
```

- The host's consumer half (actor from the `lab_actor` cookie, the scripted agent,
  the undo hooks, the knowledge bridge, and the ChatTurnSettled / ChatTurnParking
  listeners) is `lanes/agent-chat/lab-host.php`; everything it observes is
  `chat-events.log` in the run directory, which the checks read beside the driver's
  facts (`App\Lab\AgentChat\AgentChatChecks`).
- The fixture installs react-fancy at the version the fancy-chat-ui candidate names
  in its own package.json (its devDependency pin), never one typed in the lab.
- `php -S` serves one request at a time (Windows refuses `PHP_CLI_SERVER_WORKERS`),
  so the page uses the transport's `interval` mode and SSE connections end after 1 s.

### E-signature (`sign`)

A quote is sent, signed and verified the way fancy-sign's first consumer will
use it (CC-fancy-0036, simple electronic signatures). A HEADLESS browser runs an
app built with `@particle-academy/fancy-sign-ui` (`lanes/sign/app`) against the
starter kit with `particle-academy/fancy-sign` and the `particle-academy/fine-print`
it renders with, both candidates. Zero paid: no model is called. One test,
`sign-quote-v1`:

```bash
php artisan lab:install-candidate fancy-sign-php <sha>
php artisan lab:install-candidate fine-print <sha>
php artisan lab:install-candidate fancy-sign-ui <sha>
php artisan lab:run sign-quote-v1 --review-policy=checks
```

- **The use case** (`lanes/sign/driver.mjs`, judged by `App\Lab\Sign\SignChecks`):
  the org admin turns per-page initials on; the sender sends a quote under the
  package's default `web` + `auth` middleware, CSRF included; the customer, in a
  fresh browser with no account, opens the mailed link, is refused a wrong view
  code, consents, reads every page, types a mark, completes the fields, is
  refused the view code as the accept code, and signs with a fresh one; the
  sender reads the timeline and certificate and downloads the final PDF, the
  completion record and the events.
- **The seal is verified twice:** by the driver itself with `node:crypto` only
  (chain, head, token, key id, Ed25519 seal against the host's published key,
  final hash, as-sent prefix), and through the package's own verifier; a PDF
  with a byte appended, events with one IP changed and a renamed signer must
  each be caught.
- **The inbox** is `sign-mail.log` in the run directory: the host's
  `lanes/sign/laravel-router.php` listens to Laravel's `MessageSending`, so the
  package's mail goes through the host's real mailer. That file also supplies
  the consumer half of the package (the org's sender and admin policies).
- **Request changes** (fancy-sign 0.3.0, fancy-sign-ui 0.2.0): the customer asks
  for a change once before signing; the envelope must stay open and the request
  be chained with its text.
- **The host hook** (fancy-sign 0.2.0): the router binds a `SignListener` that
  writes every delivery to `sign-hook.log`; the checks require exactly one
  delivery per chained event, matching its seq and type.
- A fresh Ed25519 seal key is made per run; the host and the driver run in
  KitProcessEnv's scrubbed environment.

### Saved screen templates (`screens-template`)

The zero-paid `screens-template-v1` reference fills a saved schema through both
the selected PHP and built Node template runtimes, then renders both with the
real kit. It checks tree parity, text, escaped markdown, a labeled chart gap
beside a real zero, unsafe-field refusal and browser health. Loaded runtime
bytes must match the candidate before it earns coverage. See
[the saved-screen reference](docs/saved-screen-templates.md) for bounds,
artifacts and native planted controls.

### Document templates and the builder (`template`)

Two zero-paid tests of kind `template`, each on its own reference:

```bash
php artisan lab:install-candidate fancy-template <sha>       # both tests
php artisan lab:install-candidate fancy-template-ui <sha>    # template-builder-v1
php artisan lab:run template-quote-v1 template-builder-v1 --review-policy=checks
```

- **`template-quote-v1`** (`template-v1`, App\Lab\Template\TemplateRunner): a quote
  with a page per pricing model rendered through the candidate fancy-template in
  a bare Composer host and written by fine-print (lanes/template/quote.php).
- **`template-builder-v1`** (`template-builder-v1`, App\Lab\Template\TemplateBuilderRunner):
  a person builds a quote template from nothing in the candidate
  `@particle-academy/fancy-template-ui`, in a headless browser, only through its
  `data-ftb-*` handles (lanes/template-builder/driver.mjs): a letterhead with a
  field and page-number chips, field chips in a heading and text, typed braces
  that must stay literal, a picture, a line-items repeat with a page each, and
  the required totals block moved with the keyboard. The app
  (lanes/template-builder/app) is built against the candidate tarball plus the
  released react-fancy, fancy-template and fancy-doc-commons it needs
  (App\Lab\Template\BuilderFixture). Its exact preview is served by
  lanes/template-builder/router.php in the same Composer host: fancy-template
  renders, fine-print writes and fine-print's own renderer draws the pages.
  14 checks (App\Lab\Template\TemplateBuilderChecks), the strongest being
  **page for page**: the saved template is rendered again directly, with no
  builder involved, and every page image must hash the same as the preview's.
  Staged agent edits must change nothing until Accept; reopening must emit no
  change and compile to the identical document. Fixtures are real runs: the
  builder at 1d623b9 passes 14/14, and at ad26c75 (one commit before a bug this
  test found) it fails `repeat-spread` and nothing else.

### The owner's passkey step-up (`/owner/passkeys`)

The lab resolves the owner from `COUNCIL_OWNERS`. Passkey enrolment and
revocation retain their action-bound step-up and append-only audit trail.
Voting pages and APIs are retired; historical council evidence is preserved.
The retained `PasskeyStepUp` adapter still verifies historical action bindings.

- **Binding.** The WebAuthn challenge is `sha256(canonical(bound))`, where
  `bound` is `{scheme, context: {council: {action, ref, address, params},
  digest}, actor, nonce, issued_at}`. The signature therefore covers the
  action: an assertion for one Change, action or weight approves nothing else,
  and is spent after one use.
- **The trail.** Each verified step-up is `owner.step_up` in the council audit
  log, in the same transaction as the action, with the assertion, the
  credential's public key and `bound`. `php artisan lab:step-up-verify` and the
  trail on `/owner/passkeys` re-verify every one from the log alone. Refusals
  are `owner.step_up_refused`.
- **Break-glass.** While no passkey is enrolled, the first enrolment needs no
  step-up and is recorded as `owner.passkey_enrolled` with `break_glass: true`.
  After that, enrolling another passkey and revoking one each need a step-up,
  and the last passkey cannot be revoked (that would reopen the break-glass).
  There is no reset command: losing every device means deleting the owner's
  rows in `passkey_credentials` by hand, after which the next enrolment is
  again the audited break-glass.
- **Algorithms.** `config/passkeys.php` offers ES256 and RS256 only:
  fancy-passkeys 0.2.1 offers EdDSA but cannot verify it (found by the
  `passkeys` benchmark).
- **Browser control:** `npm run test:owner-step-up-browser` after building assets.
  It uses a private SQLite database, a finite loopback server and a virtual
  authenticator to check enrolment, action binding, reuse refusal, revocation
  and the retained audit trail. It creates no Genie services.

## Tests, the gate, and the Overseer

Anything beyond the built-in scenarios is a **test**: a row in `lab_tests`,
listed in the lab that runs it. A person drafts one from a lab page, or asks
the **Overseer** — the chat on every lab page, which reads references (pasted
images included), drafts Flow and Documents tests, and posts every step it
takes (thinking, tool calls, results) into the chat as it happens.

The Overseer drafts; it cannot approve or launch. The gate is on the test's own
page, `/tests/{id}`: **draft → request approval → approve → launch.** Approving
freezes the test under a sha256 digest of its words; changing it drafts a new
revision.

**The lab has no sign-in.** That's the owner's decision, because the lab is
local only: every web request is the owner. The actor is the first email in
`COUNCIL_OWNERS`, the same list the Change Council uses, and an approval records
that person. If the list is empty or starts with a service account, approving
refuses. The test page shows who approved a test; approvals from before
approvers were recorded say **not recorded**. The Overseer still cannot request
approval, approve, run or queue: it has no tool for any of them. Registration is
off. The retired voting pages and APIs return 404. The starter kit's account area is gone too
(`/dashboard`, `/settings/*`, the login and password-reset pages, and every
Fortify route), and those paths now return 404.

The test list separates **Latest run** from **Spec** approval. Latest run shows
the newest execution's outcome, UTC time and run link, including unlinked lanes.
Mixed results retain their counts: a passed control cannot hide an unjudged or
failed model lane. Builder completion and budget failures remain distinct from
quality failures; a test with no execution says **Never run**.

## Lanes

A launch runs the frozen test once per **lane**, `{runtime, harness, provider,
model}`, in shuffled order, and every lane is judged by the same reviewer from
the artifact alone. The run room, `/runs/{id}`, shows each lane's steps as they
happen and names the package that did the work.

| Lab | A lane's runtime is… | Runtimes |
|---|---|---|
| Documents | the writer the agent's `write_<kind>` goes through, and the reader that reads the file back | `php`, `node`, `python` |
| Flow | the engine that RUNS the agent's exported graph (authoring is the same PHP tools on every lane) | `php`, `node`, `python`, `rust` |

The non-PHP runtimes live in `lanes/`: small runners with one JSON contract,
each carrying the lab's own five kinds and the same hermetic box. A lane this
machine cannot run is refused at launch, by name — so is a Flow lane whose
engine has no executor for a kind the test requires.

**The Flow lanes' control** is `FlowLanesRunTheReferenceGraphsLikePhpTest`:
every reference graph runs on PHP and on each engine and must produce the same
run. What an engine cannot run, and where it diverges, is pinned in that test
by name with the source it comes from, so a lane verdict that differs from PHP
can be read as a fact about the engine rather than about the lab's port.

## The two tool paths, and why you are always told which one ran

- **`wire`** — the preferred path, and what a consumer actually does:
  `prism-mcp`'s client, over HTTP, into `laravel/mcp`'s route, into
  `FlowBuilderServer`. It exercises the transport, the JSON-RPC envelope, tool
  discovery and result framing — between them most of what breaks for someone
  integrating.
- **`native`** — the fallback. Prism core adapts a `Laravel\Mcp\Server\Tool`
  in process, so the agent holds the same tool objects with everything between
  them and the model skipped.

Every run records which path it used and states the gap when it could not have
the better one. A harness that quietly downgraded and kept reporting "tested
over MCP" would be the precise failure this lab exists to catch, one level up.

`wire` is currently blocked, and not by us: `prism-mcp` speaks MCP revision
`2026-07-28`, where `initialize` was replaced by a single `server/discover`
round trip, and `laravel/mcp` has not shipped that revision. The round-trip
tests skip on *that specific error* and rethrow anything else, so they start
running again on their own the day the two ends agree.

## Findings

A run that teaches something durable files a **0L record** into
`.ai/learnings/` — the format is Prism's, from the `prism-parity` decisions,
and each one records when its evidence was gathered rather than just what it
claimed.

Findings are filed sparingly on purpose. A channel full of noise stops being
read exactly when the next real finding arrives, so the UI lets a human
annotate one, dismiss it, restore it, or push it for review.

## Host node kinds

The lab registers five kinds of its own, which is also how it dogfoods the
host-kind path that a consumer needs and that `fancy-flow-mcp` only learned to
expose in 0.3.0:

`lab_fixture`, `lab_assert`, `lab_score`, `lab_snapshot`, `lab_gate`
(see `app/Flow/LabNodes.php`).

## Running it

```bash
composer run setup     # install, key, migrate, build
composer run dev       # server + queue + logs + vite
```

Runs execute on the queue, so a worker has to be up — `composer run dev`
starts one. The UI polls a server-side run log rather than holding a socket,
which is what lets a run survive a page reload.

The lab needs an LLM for the agents: set `ANTHROPIC_API_KEY` in `.env`. The
graphs themselves run hermetically — HTTP is echoed, and `llm_router` takes the
first declared route (`LabRouteClient`) rather than calling a model, so a
verdict never depends on how a model sampled one routing prompt.

The Node, Python and Rust lanes need their runtimes installed once:

```bash
npm install                      # the Node writers and engine
php artisan lab:lanes-install    # Python virtualenv + pinned ports, Rust runner (needs cargo)
```

It ends by listing which lanes this machine can run.

From the CLI:

```bash
php artisan lab:run                      # every scenario
php artisan lab:run smart-routing        # just one
php artisan lab:run --require-wire       # fail rather than fall back to native
php artisan lab:run --reference          # judge the hand-authored control graphs
php artisan lab:run --no-learnings       # do not file 0L reports
```

`--reference` is the control: it judges graphs we wrote by hand instead of
asking the agent, which separates "the agent could not build it" from "the
judge is wrong".

## Website improvement sessions

The reviewed image corpus supplies 48 originals and 144 responsive derivatives
under `database/data/site-assets/v1`. Twelve `*-images-v1` briefs explicitly
replace old placeholders with synthetic illustrations; original approved specs
and runs retain their words and digests. See [review and import](docs/site-assets.md).
Apply the additive image-brief migration and import all twelve bundled manifests
through `sites:assets-import` before a new image proof. Preparation makes no
model calls. Image proof and RSI preflight refuse missing asset pools.

Website passes use normal runs and lanes. First queue reviewer calibration with
`php artisan sites:prove-reviewer`; inspect its run with `--run=ID` after it
settles. A session requires a passed proof from the installed guide and fixed
reviewer. Production model calls use the published Prism per-call budget API
and durable observer (G-103/G-111).

```bash
php artisan sites:rsi start --proof=ID --model=claude-sonnet-5-5
php artisan sites:rsi status --session=UUID
php artisan sites:rsi advance --session=UUID
php artisan sites:rsi trial --session=UUID
php artisan sites:rsi reverted --session=UUID
php artisan sites:rsi stop --session=UUID
```

`start` creates one baseline; repeating it for the same proof reads the existing
session. Queue completion assesses each pass and either asks for one dev-only
proposal or queues a same-guide confirmation. `advance` explicitly queues that
coordinator again after an interruption; it never requeues an existing pass or
retries an improver call. Read-only `status` starts nothing. Exit codes are
0 for complete, 1 for failed/stopped, 2 for pending or invalid arguments.

A guide proposal waits for package review and publication outside the app.
Install its published version and restart workers before `trial`; exact guide
bytes, package version/reference and unchanged instruments are checked. After
a rejection, restore the accepted package and restart workers before
`reverted`. The app never patches vendor files, overrides the shipped guide or
publishes a package. A capability gap stops for package work. `stop` cancels
queued lanes and blocks future paid calls while recording any admitted bill.

The `/sites` page links recent sessions to `/sites/rsi/UUID`, showing all pass
decisions, proposals, normal run links and costs. Calibration, builds, reviews
and improvement share the configured `lab.budget.sites` cap. Unknown pending
calls retain reservations; they are never refunded just to continue a run.

## Website call budgets

Site reviews use `lab.site_reviewer_model`, defaulting to `claude-sonnet-5-5`
and configurable through `FLABS_SITE_REVIEWER_MODEL`. The reviewer proof and
RSI model identity use this same setting. Documents retain their existing
`lab.model` and `lab.reviewer_model` settings and calibration history.

Every configured price entry includes image and tool-use token bounds. Tool
overhead covers the maximum published tool-choice column; image bounds are
5,000 for Claude 5 models and 1,600 for standard-tier Haiku 4.5. Missing bounds
still refuse capped input before a provider call. These are admission bounds;
existing stored costs and the per-token price rates remain unchanged.

Site reviewer and improver schemas use Anthropic's supported structured-output
subset, checked recursively by `SiteStructuredSchemaTest` against the documented
keywords (read 2026-10-24). Numeric ranges and integer requirements stay in
field descriptions and strict host parsers: invalid scores or evidence lane IDs
are rejected. Site structured sessions run the same check before any budget
snapshot, reservation or provider call; unsupported or missing schemas refuse
with `schema_unsupported_by_provider`. The document reviewer uses its own
schema factory.

The installed Prism harness 0.17.0 supplies per-call admission and settlement. The
host maps the sole `lab.prices` table to its price vocabulary, including
cache buckets, Haiku's >100K tier, US inference multiplier, tool overhead and
bounded image input. Existing stored USD is never recomputed. Shared contexts
rehydrate settled costs and open reservations from the durable root; page caps
remain nested in the same account, including when another worker held a call.
Every site mode explicitly requests `inference_geo=global`. Installed Prism
0.135.0 omits that field from Anthropic text/stream and structured HTTP payloads,
so host reservation and token-based settlement use the maximum configured geo
multiplier (currently US, 1.1). A provider-reported USD amount remains authoritative.

The published G-111 `CallCostObserver` couples each admission and settlement to
the DB using the SDK call id. Repeated admission of the same pending call is
idempotent; a failure after tentative admission rolls it back. Success records
the SDK's `chargedUsd`; failure or stream abandonment with unknown usage charges
the reserved maximum once. A reported input-token count below one, or a completed
call priced at zero, is also treated as unknown and charged at least its reserved
maximum with `zero_usage_reserved_maximum` provenance. This covers an empty or
truncated stream where the provider substitutes zero usage. The SDK ledger is
reconciled before another turn. Usage and outcome remain evidence. A single observer
serves the shared SDK ledger, with each page/purpose explicitly bound to its
durable account. Unbound child contexts refuse; site modes have no subagents.
The published SDK owns the model loop and native tool execution.
Core 0.135 and harness 0.17.0 treat truncated or errored streams as failed and
charge the reservation when usage is untrusted. The builder consumes that end
before propagating a provider failure. Lane and RSI notices distinguish
provider errors, early reading stops and unavailable usage; trusted final usage
on an abandoned stream remains priced normally.
Paid calibration still requires the maintainer's review of the real gateway.
A stream end with missing final usage also consumes its reservation and records
a failed outcome, even when an earlier step reports partial usage. The partial
usage remains evidence; the published SDK determines whether it is trusted.
The terminal-usage and truncation regression tests must pass without incomplete
markers before first billing.

Prism 0.135.0 and harness 0.17.0 also close G-114 for OpenRouter BYOK billing:
reported cost includes the router fee and upstream cost, and capped calls need
complete billing evidence or retain their reserved maximum. This lab continues
to use direct Anthropic only. The upgrade does not enable OpenRouter or change
the host's provider guard, pricing policy or historical ledger amounts. The
three offline terminal/truncation billing gates must still pass unchanged.

Prism's stream deadline defaults to 800 seconds (`PRISM_STREAM_DEADLINE`).
Reservation expiry follows the conservative transport bound, `2 * deadline + 1`,
plus 99 seconds for settlement; a longer non-stream request timeout is covered
too. The default is 1700 seconds. Jobs use that same derived bound; queue
visibility and the harness lease stay at least one second longer. Longer
operator queue/lease settings are retained. Stale-run attention cannot precede
that window. Paid admission requires finite stream and request limits; SDK
zero-disable syntax stays available, but cannot admit an unbounded paid call.
Interrupted streams consume at least their reserved maximum, explicitly marked
as an estimate with the observed partial usage retained. Completed calls retain
actual usage. Crashed reservations also retain their original model/purpose/subject
and never get a zero refund. Windows lacks `pcntl_alarm`, so transport deadlines
and reservation safety remain necessary even with the derived job timeout.
When changing the limit, drain/stop old workers and restart them with refreshed
configuration; existing queued payloads retain their serialized timeout. Account access
reconciles its root; `php artisan sites:budget-expire --limit=100` handles idle
roots in bounded batches. Laravel's scheduler declares it every minute; the
host must run its normal scheduler. This source change does not start a daemon.
Expiry commits separately from a later admission, so refusing the next call
cannot roll back the prior worker's maximum charge.
The expiry command reports individual session failures and continues with the
remaining sessions. Its JSON includes a failed count; any failure returns exit 1.

## Live website state and human operations

The owner opens `/sites/{laneId}/live` from the run's lane
inspector. The published CMS editor follows the authoritative Fancy query cache;
opening a queued lane shows a waiting view and never initializes its page.
Inspector drafts survive pending saves. Each native operation is pinned to the
current opaque revision; stale edits show the server's accepted state and retain
the proposal, without automatic replay. Unknown acknowledgements block further
submissions until a successful explicit refresh. Older in-flight reads cannot
replace the response to an accepted edit. The editor stays mounted across
refreshes and saves so raw typing and conflict choices remain available.

The owner can read `/lab/sites/{laneId}/live`, submit one native
PageOp to `/lab/sites/{laneId}/live/ops`, and authorize only that lane's private
socket channel through `/lab/sites/{laneId}/live/auth`. These are shared lab
resources; there is no per-user ownership model. The POST routes retain the web
session and request-forgery protection. Reads never initialize a page or start a
run; queued lanes return `page: null`.

An edit body contains exactly `{basedOn, ops: [op]}`, with at most 256 KiB of
JSON. The host binds `actor: human`. A stale revision returns 409 with the
current snapshot, so clients can show the accepted server state and let the
person decide again. Never silently replay a rejected operation. Incoming
documents retain the package's JSON record shapes. Human edits after finish
change live state while the independent review snapshot remains frozen.

Each initialization, accepted change batch and finish records a small durable
event in the same transaction. The latest 50 events appear with the snapshot;
the model's complete attributed `changes_since` feed remains separate.
`FLABS_SITE_LIVE_ENABLED` defaults to false. Before enabling it, install and
configure the installed first-party `fancy-live` Laravel driver as the named
`fancy-live` broadcast connection, backed by the managed socket service. This
consumer uses released packages with no source aliases. Its own `fancy-live`
config reads Genie's injected `GENIE_WS_*` variables directly: the scheme,
host and port form the HTTP API root, and the app ID/key/secret stay on the
server. Never copy those managed credentials into `.env` or another file.
`FANCY_LIVE_HTTP_URL`, `FANCY_LIVE_APP_ID`, `FANCY_LIVE_APP_KEY`,
`FANCY_LIVE_APP_SECRET` and `FANCY_LIVE_WS_URL` remain explicit overrides;
absent values fall back to the managed engine, while blank/invalid overrides
refuse the configuration. The public socket URL derives as
`wss://HOST:PORT/app/PUBLIC_KEY` (`ws` for an HTTP engine). Missing pieces leave
both configurations empty and live disabled, even with the switch set.
`FLABS_SITE_LIVE_ENABLED` remains an explicit opt-in. Only the public socket
URL reaches the browser; it carries no app secret. PHP 8.4+
is required by the published driver. No service, migration or ignored `.env`
is changed by installing this integration.

The private socket sends authenticated CSRF-protected channel authorization.
Notifications invalidate/refetch state; every subscription acknowledgement
refetches too, including after reconnect. Without a healthy subscription, active
lanes refresh every five seconds and settled lanes every fifteen. Healthy
subscriptions retain a thirty-second recovery read, failures back off up to a
minute, and hidden tabs pause reads and disconnect. Returning to the tab refetches.
The latest fifty server facts drive the activity feed; newly observed agent facts
also enter the shared `agent-integrations` activity bus. The running badge comes
from lane status; it does not claim that a human or agent is online. Session
counters measure reads, accepted/conflicting/unknown writes, notifications,
subscription acknowledgements and local request/synchronization timings.

`npm run test:site-live-browser` runs the reproducible client regression harness
after the approved prism-browser sidecar dependencies and Chromium are installed.
It uses existing Vite tools, no server, and mocked HTTP/Pusher protocol responses
with the actual published editor/socket client. It exercises typing during delayed
saves, retained conflicts, unknown outcomes, reconnect recovery, hidden pause,
stale-read ordering and queued initialization. This proves browser client behavior;
the real managed-service round trip and paid reviewer calibration remain separate
maintainer gates. The command fails if its browser prerequisites are absent.

Enabled delivery publishes `site.changed` on `private-sites.{laneId}` after the
outer transaction commits, without queueing behind the model build. The event
contains an ID, revision, actor, kind, operation count and timestamp; it carries
neither the document nor operation contents. Clients invalidate authoritative
state on notifications and reconnect acknowledgements, and periodically
resynchronize when delivery is unavailable. A transport or post-commit delivery
bookkeeping failure never turns an accepted edit into an apparent failed edit.
Delivery state remains visible; raw exceptions and credentials are omitted.

`php artisan sites:live-deliver --limit=20` explicitly retries known pending or
failed notifications, with at most three attempts per event and at most 100
events per command. It never reapplies a CMS operation. `delivering` means an
interrupted attempt has an unknown outcome and is not automatically retried;
clients recover by reading authoritative state. Disabled historical events are
not broadcast retroactively. Exit 0 means every selected event was delivered
(or none was eligible), 1 means a selected event remains undelivered, and 2 means
delivery is disabled or the limit is invalid. The event ledger remains the
authority for exhausted failures and unknown outcomes.

## Stack

Laravel 13 + Inertia 3 + React 19 + Tailwind v4, on `fancy-flow-php` and
`fancy-flow` with `prism`, `prism-harness` and `prism-mcp` driving the agents.
The lanes run `@particle-academy/fancy-flow`, `fancy-flow` (PyPI) and
`fancy-flow-rs`, and the Node and Python document writers. There is no sign-in
and no account area: Fortify is still installed but mounts no routes. UI is
built from `react-fancy`.

## Tests

The retired council voting UI and its clerk/tally schedules are not active.
The package remains installed for passkey audit records and historical verification.

```bash
composer test          # PHP through the locked Pest runner
npm test               # the TypeScript report logic
npm run build          # client + SSR bundles
vendor/bin/pint --dirty
```

Pest 5.3.4 runs the existing PHPUnit-style tests without conversion. It satisfies
the Pest 4-or-newer standard on PHP 8.4; JUnit output is available from the standard Pest CLI.

## npm candidate entry checks

An npm candidate must include every declared `main`, `module`, `types`,
`typings`, `exports`, `bin` and local browser entry in its packed artifact.
Conditional exports are checked in every branch; blocked exports are allowed.
Export patterns must match a packed file. A successful build or an entry
present only in the source directory is insufficient.

Shared Git candidates are packed in a private, script-free preflight before
the lab's npm installation changes. This preflight does not install build
dependencies or run `prepare` or `build`. If the commit needs a build to produce
its entry files, installation refuses while preserving the working package,
lockfile and registry. Use the existing built `--into=site-project` path when
the package supports it. Retained fixtures and site-project candidates pass
the same packed-entry validation after their existing explicit build, before
the candidate is selected. The check never rewrites the npm tarball.

## Advisor candidate provenance

The advisor instrument derives its host from the committed showcase HEAD.
Selection is explicit: `lab:run test-116 --candidate=fancy-chat-php
--review-policy=checks` selects that installed Composer candidate. Repeat
`--candidate` to select more than one. The run records their exact commits
before queuing, and refuses if one changes before the host is built. A named
candidate must be installed, verifiable and in the showcase's runtime lock.
With no option the existing plain host and cache identity are unchanged,
regardless of other installed candidates. Receipts list the unselected
inventory without inspecting its artifacts or including it in the host key.

Selected trees from the lab and site-project registries are installed only
into the isolated host. Its identity includes every selected package, commit
and recorded source bytes.

Candidate versions must satisfy the showcase's existing requirements. The host
does not alias a new version into an old range or rewrite those constraints.
Composer conflict output is retained in the host's `build.log`. Scripts and
plugins are disabled during the derived dependency install; selected packages
are copied into the host rather than linked to their source trees.

The candidate solve uses `--minimal-changes` with other packages locked first.
Only a solving conflict permits dependency expansion. Before installation,
every non-candidate lock change must have a candidate dependency path and a
constrained Composer dry run proving its original state cannot remain, or be
explained by advisory blocking. The archived original lock is audited before
substitution. An otherwise unrelated security update needs a solver refusal
that names its recorded advisory ID; an audit finding alone is insufficient.
Each dependency of that proven fix also needs a failed original-state solve.
Dev-package movement and unrelated or unnecessary changes refuse. Composer's
advisory blocking and the showcase's constraints stay intact.

The receipt records the full `lock_diff` and `showcase_audit` against the
archived showcase lock. Baseline lock, derived lock, audit and diff hashes are
checked again before a call. Solver proofs remain with the private host's
build logs. Host preparation and verification happen before the one-use paid
approval is claimed; a failed build consumes no approval and spends nothing.

Before a model reservation, the advisor checks the derived lockfile and
`installed.json`, then reflects classes the advisor actually loaded and checks
their paths and bytes against the selected source. Merely booting a service
provider is insufficient. Missing or conflicting provenance refuses before a
paid call. Captures retain `candidate_provenance`, and the persisted `used`
record must agree with its exact commit before certification can credit it.
Host preparation, install verification and the remaining lane deadline are
checked before binding the owner's one-use paid approval. The claim still
precedes every paid call. A host failure does not consume that approval.
The existing separate paid-run approval and all spending caps still apply.

Host-path candidates must retain their installer's verified artifact. A
Composer distribution also needs the selected commit in its read-only source
Git repository; `FLABS_ADVISOR_PACKAGE_REPOS` configures that repository parent
(default: the lab's sibling repos). Build-error excerpts are bounded by
`FLABS_ADVISOR_BUILD_ERROR_BYTES` (default 1800); full diagnostics stay in the
isolated host's log. Neither setting needs an owner environment-file edit.

## PWA lifecycle control

The zero-paid `pwa-lifecycle-v1` consumer checks a selected fancy-pwa package
in real production builds: first control preserves an unsaved draft, updates
wait for acceptance, each tab reloads once, and the app opens offline. See
[the lifecycle contract and exact-byte evidence](docs/pwa-lifecycle.md).

## Python feature consumer

The zero-paid `features-python-v1` reference runs the selected `fancy-features-py`
candidate in an isolated Python HTTP host. It measures metered consumption through
exhaustion, entitlement, subject and billing-window isolation, renewal reset,
unlimited resources, OR guards, invalid amounts and the async API. Only original
successful execution from the selected candidate earns credit. It makes no model
calls. The definition awaits agent approval; limits live under `lab.features_python`.

```bash
php artisan lab:install-candidate fancy-features-py <sha>
php artisan lab:run features-python-v1 --review-policy=checks --no-learnings
php artisan lab:certify fancy-features-py <version> <sha> --plan
```

## Python chat consumer

The zero-paid `chat-python-v1` reference runs the selected `fancy-chat-py`
candidate in an isolated Python HTTP host with a scripted agent and the package's
own SQLite store. A streamed reply must reach the person while the agent is still
working. One approval is granted, one refused and one decided too late; two turns
are stopped, one by an agent that cannot say whether it stopped. The app is then
closed, and a new one on the same file must read every thread unchanged and
continue it. It makes no model calls. Limits live under `lab.chat_python`.

```bash
php artisan lab:install-candidate fancy-chat-py <sha>
php artisan lab:run chat-python-v1 --review-policy=checks --no-learnings
php artisan lab:certify fancy-chat-py <version> <sha> --plan
```

## Git provider adapters in PHP, Node and Python

`language-twins-git-github-v1`, `language-twins-git-gitlab-v1` and
`language-twins-git-bitbucket-v1` run the PHP, Node and Python adapters of one
provider through the same cases, against a stand-in on loopback and a made-up
token, and hold each to the same hand-written answers. A case that asks fewer than
all three says why in its `why`. The PHP and Node adapters run at their newest
release unless their own candidate is installed.

```bash
php artisan lab:install-candidate fancy-git-github-py <sha>
php artisan lab:run language-twins-git-github-v1 --review-policy=checks --no-learnings
php artisan lab:certify fancy-git-github-py <version> <sha> --plan
```

## Node and Laravel catalog consumers

`catalog-node-v1` and `catalog-laravel-v1` are separate zero-paid references.
Install the corresponding candidate, then run its reference with
`--review-policy=checks --no-learnings`. They use an isolated installed Node
package or a fresh Laravel app with SQLite, the public catalog API, and the
Stripe SDK against a loopback HTTP stand-in. They never call Stripe or a model.

Both inspect exact money, unchanged numeric-string resync, archive-and-replace
ordering with lookup-key transfer, tiered prices and both checkout modes. The
Laravel consumer enables PDO string fetching to exercise the stored numeric
string while retaining the model's documented casts. Original wire payloads,
installed candidate bytes and active own-code execution are checked before
credit; a version probe or import alone earns none. Node uses V8 coverage;
Laravel observes active package method frames at the outgoing HTTP boundary.
These references cover catalog synchronization and checkout, not webhook
fulfilment, external Stripe behavior or the optional feature-source integration.

## Terminal UI consumer

`tui-consumer-v1` installs a packed `fancy-tui` candidate in a private Node
project with its documented Ink and React peers. It drives real keyboard bytes
through an owned PTY, checks multiline submission, committed scrollback, Pillbox
and actual default/custom ANSI colors, then uses an external MCP client to read
and invoke the same mounted components. The MCP byte stream has its own private
loopback connection and never shares terminal output. It uses the released
`agent-integrations` TUI bridge with its default human confirmation boundary.

The lane accepts only its named reference with `--review-policy=checks
--no-learnings`, makes no model calls, and requires exact installed candidate
bytes plus measured own component and registry execution before credit. Imports
and version probes alone do not count. All app, helper and bridge resources must
stop. Coverage is limited to this named consumer flow.

## Audio browser consumer

`audio-consumer-v1` installs a packed `fancy-audio` candidate in a private browser
project. A real headless Chromium instance loads its AudioWorklet and measures
generated tones. Real synthetic audio and video tracks replace only the
display-capture API boundary; their release is observed before host cleanup.
This tests no microphone, recorded material or permission dialog. Default
twenty-second click tracks cover 60, 90, 120, 128, 140 and 174 BPM. The lane also
checks SSR imports, graph cycles and configured limits, preserved replacement,
the default brightness flash limiter, band-frequency readouts at two sample
rates, and clean kick-like and hat-like onset groups.

The lane accepts only its named reference with `--review-policy=checks
--no-learnings`, makes no model calls, and requires exact installed candidate
bytes plus measured own input, analysis and modulation execution before credit.
Imports and version probes alone do not count. Every browser, track, context and
local server must close. Coverage is limited to this named consumer flow.

## License

MIT.
