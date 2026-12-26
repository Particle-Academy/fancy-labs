# The `laravel-jobs` lane

Test `laravel-jobs-host-v1`, kind `laravel-jobs`, reference `laravel-jobs-v1`,
builder `reference`, runtime `php`, review policy `checks`. Zero paid: no model
is called and no provider key is read. It certifies
`particle-academy/laravel-jobs` (Packagist) and `@particle-academy/job-board`
(npm, repo `job-board`).

It replaces the separate `laravel-jobs-reference` app (owner, 2026-11-19,
q_7a15982f: "it should be a lab, not a separate app. The lab is how we test
actual use cases of our packages"). The plan is
`.ai/plans/laravel-jobs-lab.md` in the envelope.

## What runs

1. **The host.** `SidecarHost::forLaravelJobs()` builds the pinned starter kit,
   requires the laravel-jobs candidate through a `path` repository, then copies
   the committed overlay `lanes/laravel-jobs/host/` over it and registers
   `App\Providers\JobsBindingsProvider` in `bootstrap/providers.php`. The
   overlay is the host's half a consumer writes, moved from the reference app.
   It is additive: the build fails if an overlay file would replace one of the
   starter kit's files. The overlay's bytes are part of the host key.
2. **The live host.** The run's own SQLite file is migrated and seeded with
   `LiveServeSeeder`, and the host is served with PHP's built-in server on the
   framework's `server.php`, running from `public/`.
   `LARAVEL_JOBS_ALLOW_INPUT_USER_ID=false` is set explicitly.
3. **Visibility first.** The seeded posting must appear in
   `/api/jobs/postings`, or every live step is `unknown`.
4. **The client leg.** `lanes/laravel-jobs/drive.mjs` imports job-board from
   its own retained runtime, the same way a consumer imports it, and drives
   `JobsClient` and raw axios at the host with V8 coverage on.
5. **The in-process leg.** `lanes/laravel-jobs/drive.php` runs inside the host
   with the recording autoloader. Each scenario gets a fresh app on a fresh
   migrated in-memory database, with no transaction around it.
6. **The checks.** `LaravelJobsChecks` judges the capture. Coverage comes from
   what loaded, and both repos are `MUST_LOAD`.

## The steps

| Step | What it checks |
|---|---|
| `publish-gate` | Defect 1. A pending employer loaded through a narrowed `select()` is refused, and a narrowed approved employer is allowed. Fully loaded employers are gated. The host's ungated default publishes, and an unknown column stays forgiving. The step is unknown if the narrowed model still has the column. |
| `candidate-identity` | Defect 2. Neither `?user_id=` nor `X-Candidate-Id` is treated as an identity. The four secrets do not leak, and an anonymous withdraw is refused with the row still `submitted`. A candidate can still read their own application. Live: each spoof gets a 401, with no `resume_path` and no `user_id` hint in the body. |
| `events-wire` | Submitting through the real service, with events live, notifies the employer and only the employer. The mail carries no contact details, and the listener is registered. |
| `listener-isolation` | Defect 3. A dead mail server or an orphan posting does not fail a submission. **New:** a second listener throws without catching, and the application row must survive. The listener's throw must be observed, or the step fails. |
| `resume-access` | All nine resume facts. "Not served" means any status but 200. |
| `public-board` | The published posting is listed and the draft is omitted. Fetching by slug works. An unknown slug and a draft's slug each get a 404. |
| `route-agreement` | The canary must see a 404 first, or the step is unknown. Then each of the 12 `JobsClient` methods must return neither a 404 nor a 5xx. |
| `host-boots` | `/up` answers 200 with the framework's own `{"status":"up"}`. |
| `versions` | The run records both versions it loaded. |

`/` is not the boot check: the host has no front-end build, so the starter
kit's Inertia page needs a Vite manifest that is deliberately absent.

## Discrimination

Each fixture in `tests/Fixtures/laravel-jobs/` is a real capture.
`LaravelJobsBenchmarkTest` asserts that each one fails exactly its step:

| Fixture | The one patch | Fails exactly |
|---|---|---|
| `run-good` | none (laravel-jobs 0.5.0, job-board 0.5.0) | nothing |
| `run-gate-fails-open` | `EmployerGate.php` as v0.2.0 shipped it | `publish-gate` |
| `run-input-user-id` | `CandidateResolver.php` and `config/laravel-jobs.php` as v0.3.0 shipped them | `candidate-identity` |
| `run-dispatch-in-transaction` | `ApplicationSubmitted.php` as v0.4.0 shipped it (no `ShouldDispatchAfterCommit`) | `listener-isolation` |
| `run-client-url-drift` | job-board's packed dist with `withdraw()` posting to `/withdrawal` | `route-agreement` |

Mutants pin each check on its own. Every step has at least one mutant that
fails only that step.

## Measured traps (kept from laravel-jobs-reference)

- **`artisan serve` drops `DB_*`.** It forwards only
  `ServeCommand::$passthroughVariables` to the server it starts, so the server
  reads `.env`'s database instead. The lane starts `php -S` itself, from
  `public/`, because `server.php` serves `getcwd()`. When it ran from the host
  root, PHP's server answered **200** with a fatal error's text on every route.
  That is why `/up` must return the health JSON and not merely a 200.
- **The `local` disk ships `serve => true`.** "Private" therefore means
  signature-required, not unreachable. `ServeFile` answers 403 locally and 404
  in production, so "not served" is asserted as not-200.
- **Deny with 404, not 403**, for a resume the caller may not read. A 403
  confirms that the application exists.
- **`job_postings.employer_id` has no foreign key.** The package cannot
  constrain a table it does not own, so an orphan posting is reachable and the
  listener's null guard matters.
- **SQLite ignores the `foreign_keys` pragma inside a transaction**, so an
  employer whose user is missing cannot be produced under a test transaction.
- **The "not 404" trick.** Laravel can only refuse a request it routed, so a
  401, 403 or 422 proves the route exists without a session.
- **Never set `validateStatus: () => true` on the shared axios instance.** It
  once made all twelve route assertions vacuous. The canary is there for that
  reason.
- **The catching listener hides defect 3.** A throw inside the host's own
  listener never leaves it, so it cannot tell where the event is dispatched.
  Only a listener that does not catch can.
- **Discovery and explicit registration must share one listener.** Laravel's
  discovered Class@handle and an explicit Class registration would notify the
  employer twice. The host keeps either existing form and registers it
  explicitly only when neither is present.
- **A JSON capture does not establish process success.** Both drivers must exit
  zero, even after writing complete observations. Failed coverage conversion
  credits no package, even when it left a plausible coverage file.
- **A fresh build and a retained restore are different operations.** Without a
  source lockfile, a fresh build can resolve different dependencies. Restoring
  a prior candidate verifies and selects its retained tarball and complete
  private runtime, including dependencies and lockfiles, without running npm.
  Missing or changed predecessor bytes refuse; they are never reconstructed
  under the old integrity.
- **job-board commits no lockfile.** The lab packs it with `npm install`, as its
  own publish workflow does, because `npm ci` refuses without a lockfile.
- **`composer.bat` on Windows drops a caret** from a version constraint passed
  on the command line. Pass constraints through a file or `composer config`.

## Running it

```sh
php artisan lab:install-candidate laravel-jobs <sha>
php artisan lab:install-candidate job-board <sha>
php artisan lab:agent-approve <test id> --agent="<who>" --note="<why>"   # once; zero paid (q_0c6611d8)
php artisan lab:benchmark laravel-jobs --title="laravel-jobs and job-board in a real host" --test=laravel-jobs-host-v1   # once; declares no packages
php artisan lab:run laravel-jobs-host-v1 --review-policy=checks
```

In a worktree, run every artisan command through
`php scripts/worktree-artisan.php` (see `docs/worktree-database.md`).
