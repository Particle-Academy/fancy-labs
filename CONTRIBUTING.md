# Contributing to the lab

Read [AGENTS.md](AGENTS.md) for application usage and [README.md](README.md)
for the measured contracts. This repository is the lab application, separate
from the Laravel starter kit.

## Development environment

The supported development layout is the Fancy workspace envelope, with this
application registered at `repos/fancy-labs` and package repositories beside it.
Several consumer lanes build those sibling packages. A standalone clone can
inspect the source but does not supply that environment.

Keep each worktree's database, temporary files and evidence private to that
worktree. The database guard restricts unregistered clones to local SQLite;
never bypass it or point tests at a running application's database. Keep
provider credentials blank for tests and use fakes for model traffic.

Match the CI environment for the PHP suite: use a dummy `APP_KEY`,
`FANCY_FLOW_MCP_WEB_PATH=/mcp/flow`, `FLABS_REPORT_LAB_ERRORS=false` and
`FLABS_FILE_LEARNINGS=false`. On Windows, put the operating system's `tar`
ahead of Git's `tar` in the testing shell's `PATH`. Git Bash also needs
`MSYS2_ENV_CONV_EXCL=FANCY_FLOW_MCP_WEB_PATH` so it does not rewrite that URL
path. An HTTP 404 from the local MCP route is an environment failure, not a
passing test or a reason to change the test's timeout.

Install the committed dependency sets with `composer install` and
`npm ci --ignore-scripts`. Preserve candidate artifacts and the lockfiles unless
the change explicitly concerns them. See [candidate restoration](docs/candidate-restore.md)
before changing an installed candidate.

## Changes and verification

- Write a failing regression before changing behaviour. Preserve existing
  assertions, authored test definitions and historical evidence.
- Run focused tests while developing. Before handoff, run the strict serial
  PHP suite, Node tests, TypeScript, font types, Pint and both builds.
- The PHP command is `php vendor/bin/pest --compact --display-skipped
  --fail-on-warning --fail-on-risky`. Explain skips and retain failed receipts.
- Run `npm test`, `npx tsc --noEmit`, `npm run test:font-types`,
  `vendor/bin/pint --test` and `npm run build` as applicable. Check each command's
  exit code and write results to files without a pipe masking a failure.
- Finite checks use ordinary terminal commands with owned child processes and
  teardown. Do not register temporary sites, services, kept processes or flows.
- Paid runs need explicit approval bound to the intended run and its caps.
  Never use `lab:certify` as a probe: use `lab:certify --plan`.

Keep changes scoped by path. Do not commit another person's edits, local
deployment data, generated run notes, keys, credentials or test artifacts.
Do not add attribution trailers or generated-by lines to commits or handoffs.

The site inspector observes empty-submit validation before entering valid data.
Its deadline is `lab.kit_site.diagnostics.validation_timeout_ms`, default 5000,
configured with `FLABS_KIT_SITE_VALIDATION_TIMEOUT_MS`. It still requires visible
and accessible errors, no stored empty submission and one stored valid one.

## Publication and security

The flow observer adapts the verified Prism MCP 0.3.1 ResultGuard frame.
Before changing that dependency, review the installed guard's source and update
the adapter and its version refusal together. Regenerate the committed frame
fixtures with `php tests/Support/capture-prism-mcp-frames.php` from the reviewed
distribution, then run `FlowToolPayloadTest`, the wire round trips and the full
gate. Escaped body data is decoded once for observation; the original frame stays
unchanged in model history. Do not relax the unknown-version refusal to make an
unreviewed SDK resolve.

The source may be public while the running application remains a trusted local
management tool. Web requests deliberately act as the configured owner; do not
expose the management interface to an untrusted network.

Keep usage guidance in AGENTS.md and maintainer guidance here. CLAUDE.md is a Git
symlink to this file. Add consumer-facing changes to the current changelog entry.
Report security issues privately using [SECURITY.md](SECURITY.md).
