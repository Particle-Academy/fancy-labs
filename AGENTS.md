# flabs — agent guide

**This is not the Fancy Dev Kit Laravel starter kit.** It was scaffolded from it and
has become its own application: the lab at `flabs.gen`, whose whole surface is
the thing it exists for. If you want the starter kit it lives in
[`fancy-starter-kit`](https://github.com/Particle-Academy/fancy-starter-kit).

The stack it inherited from that scaffold, which is still accurate:

- Laravel 13 and PHP 8.4+
- Inertia 3 with React 19 and TypeScript
- Tailwind CSS 4 and Vite
- Fancy Dev Kit (`react-fancy`, `fancy-inertia`, and `fancy-query`)
- Laravel Fortify, installed but mounting no routes: the lab has no sign-in, and
  every request acts as the owner (`ActAsTheLabOwner`)

## Build with Fancy Dev Kit

- Prefer components from `@particle-academy/react-fancy` before creating an
  application-local primitive.
- Use `Button` or `ButtonColor`; `Action` is retired and remains only as a
  deprecated compatibility alias.
- Keep application pages in `resources/js/Pages`, reusable layouts in
  `resources/js/layouts`, and application-specific components in
  `resources/js/components`.
- Use `setupFancyApp` for the browser entry and `createFancyServer` for SSR so
  both entry points share the same provider tree.
- Use `fancy-query` for server state and Inertia hydration. Do not duplicate
  server data into a second application-local cache.
- Keep Tailwind styling token-driven. Extend the existing Tailwind v4 theme
  instead of introducing a parallel design system.

## Interactive component contract

Every stateful or interactive surface should be usable by both people and
agents:

- expose controlled state through `value` and `onChange`;
- give interactive elements stable IDs or explicit selector props;
- accept JSON-friendly data rather than requiring dynamic React children;
- keep mutations observable and suitable for an MCP bridge;
- stage destructive or prominent changes when human confirmation is useful.

Purely visual components only need a clear, typed authoring API.

## Commands

```bash
composer run setup
composer run dev
composer test
npm run build
vendor/bin/pint --dirty
```

`npm run build` produces both client and SSR bundles. Keep SSR-safe code in
shared modules and isolate browser-only APIs behind client boundaries.

## Adding Fancy components

Use the registry-backed CLI rather than copying components from package source:

```bash
npx fancy-cli@latest add <component>
```

Browse the available packages and components at
https://ui.particle.academy/packages.

## Maintainer changes

Read [CONTRIBUTING.md](CONTRIBUTING.md) before changing the application.

For transitive `fancy-file-commons`, `fancy-doc-commons` and `fancy-auto-common`
cores, plain `lab:install-candidate <repo> <sha>` retains a packed selection for
the existing agent-chat, job-board and template-builder consumers. Website
selections remain independent. Only measured execution from verified selected
bytes earns credit; `--restore` returns the exact predecessor. The job-board
consumer needs its retained candidate and refuses changed core dependencies.
See [candidate restoration](docs/candidate-restore.md).

For socket-server, WebSocket and Rust JSON candidates, use
`lab:install-candidate <repo> <sha>` and the existing reference lanes. Selected
artifacts run in isolated hosts; imports alone earn no credit. See
[candidate restoration](docs/candidate-restore.md) for compatible socket peers,
Rust driver invalidation, configuration and exact predecessor restoration.

The agent-chat reference accepts an optional `prism-graph` candidate through
`lab:install-candidate prism-graph <commit>`. It retains source privately and
builds an isolated host with that exact package. The normal `^0.4` requirement
still applies; a conflicting candidate or an unrelated lock change refuses.
If the source declares no version, add `--as=X.Y.Z` explicitly. Installation
refuses without it or if it disagrees with the source's own version. A graph
run recorded with one version cannot certify a different version.
Run the existing reference with `--review-policy=checks --no-learnings` for
zero model calls. The lane records the selected graph only after its store
executes the required database operations. Existing scoped knowledge checks
must pass for certification.
Use `--restore` to return to the exact previous selection, without re-resolving
shared dependencies. With no selection, the existing released host is used.

For the trading core reference, select `fancy-trading-js` with
`lab:install-candidate fancy-trading-js <commit>`, then run its approved
`trading-core-reference-v1` definition with `--review-policy=checks --no-learnings`.
It uses a private plain Node host and makes no model or network calls. The PHP
lane is the orchestrator. The report checks decimals, approval, cumulative order
state, timestamps and position arithmetic; it does not cover a venue, strategy,
the UI order book or general inverse-contract parity. The candidate must run its
own functions from the exact retained bytes. Imports, versions and dependency
closures earn no credit. `--restore` verifies and returns the exact predecessor
entry and artifact without reinstalling shared dependencies. Existing whole-kit
test requirements and paid-run policy are unchanged.

The FMS reference selects `laravel-feature-management-system` with
`lab:install-candidate <repo> <commit>`, then runs `fms-laravel-http-v1` with
`--review-policy=checks --no-learnings` after its definition is approved.
It uses a private Laravel host, two fixture subjects and an app-owned SQLite
usage table. Real feature middleware and quota decisions must execute the
selected package's own parent methods; imports and provider startup earn no
credit. Three serial writes exhaust the allowance without removing entitlement.
This is not sign-in, CSRF, billing, atomic `tryIncrement` or concurrency coverage.
Use `--restore` for exact predecessor restoration; shared dependencies are not
reinstalled. No model calls are made.

For Teachers-aid, install `teachers-aid <commit>` with `lab:install-candidate`,
then run the approved `teachers-aid-host-v1` test with
`--review-policy=checks --no-learnings`. A real Laravel/SQLite consumer uses a
scripted driver over loopback HTTP. Proposals wait for a separate explicit
review before application. Unfinished replies must not execute attached tools
or save a completed answer; earlier proposals remain pending. Old saved replies
without finish metadata stay ordinary. Credit requires the selected package's
own method and tool execution from verified bytes, original bounded receipts
and successful behavior; imports alone earn nothing. `--restore` returns the
exact predecessor. This reference covers neither providers nor production
authentication and makes no model calls.

The `chart-image-mail-v1` reference queues real mail in a private Laravel/SQLite
consumer. After its definition is approved, use `--review-policy=checks
--no-learnings`; it makes no model, browser or external mail calls. Select
fancy-cms and fine-print through their existing candidate routes before running
it. Only these two selections affect the host; an unselected package uses its
configured released version. Candidate constraints must support the chart-image
API. The worker's verified source bytes and the actual sent MIME, decoded PNG
bar ratios, missing line gap and refusal/table checks decide coverage. Imports
and dependency closures earn nothing. Open the PNGs and captured MIME on the
run page. Configure host versions, sizes, deadlines and checker bounds under
`lab.chart_mail` (`FLABS_CHART_MAIL_*`). Restore candidates through the usual
exact-restore path; do not edit a registry or shared vendor by hand.

## Editor browser reference

Select fancy-code with `lab:install-candidate fancy-code <commit> --into=site-project`.
After approval, run the `code-editor-browser-v1` reference with
`--review-policy=checks --no-learnings`. It uses an isolated built React consumer
and real keys in hosted Chromium and WebKit. The original selected tarball,
installed modules, bundle inputs and browser receipts must agree before credit.
Gutter coverage and alignment are measured against native textarea rows at five positions in 200,000-line files, with a 669.5 px panel and root CSS zoom 1/0.9/1.1. Zoomed WebKit uses 20,000 lines; beyond that native textarea rows are uneven and the larger zoomed case is explicitly not tested. The supported amendment keeps the original approved words, digest and runs, and asks for approval of the stronger revision.

Chromium also measures 20,000 syntax-coloured JavaScript lines at CSS zoom
1/0.9/1.1, at the start, middle and end. Actual text-range centres in every
complete visible row and both edges of each visible authored highlight band must be
within 2 CSS px of their native textarea row. Plain, missing or transparent
layers cannot pass. Row height comes from the textarea's zero-height scroll
extent, not computed line-height or another editor layer. The stronger revision
preserves the gutter revision's approval and runs. DOM traversal is bounded by
`lab.code_editor.max_colour_nodes` (`FLABS_CODE_EDITOR_MAX_COLOUR_NODES`).
Offscreen initial band estimates do not decide the verdict.
Visibility comes from drawn rectangles, before row labels are considered.
Unexpected visible text or bands and extra zoom cases fail. Partly clipped rows
are checked when drawn, while every complete visible row must contain text.

Firefox is explicitly not tested. Open/edit/undo timings for a 1 MiB plain-text
file are recorded as observations, without performance thresholds. Chromium also records renderer process memory before and after 100 Enters in an indented 1 MiB file, when the platform exposes it; WebKit reports this metric as unsupported. The reference
requires no provider keys and makes no model calls. Configure its operational
bounds under `lab.code_editor` (`FLABS_CODE_EDITOR_*`). Restore the site-project
selection through the existing exact-restore route.

Chart-mail reports include `version_floor_review`: newer configured or loaded
versions flag an API-floor review without refusing an otherwise compatible
candidate. MIME refusal mail rejects every image type, including unused parts.
Cutover scripts can use `App\Lab\Preservation\TableComparison`: cache and sessions
are compared only while the application is down; row mismatches name the table.

## Python PDF upload reference

Install `fine-print-py <commit>` with `lab:install-candidate`, then run the
approved `pdf-reader-python-v1` definition with `--review-policy=checks
--no-learnings`. It is a finite Python upload processor, not a web framework
or a PDF viewer. Runtime PHP-generated PDFs exercise text, word boxes, hidden
text notices, encrypted/damaged refusals and explicit bytes/path modes through
the documented Python APIs. The PHP expected values never reach the Python
consumer. Only successful checks and measured own-code execution from the
verified selected artifact earn credit; imports or released bytes do not.
The run page retains the generated inputs and original receipts. No model,
browser or external document is used. Restore through the existing exact
candidate-restore route. Operational bounds and the released PHP producer
version are configured under `lab.pdf_reader_python` (`FLABS_PDF_READER_*`).
