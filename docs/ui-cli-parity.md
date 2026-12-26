# UI and CLI parity

The owner's rule (2026-11-12): "the lab better contain the artifacts you are
generating in testing. the ui needs to be in sync with whatever you do via cli".

This is the audit made on 2026-11-12 against flabs.gen (live database, `storage/app`)
and the source, and what was built to close it. The registry it produced is
`app/Lab/Records/CliSurfaces.php`; `tests/Feature/Records/CliSurfacesTest.php` fails
when a new command or a new artifact file name has no entry there, and the
registry is drawn as a page at `/records`, so the map can be read where it applies.

"Before" is what the lab UI showed at commit `4411000`. "Matches" says whether
what the page shows agrees with what the CLI reports; where it was checked by a
test, the test is named.

## Commands

Denominator: **36 commands**, every one `php artisan list` prints under `lab:`,
`judging:` and `council:` (10, 10 and 16).

| Command | Before | Where it shows now | Matches the CLI |
|---|---|---|---|
| `lab:benchmark` | not shown | `/records/certificates` (benchmarks) | reads `Benchmarks::all()`, the class the command writes through |
| `lab:certify` | not shown | `/records/certificates` (certificates) | signature verified on load; `RecordsPagesTest` |
| `lab:certify --coverage` | not shown | `/records/certificates` (coverage) | same class (`CoverageReport`) for both; `RecordsPagesTest` compares every row with the command's output |
| `lab:certify-keygen` | not shown | `/records/certificates` (public key fingerprint; the secret never) | yes |
| `lab:exempt` | not shown | `/records/certificates` (exemptions, standing or revoked, with reason) | `RecordsPagesTest` runs `lab:exempt` then reads the page |
| `lab:maintenance-exception` | not shown | `/records/certificates` (maintenance exceptions, in their own list) | `LabMaintenanceExceptionTest` runs the command then reads the page |
| `lab:install-candidate` | not shown | `/records/kit-host` (lane and site-project candidates) | same files `--list` reads; `RecordsPagesTest` |
| `lab:kit-host` | not shown | `/records/kit-host`, `/records/kit-host/{key}/build-log` | same `.kit-host.json` `--status` prints; the page lists goldens on disk rather than computing the key (that spawns git) and says so |
| `lab:known-red` | not shown | `/sites/findings` (marks and their audit) | `RecordsPagesTest` runs `lab:known-red` then reads the page |
| `lab:lanes-install` | shown: a lane this machine cannot run is refused in words on `/tests/{id}` | unchanged | yes |
| `lab:link-runs` | shown: repaired links appear as lane history on `/tests/{id}` and `/runs/{id}` | unchanged | yes |
| `lab:run` | partial: a kit lane (154 on disk) showed "Professional review: not judged" and nothing it wrote | `/runs/{id}`: screenshots at every width, axe and contrast per page, keyboard, console, acceptance, failures, used packages with commits, copilot steps, every file | `RunArtifactServingTest` |
| `judging:change-request` | shown on `/judging/lanes/{laneId}` | unchanged | yes |
| `judging:checklist` | not shown (items and review) | `/judging/catalog`, `/judging/points/{id}` | yes |
| `judging:collect` | partial: latest 40 points, gate ids only, no artifacts | `/judging/points` (all), `/judging/points/{id}` (gates, items, captures, rendered and SSR HTML, inspection, measures, logs) | `RecordsPagesTest`, `RunArtifactServingTest` |
| `judging:defects` | partial: a label only | `/judging/catalog`, `/judging/points/{id}` (change applied, reason, who) | `RecordsPagesTest` |
| `judging:estimate` | nothing to show | none: prints a plan, persists nothing | n/a (stated in the registry) |
| `judging:matrix` | shown on `/judging` (calibrations, A/B arm, metrics, spend) | point ids now link to their points | yes |
| `judging:round` | shown on `/judging/lanes/{laneId}` | unchanged | yes |
| `judging:rubrics` | not shown | `/judging/catalog` (every frozen version and variant, definition, digest) | yes |
| `judging:score` | partial: aggregates on a lane page; 633 scores unreachable | `/judging/points/{id}` (passes, scores), `/judging/scores/{id}` (transcript) | prompt re-rendered and its hash checked against the recorded one: 633 of 633 live scores match (every one re-rendered on 2026-11-12); `RecordsPagesTest` |
| `judging:select` | shown on `/judging` | unchanged | yes |

Totals: **16 shown and matching, 6 partial, 12 not shown, 2 with nothing to
show.** All 18 partial or missing are fixed. Council audit events with no Change
(27 of 449 on flabs.gen: census and member changes) were on no page; they are
in the retained database ledger; the voting UI is now retired.

## Artifacts

Denominator: **26 artifact types** in three places (`CliSurfaces::ARTIFACTS`):
10 in a kit lane's run directory, 13 in a scoring point's directory, 3 for the
kit host. Grouped here as the brief named them.

| Artifact | Written by | Before | Now |
|---|---|---|---|
| Captures at 375, 768, 1280 | kit lanes (`screenshots/`), points (`captures/`, `inspector-screenshots/`) | not shown (website-builder lanes' own captures were, separately) | `/runs/{id}` grid per page and width; `/judging/points/{id}` |
| Rendered and SSR HTML | points (`html/*.html`, `html/*.ssr.html`) | not shown | linked from `/judging/points/{id}`, served sandboxed (no script, no network) |
| Rendered and SSR HTML | kit lanes | **not written**: the inspector checks the HTML in memory and keeps only the result | gap, not fixed here (see below) |
| Axe and contrast | kit lanes (`inspect-result.json`), points (`inspection.json`) | only as failure lines in the verdict | per page and width on `/runs/{id}`; the files on both pages |
| Coverage and `used` | kit lanes (`ssr-coverage.json`, `relay-coverage.json`, raw V8 dirs; `used` in `lab_lanes`) | not shown | `used` with versions and commits on `/runs/{id}`; every coverage file linked |
| `site.json` | kit lanes, points (`serve/site.json`) | not shown | linked |
| Kit host build logs | `golden/<key>/build.log` | not shown | `/records/kit-host/{key}/build-log`, ANSI stripped; unfinished `.building` hosts listed |
| Copilot step results | kit-copilot lanes (`copilot-result.json`) | not shown | step table on `/runs/{id}` |
| Judging points, scores, prompts | `judging_points`, `judging_scores` | points partial, scores and prompts not shown | as in the commands table |
| Jobs, logs, media, `site.sqlite` | both | not shown | listed and linked |

A file in a run directory that no type recognises is listed on the page as
unclassified and is not served; on 2026-11-12 there were none in lanes 491 and
530 or in point 19. The served app's framework scratch (cache, sessions,
compiled views) is counted, not listed.

## Serving

Files are served read-only by `/lab/lanes/{id}/artifacts/file?f=` and
`/lab/judging/points/{id}/file?f=`. `ArtifactDirectory::resolve` returns a file
only when the requested path is exactly one the directory listing classified,
so a traversal can only fail to match. `RunArtifactServingTest` tries 13
traversal and unregistered paths (`../`, encoded, backslash, absolute, drive
letter, a directory, an unclassified file, framework scratch, an array) and
each is a 404.

## Not fixed

- **Kit lanes do not keep their rendered or SSR HTML** in any run on disk
  today; only `judging:collect` writes it. Work in progress in
  `lanes/node/kit-site/inspect.mjs` (another agent's, uncommitted on
  2026-11-12) adds an `html` acceptance item that runs gate G9 into
  `html-gate/`, which writes `html/*.html` and `html/*.ssr.html`. The drift test
  caught its new `job.json` / `result.json` names during this work; those and
  its HTML and captures are registered under `kit-run`, so they appear on the
  run page as soon as a lane writes them. Nothing in KitSite's runner was
  edited here.
- `/judging` itself still lists the latest 40 points (labelled so now);
  `/judging/points` lists every one.
