# The `laravel-host` lanes

Kind `laravel-host` (App\Lab\LaravelHost), builder `reference`, runtime
`php`, review policy `checks`. Zero paid: no model is called and no provider
key is read.

Owner decision 2026-11-19 (q_cd142dc2): build lab tests for four PHP packages
that no lab test covered, so the strict certificate gate can release them.
**One test per package**, so one package's defect never blocks another's
release:

| Test | Reference | Package (Composer) | Lane directory |
|---|---|---|---|
| `fancy-seo-host-v1` | `fancy-seo-v1` | `particle-academy/fancy-seo` | `lanes/laravel-host/fancy-seo` |
| `laravel-courses-host-v1` | `laravel-courses-v1` | `particle-academy/laravel-courses` | `lanes/laravel-host/laravel-courses` |
| `fancy-mlm-host-v1` | `fancy-mlm-v1` | `particle-academy/fancy-mlm` (repo `fancy-mlm-php`) | `lanes/laravel-host/fancy-mlm` |
| `fancy-live-host-v1` | `fancy-live-v1` | `particle-academy/fancy-live` | `lanes/laravel-host/fancy-live` |

The runner refuses a lane whose reference certifies a different package from
the test it belongs to.

## What runs

1. **The host.** `SidecarHost::forLaravelHost($repo)` builds the pinned
   starter kit, requires the candidate through a `path` repository, copies the
   committed overlay `lanes/laravel-host/<lane>/host/` over it and registers
   the overlay's one provider. The overlay is the half a consumer of that
   package writes, following its AGENTS.md. It is additive (the build fails if
   it would replace a starter-kit file), and its bytes are part of the host key.
   Each package builds under its own root (`storage/app/laravel-host/<lane>`),
   so building one never evicts another's host.
2. **The auxiliary server**, when the lane has `aux-server.php` (fancy-live's
   fake Pusher HTTP API). It records every request byte for byte; `{aux}` in
   the script's `env` is its URL.
3. **The live host.** The run's own SQLite file is migrated and seeded with
   the overlay's `LiveServeSeeder`, and the host is served with PHP's built-in
   server on the framework's `server.php`, from `public/` (never
   `artisan serve`, which drops `DB_*`; see `laravel-jobs-lane.md`). The
   script's `env` is applied to every host process.
4. **Visibility first.** `/up` must answer with the framework's health page,
   and the script's `visible.path` must contain `visible.contains` (seeded
   data), or every live step is `unknown`.
5. **The client leg.** `live.php` drives the served host over real HTTP with
   `lanes/laravel-host/common/client.php`: one cookie jar per visitor, the
   XSRF-TOKEN cookie sent back as `X-XSRF-TOKEN`, no redirect followed, and
   sign-in through the starter kit's own Fortify routes.
6. **The in-process leg.** `drive.php` runs inside the host with the
   recording autoloader, through `lanes/laravel-host/common/harness.php`: each
   scenario gets a fresh app on a fresh migrated in-memory database. The
   script's `inproc_env` applies to this leg only (`APP_ENV=testing`, as the
   host's own feature tests run).
7. **The checks.** `<Package>Checks` judges the capture. Coverage comes from
   what loaded; the package must be among it.

Drivers write observations, never verdicts, so every fixture can be re-judged
without a host.

## Discrimination

Every package's fixtures under `tests/Fixtures/laravel-host/<lane>/` are real
captures. `LaravelHost<Package>Test` asserts that the good run passes every
step, that each broken host (a copy of the candidate with ONE patch, named in
the fixture's `sabotage`) fails exactly its step, and that every step has a
mutant failing it alone. `LaravelHostBenchmarkTest` covers what the four
share: candidates, hosts, refusals and wiring.

## Measured traps

- **The starter kit's auth redirect.** Its exception handler renders JSON only
  for `api/*`, so a guest's JSON request to a web route behind `auth` is a 302
  to `/login`, not a 401. A guest refused that way is still refused.
- **A broadcast connection resolved at boot is cached.** The host registers its
  channels at boot, which resolves the `fancy-live` driver; a scenario that
  changes the connection's configuration must purge the driver first.
- **Channel patterns are global to the broadcaster.** A scenario's own
  presence channel must not share a pattern with the host's, or the host's
  policy answers first.
- **The starter kit ships `public/robots.txt`.** A served host answers
  `/robots.txt` from that static file, before Laravel and fancy-seo's route
  ever see the request; the fancy-seo lane judges the package's robots route
  through the kernel and retains the served response. It makes no hard-coded
  claim about what the package's current documentation says.

## Running it

```sh
php artisan migrate                                    # adds the four tests, awaiting approval
php artisan lab:install-candidate <repo> <sha>
php artisan lab:agent-approve <test id> --agent="<who>" --note="<why>"   # once each; zero paid (q_0c6611d8)
php artisan lab:benchmark <repo> --title="<repo> in a real host" --test=<slug>   # once each; declares no packages
php artisan lab:run <slug> --review-policy=checks
```

In a worktree, run every artisan command through
`php scripts/worktree-artisan.php` (see `docs/worktree-database.md`).
