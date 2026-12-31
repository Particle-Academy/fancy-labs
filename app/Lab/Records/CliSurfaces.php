<?php

declare(strict_types=1);

namespace App\Lab\Records;

/**
 * Where everything done from the CLI shows up in the lab UI.
 *
 * The owner's rule (2026-11-12): "the lab better contain the artifacts you are
 * generating in testing. the ui needs to be in sync with whatever you do via
 * cli". This is the explicit map that makes the rule checkable:
 *
 *  - COMMANDS: every `lab:*`, `judging:*` and `council:*` command, and the page
 *    (or pages) where its effect can be read. A command that persists nothing a
 *    page could show says so in `none`, with the reason -- that is a claim a
 *    reviewer can check, where a missing entry is a gap nobody can see.
 *  - ARTIFACTS: every kind of file a run writes, by where it is written, the
 *    patterns that recognise it, and the page that shows it.
 *  - NOT_ARTIFACTS: file names that appear in the writers' source but are not
 *    run artifacts (inputs read, internal scratch), each with why.
 *
 * CliSurfacesTest fails when a new command or a new file name in a writer has
 * no entry here, when an entry names a route that does not exist, and when an
 * entry is stale. Adding an entry without building its surface is the one
 * failure this cannot catch, which is why every page named here also has a
 * test asserting it shows the thing.
 */
final class CliSurfaces
{
    /**
     * command => ['pages' => list<uri>, 'shows' => what the page shows]
     *         |  ['none' => why there is nothing to show]
     *
     * URIs are route patterns exactly as registered (`{id}` included).
     */
    public const COMMANDS = [
        // ---- lab:* ---------------------------------------------------------
        'lab:alert' => ['pages' => ['spend'], 'shows' => 'The Spend page\'s alert list: every alert level (budget or total spend, percent or amount, what it fires at in USD, what has been spent, whether it fired this period, who added it and via which surface, and who removed it), with add and remove; and every firing with its period, spend and level, acknowledged or not, with Acknowledge. An unacknowledged firing is also in the "Needs you?" banner. Both read SpendAlerts.'],
        'lab:budget' => ['pages' => ['spend'], 'shows' => 'The Spend page\'s budgets: name, what it matches, period, settled spend, reserved, cap, a progress bar, who added it and via which surface, archived or not, with add, change cap and archive; and the burn-against-budget chart. Both read LabBudgets::present().'],
        'lab:spend' => ['pages' => ['spend'], 'shows' => 'The Spend page: totals (all time, this month, today, reserved now, unpriced, no approval or budget, backfilled), spend over time by kind and by model, recent paid calls (kind, purpose, model, run, lane, cost, reserved, approval, budget, live or backfill), and the last backfill report with what could not be recovered. All read SpendTracker.'],
        'lab:benchmark' => ['pages' => ['records/certificates'], 'shows' => 'Every benchmark: slug, title, its tests and declared packages.'],
        'lab:certify' => ['pages' => ['records/certificates'], 'shows' => 'Every published certificate (package, version, commit, tests, lab commit, issued, signature check, link to the JSON), the --coverage table, reviewed Python correction events and global --coverage-health status.'],
        'lab:certify-revoke' => ['pages' => ['records/certificates'], 'shows' => 'Signed certificate withdrawal audits, exact withdrawn commit and file digest, reason, signature and path checks, JSON link, and whether a current certificate now exists.'],
        'lab:certify-keygen' => ['pages' => ['records/certificates'], 'shows' => 'The committed public key and its fingerprint. The secret key is never shown.'],
        'lab:critique-ab' => ['pages' => ['runs/{id}'], 'shows' => 'The run room\'s "Design critique A/B" card: made worse of judged, improved, unchanged and unjudged counts, and one row per arm (with screenshot, text only) with its mean delta; each revised lane\'s before/after badge. Both read LabRuns::find()[critique_ab].'],
        'lab:exempt' => ['pages' => ['records/certificates'], 'shows' => 'Every exemption record with its reason, whether it is standing or revoked, and whether its signature verifies.'],
        'lab:maintenance-exception' => ['pages' => ['records/certificates'], 'shows' => 'Every maintenance exception, in its own list: package, version, commit, line, reason, the package checks it states, that no lab test ran, and whether the record verifies.'],
        'lab:gc' => ['pages' => ['records/storage', 'records/deletions'], 'shows' => 'Storage: the drive\'s free space against the guard, usage by category, the latest dry run (every item the next sweep would remove and every item kept, with why), and every sweep (mode, status, bytes freed, counts, each path removed, kept or failed). Each run a sweep removes also has its RunDeletion audit line on Run deletions (via gc). Both read LabGc.'],
        'lab:install-candidate' => ['pages' => ['records/kit-host'], 'shows' => 'Installed candidates for the lab lanes and for the kit site project: package, commit, what it restores to, tarball integrity.'],
        'lab:kit-host' => ['pages' => ['records/kit-host', 'records/kit-host/{key}/build-log'], 'shows' => 'Every golden host on disk: key, starter commit and version, built at, build timings, installed package versions, and the build log.'],
        'lab:known-red' => ['pages' => ['sites/findings'], 'shows' => 'Every known-red brief, the finding it is marked against, the reason, and the audit events.'],
        'lab:lane-cancel' => ['pages' => ['runs/{id}'], 'shows' => 'The run room: "Cancel stuck lane" on every queued or running lane (asks for the reason), the cancelled status, and the audited lane.cancelled activity with reason, via and previous status.'],
        'lab:lanes-install' => ['pages' => ['tests/{id}'], 'shows' => 'A lane this machine cannot run is refused on its test page, in words.'],
        'lab:link-runs' => ['pages' => ['tests/{id}', 'runs/{id}'], 'shows' => 'Repaired links appear as the lane history on the test page and the run room.'],
        'lab:run-delete' => ['pages' => ['records/deletions', 'runs/{id}'], 'shows' => 'The run room\'s "Delete run": what the delete removes (rows, every file and directory, what is kept as shared) or, in words, why it is refused; and each delete\'s audit line (via, who, rows, files, bytes, spend) on Run deletions. Both read RunDeletion.'],
        'lab:agent-approve' => ['pages' => ['tests/{id}'], 'shows' => 'The test page\'s approval line: "agent-approved by agent <name> under owner ruling q_0c6611d8", the ruling\'s question, answer and text on hover, and the approval time.'],
        'lab:supersede' => ['pages' => ['tests/{id}'], 'shows' => 'The test page\'s "Supersede this test": on the retired test, what replaced it, the audited reason and who did it; on the successor, the retired test in its revision history.'],
        'lab:test-delete' => ['pages' => ['tests/{id}', 'records/deletions'], 'shows' => 'The test page\'s "Delete this test": the deleted revisions, runs and files, or every reason it was refused (nothing removed); each of its runs then has an audit line on Run deletions.'],
        'lab:site-config-backfill' => ['pages' => ['sites/saved', 'sites/saved/{laneId}'], 'shows' => 'Every saved site, finished or last draft, marked backfilled when recovered, each opening in the site viewer.'],
        'lab:run' => ['pages' => ['runs/{id}', 'tests/{id}'], 'shows' => 'The run room: every lane, its steps, verdicts and, for kit lanes, every artifact the run wrote.'],
        'lab:step-up-verify' => ['pages' => ['owner/passkeys'], 'shows' => 'The step-up trail: every owner step-up, passkey enrolment (break-glass marked) and revoke in the council audit log, each re-verified from the log alone by the same StepUpTrail::all() the command prints.'],

        // ---- judging:* -----------------------------------------------------
        'judging:change-request' => ['pages' => ['judging/lanes/{laneId}'], 'shows' => 'Each round\'s change request, verbatim, with its items.'],
        'judging:checklist' => ['pages' => ['judging/catalog', 'judging/points/{id}'], 'shows' => 'Every frozen checklist version, its items and who reviewed it.'],
        'judging:collect' => ['pages' => ['judging/points', 'judging/points/{id}'], 'shows' => 'Every scoring point: its 12 gates, items, measures and every file it collected (captures, rendered and SSR HTML, inspection, logs).'],
        'judging:defects' => ['pages' => ['judging/catalog', 'judging/points/{id}'], 'shows' => 'Every seeded-defect site: defect, severity, target, the change applied and why.'],
        'judging:estimate' => ['none' => 'Prices a plan and prints it. It renders calls but calls nothing and writes nothing, so there is no state for a page to read; the plan a calibration actually ran is on /judging.'],
        'judging:matrix' => ['pages' => ['judging'], 'shows' => 'Every calibration, its A/B arm, metrics, panel agreement, selection and spend against its cap.'],
        'judging:round' => ['pages' => ['judging/lanes/{laneId}'], 'shows' => 'Each round\'s result: SAT, FIX, deltas, regressions and the verdict.'],
        'judging:rubrics' => ['pages' => ['judging/catalog'], 'shows' => 'Every frozen rubric version and variant with its digest.'],
        'judging:score' => ['pages' => ['judging/points/{id}', 'judging/scores/{id}'], 'shows' => 'Every pass on a point and every score in it: judge, criterion, unit, score, rationale, items, evidence, tokens, cost, the raw answer when rejected, and the prompt re-rendered and checked against its recorded hash.'],
        'judging:select' => ['pages' => ['judging'], 'shows' => 'The per-criterion selection and why each judge failed.'],

        // ---- council:* (retired; historical maintenance only)
        'council:census-ingest' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:census-requests' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:detect' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:export' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:ingest' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:keygen' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:pages-check' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:petitions' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:propose' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:push-feed' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:revise' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:seed-consumers' => ['none' => 'Retired package CLI; the lab no longer calls the consumer seed. Existing ledger rows remain intact.'],
        'council:status' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:tally' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:verify-log' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
        'council:withdraw' => ['none' => 'Retired council CLI; historical maintenance only. The voting UI is not mounted.'],
    ];

    /** The command prefixes this registry is complete for. */
    public const PREFIXES = ['lab:', 'judging:', 'council:'];

    /**
     * Where artifacts are written => the page that lists them, and the types.
     * Each type's `globs` match a path RELATIVE to that directory (fnmatch with
     * FNM_PATHNAME, so `*` never crosses a slash).
     */
    public const ARTIFACTS = [
        'terminal-fixture' => [
            'root' => 'storage/app/terminal', 'page' => 'records/kit-host',
            'types' => [
                'fixture-record' => ['label' => 'Terminal consumer: selected artifacts, resolved ledgers and source fingerprints', 'globs' => ['fixtures/*/.terminal-fixture.json']],
                'build-log' => ['label' => 'Isolated terminal npm installation log', 'globs' => ['fixtures/*/build.log']],
            ],
        ],
        'kit-run' => [
            'root' => 'storage/app/kit-site/runs/lane-{id}',
            'page' => 'runs/{id}',
            'types' => [
                'chart-image' => ['label' => 'Rendered chart PNG', 'globs' => ['images/chart.png', 'images/echart.png']],
                'chart-mail' => ['label' => 'Queued chart mail, actual sent MIME and private SQLite evidence',
                    'globs' => ['chart-mail-*.json', 'chart-mail-*.log', 'chart-mail-error.txt', 'case-*.json', 'mail/*.eml', 'queue.sqlite']],
                'hash-chain' => ['label' => 'Hash-chain database matrix, retained anchors, selected bytes, native process logs and exact PostgreSQL cleanup',
                    'globs' => ['hash-chain-job.json', 'hash-chain-result.json', 'hash-chain-postgres.json', 'hash-chain-error.json', 'hash-chain-driver.log',
                        'sqlite-text/job.json', 'sqlite-text/retained-anchor.json', 'sqlite-text/chain.sqlite', 'sqlite-text/*.out', 'sqlite-text/*.err',
                        'postgres-text/job.json', 'postgres-text/retained-anchor.json', 'postgres-text/*.out', 'postgres-text/*.err',
                        'postgres-json/job.json', 'postgres-json/retained-anchor.json', 'postgres-json/*.out', 'postgres-json/*.err',
                        'postgres-jsonb/job.json', 'postgres-jsonb/retained-anchor.json', 'postgres-jsonb/*.out', 'postgres-jsonb/*.err']],
                'trading-core' => ['label' => 'Trading consumer observations, selected bytes and native own-execution proof',
                    'globs' => ['trading-core-*.json', 'trading-core-*.log', 'fixture/package.json', 'fixture/package-lock.json', 'fixture/install.log']],
                'flow-mcp-node' => ['label' => 'External MCP protocol receipts, native execution and selected artifact identity',
                    'globs' => ['flow-mcp-*.json', 'flow-mcp-*.log', 'coverage/*.json', 'fixture/package.json', 'fixture/package-lock.json', 'fixture/install.log']],
                'catalog-python' => ['label' => 'Python catalog HTTP requests, consumer observations and exact execution provenance',
                    'globs' => ['catalog-python-*.json', 'catalog-python-*.log']],
                'features-python' => ['label' => 'Python features HTTP requests, consumer observations and exact execution provenance',
                    'globs' => ['features-python-*.json', 'features-python-*.log']],
                'pdf-reader-python' => ['label' => 'Generated PDF uploads, independent PHP reads, Python observations and exact candidate execution',
                    'globs' => ['pdf-reader-*.json', 'pdf-reader-*.log', 'inputs/*.pdf']],
                'chat-python' => ['label' => 'Python chat HTTP requests, consumer observations and exact execution provenance',
                    'globs' => ['chat-python-*.json', 'chat-python-*.log', 'chat-python.sqlite']],
                'catalog-node' => ['label' => 'Node catalog HTTP requests, consumer observations and exact execution provenance',
                    'globs' => ['catalog-http-*.json', 'catalog-http-*.log', 'consumer-job.json', 'consumer-result.json', 'phase.json', 'coverage/*.json']],
                'catalog-laravel' => ['label' => 'Laravel catalog HTTP requests, consumer observations and exact execution provenance',
                    'globs' => ['catalog-http-*.json', 'catalog-http-*.log', 'consumer-job.json', 'consumer-result.json', 'phase.json']],
                'tui-consumer' => ['label' => 'Real terminal output, external MCP frames, keyboard observations and exact TUI execution provenance',
                    'globs' => ['tui-*.json', 'tui-*.log', 'coverage/*.json', 'fixture/app.mjs', 'fixture/package.json', 'fixture/package-lock.json', 'fixture/install.log']],
                'audio-consumer' => ['label' => 'Browser audio observations, generated-signal analysis and exact candidate execution provenance',
                    'globs' => ['audio-*.json', 'audio-*.log', 'fixture/page.mjs', 'fixture/package.json', 'fixture/package-lock.json', 'fixture/install.log']],
                'pwa-lifecycle' => ['label' => 'PWA production builds, service-worker lifecycle and exact selected package bytes',
                    'globs' => ['pwa-*.json', 'pwa-*.log', 'fixture/index.html', 'fixture/src/*.js', 'fixture/vite.config.mjs',
                        'fixture/package.json', 'fixture/package-lock.json', 'fixture/install.log', 'fixture/build-a.log', 'fixture/build-b.log',
                        'fixture/build-*/index.html', 'fixture/build-*/sw.js', 'fixture/build-*/manifest.webmanifest',
                        'fixture/build-*/assets/*.js', 'fixture/build-*/assets/*.css', 'fixture/build-*/assets/*.map']],
                'code-editor' => ['label' => 'Editor: Chromium/WebKit edits, caret rectangles, megabyte timings and candidate byte provenance',
                    'globs' => ['code-editor-*.json', 'code-editor-*.log', 'fixture/index.html', 'fixture/main.jsx', 'fixture/vite.config.mjs', 'fixture/package.json', 'fixture/package-lock.json', 'fixture/install.log', 'fixture/build.log', 'fixture/dist/code-editor-modules.json']],
                'react-native' => ['label' => 'Native consumer: packed bytes, Expo bundles, component cases and exact device workflow',
                    'globs' => ['native-*.json', 'fixture/*-exit.json', 'fixture/*.log', 'fixture/native-*.json', 'fixture/package.json', 'fixture/package-lock.json']],
                'devtools-panel' => ['label' => 'Devtools packed consumer, browser observations, computed styles and measured package bytes',
                    'globs' => ['devtools-*.json', 'devtools-*.log', 'fixture/index.html', 'fixture/app.jsx', 'fixture/vite.config.mjs',
                        'fixture/package.json', 'fixture/package-lock.json', 'fixture/install.log', 'fixture/build.log',
                        'fixture/dist/index.html', 'fixture/dist/assets/*.js', 'fixture/dist/assets/*.css', 'fixture/dist/assets/*.map']],
                'heuristics-collector' => ['label' => 'Collector: real browser requests, stored PHP rows and measured bundle provenance',
                    'globs' => ['collector-*.json', 'collector-*.log', 'analytics.sqlite']],
                'heuristics-python' => ['label' => 'Python heuristics: browser transport, stored analytics, measured candidate code and drained process logs',
                    'globs' => ['heuristics-job.json', 'heuristics-result.json', 'heuristics-host-job.json', 'heuristics-state.json', 'heuristics-python.json',
                        'heuristics-driver.log', 'heuristics-host.log', 'analytics.sqlite', 'analytics.sqlite-wal', 'analytics.sqlite-shm',
                        'fixture/install.log', 'fixture/package.json', 'fixture/package-lock.json']],
                'terminal' => ['label' => 'Terminal consumer job, measured result and finite process logs',
                    'globs' => ['terminal-job.json', 'terminal-result.json', 'terminal-driver.log', 'host.log']],
                'screenshot' => ['label' => 'Screenshot', 'globs' => ['screenshots/*-375.png', 'screenshots/*-768.png', 'screenshots/*-1280.png', 'screenshots/*.png', 'screens-*/screens.png',
                    'screenshots/3d-cosmos-galaxies.png', 'screenshots/3d-cosmos-no-galaxies.png', 'screenshots/3d-cosmos-lenses.png']],
                // An `html` acceptance item runs the judging sidecar's gate G9
                // into html-gate/ (lanes/node/kit-site/inspect.mjs): its HTML,
                // captures, job and result are the lane's artifacts too.
                'ssr-html' => ['label' => 'SSR HTML (first byte)', 'globs' => ['html-gate/html/*.ssr.html']],
                'html' => ['label' => 'Rendered HTML (hydrated DOM)', 'globs' => ['html-gate/html/*.html']],
                'gate-capture' => ['label' => 'HTML gate capture', 'globs' => ['html-gate/captures/*.png']],
                'html-gate' => ['label' => 'HTML gate (G9) job and result', 'globs' => ['html-gate/job.json', 'html-gate/result.json']],
                'inspection' => ['label' => 'Inspector result (axe, contrast, keyboard, console per page and width)', 'globs' => ['inspect-result.json']],
                'copilot' => ['label' => 'Copilot step results', 'globs' => ['copilot-result.json']],
                // A sidecar-auth lane (App\Lab\Sidecar\SidecarRunner) writes here too.
                'sidecar' => ['label' => 'Sidecar run: what the host sent and got, and what the sidecar recorded and loaded',
                    'globs' => ['sidecar-result.json', 'sidecar-events.log', 'sidecar-loaded.json']],
                'leak-scan' => ['label' => 'Leak scan (needle labels and hits, never values)', 'globs' => ['leak-scan.json']],
                // A passkeys lane (App\Lab\Passkeys\PasskeysRunner) writes here too.
                'passkeys' => ['label' => 'Passkeys run: every scenario the browser drove, and the backend\'s request log',
                    'globs' => ['passkeys-result.json', 'passkeys-events.log']],
                'tls' => ['label' => 'The run\'s throwaway self-signed certificate (passkeys.test, or 127.0.0.1 for a git-adapter lane; loopback only)', 'globs' => ['tls/cert.pem', 'tls/key.pem']],
                // A cowork lane (App\Lab\Cowork\CoworkRunner) writes here too.
                'cowork' => ['label' => 'Co-work run: every scenario the two browser peers drove, the host\'s request log, cowork:doctor on the unbound host, and the last scenario bindings',
                    'globs' => ['cowork-result.json', 'cowork-events.log', 'doctor.log', 'scenario.json', 'sockets-execution.json', 'sockets-window.json']],
                'python-host' => ['label' => 'What a co-work or passkeys Python host executed while it answered: each package\'s functions and source hashes, and the commit it was installed from, per process',
                    'globs' => ['cowork-python*.json', 'passkeys-python-*.json']],
                // An agent-chat lane (App\Lab\AgentChat\AgentChatRunner) writes here too.
                'agent-chat' => ['label' => 'Agent chat run: every scenario the browser drove, the host\'s log (requests, ChatTurnSettled, ChatTurnParking, the scripted agent\'s streams and resumes, undo hooks), the host and worker output, the migration, and the seeded knowledge store',
                    'globs' => ['agent-chat-result.json', 'chat-events.log', 'migrate.log', 'server.log', 'worker.log', 'knowledge.sqlite', 'graph-execution.ndjson']],
                'gate' => ['label' => 'Agent chat gates: where the scripted agent paused (.reached) and when the driver let it go on (.open)', 'globs' => ['gates/*.reached', 'gates/*.open']],
                // A cli lane (App\Lab\Cli\CliRunner) writes here too.
                'cli' => ['label' => 'fancy-cli run: every step the candidate CLI ran in the scratch app, what it printed, and what the snapshot and the disk said must happen; and the job handed to the driver',
                    'globs' => ['cli-result.json', 'cli-job.json']],
                // A fun-lab lane (App\Lab\FunLab\FunLabRunner) writes here too.
                'fun-lab' => ['label' => 'fun-lab season: what laravel-fun-lab, and the Node and Python twins, answered at every step of the scripted season, and the version and commit each loaded; with each twin\'s job, driver log and season database',
                    'globs' => ['fun-lab-result.json', 'fun-lab-node-result.json', 'fun-lab-python-result.json', 'fun-lab-node-job.json', 'fun-lab-python-job.json',
                        'node-driver.log', 'python-driver.log', 'node.sqlite', 'python.sqlite']],
                // A sign lane (App\Lab\Sign\SignRunner) writes here too.
                'sign' => ['label' => 'sign ceremony: what the browser showed and the host answered at every step, the downloaded final PDF, completion record and events, and the inbox',
                    'globs' => ['sign-result.json', 'final.pdf', 'completion.json', 'events.json', 'sign-mail.log', 'sign-events.log', 'sign-hook.log']],
                // A template lane (App\Lab\Template\TemplateRunner) writes here too.
                'template' => ['label' => 'template quote: what fancy-template and fine-print answered at every step (inspect, the rendered blocks, tables and amounts, the editor key, the PDF read back), and the version and commit it loaded',
                    'globs' => ['template-result.json']],
                // A pixel lane (App\Lab\Pixel\PixelRunner) writes here too.
                'pixel' => ['label' => 'pixel embed: what the browser showed and the collector received on each host page, the embed page as mounted, and what fancy-heuristics\' detector answered; with the detector\'s job and log',
                    'globs' => ['pixel-result.json', 'embed.html', 'detect-result.json', 'detect-job.json', 'detect.log']],
                'pixel-bundle' => ['label' => 'The fancy-pixel global build the browser was served, with its source map resolved for coverage',
                    'globs' => ['coverage/fancy-pixel.global.min.js', 'coverage/fancy-pixel.global.min.js.map']],
                // A graph lane (App\Lab\Graph\GraphRunner) writes here too.
                'graph' => ['label' => 'graph views: what the browser observed for every built-in fancy-graph preset (root attributes, drawn pixels, the pick, labels, focus steps, camera, positions and clusters, both themes), and the coverage of what ran',
                    'globs' => ['graph-result.json']],
                'graph-neighbourhood' => ['label' => 'graph views in neighbourhood mode: each preset with only the focus and its neighbours labelled',
                    'globs' => ['screenshots/*-*-neighbourhood.png']],
                // A map lane (App\Lab\Map\MapRunner) writes here too.
                'map' => ['label' => 'map page: every fact read off the page in each scenario (pins, colours, camera, callbacks, tiles asked for), the server render, and the coverage of what ran',
                    'globs' => ['map-result.json']],
                'screens' => ['label' => 'Screens consumer checks, native browser observations, finite driver limits and log',
                    'globs' => ['screens-*/screens-job.json', 'screens-*/screens-result.json', 'screens-*/driver.log']],
                // A template-builder lane (App\Lab\Template\TemplateBuilderRunner).
                'template-builder' => ['label' => 'template builder: every step the browser took in fancy-template-ui, the saved template, the exact preview\'s page hashes and a direct render\'s, staged edits, reopen',
                    'globs' => ['template-builder-result.json', 'previews/*.pdf', 'screenshots/builder.png']],
                'inertia-server' => ['label' => 'Inertia protocol: real browser and HTTP observations, request-time package provenance, native process outcomes and client bundle',
                    'globs' => ['inertia-server-*.json', 'inertia-server-*.log', 'client/*.js', 'app.js']],
                // An http-guard lane (App\Lab\HttpGuard\HttpGuardRunner) writes here too.
                'http-guard' => ['label' => 'http-guard capture: every scenario as each host answered it (status, headers, body, the body bytes the application pulled), what the npm normaliser made of each, the hosts\' request logs and output, and the Python host\'s installed/imported/exercised distributions with source evidence',
                    'globs' => ['http-guard-result.json', 'http-guard-laravel-events.log', 'http-guard-fastapi-events.log', 'http-guard-laravel.log', 'http-guard-fastapi.log',
                        'http-guard-normalise-in.json', 'http-guard-normalise-out.json', 'http-guard-normalise.log', 'http-guard-fastapi-loaded.json']],
                // A git-adapter lane (App\Lab\GitAdapter\GitAdapterRunner) writes here too.
                'git-adapter' => ['label' => 'git-adapter capture: every scenario as each twin answered it (value or fancy-git error code, and how long it took), every request the fake provider received, and each process\'s output',
                    'globs' => ['git-adapter-result.json', 'git-adapter-js.json', 'git-adapter-php.json', 'git-adapter-requests.log', 'git-adapter-server.log', 'git-adapter-js.log', 'git-adapter-php.log']],
                // A language-twins lane (App\Lab\LanguageTwins\TwinRunner) writes here too.
                'language-twins' => ['label' => 'language-twins capture: what each language answered to every case, the package files that ran with their hashes and the commit they belong to, and each driver\'s output',
                    'globs' => ['twins-result.json', 'twins-provenance.json', 'twins-php.json', 'twins-node.json', 'twins-python.json', 'twins-python-loaded.json',
                        'twins-php.log', 'twins-node.log', 'twins-python.log', 'twins-host-job.json', 'twins-host.log', 'twins-host-requests.log']],
                'agent-flo' => ['label' => 'Native agent-flo consumer observations and driver exit',
                    'globs' => ['agent-flo-result.json', 'agent-flo-error.json', 'agent-flo-driver.log']],
                // A connector-forward lane (App\Lab\ConnectorForward\ConnectorForwardRunner) writes here too.
                'connector-forward' => ['label' => 'connector-forward capture: for every inbound message, the record each Inbox host stored, the parse it acted on (or its sha256 when over 4 KB) and how long receive() took, and each driver\'s output',
                    'globs' => ['connector-forward-result.json', 'connector-forward-js.json', 'connector-forward-php.json', 'connector-forward-js.log', 'connector-forward-php.log']],
                // A laravel-jobs lane (App\Lab\LaravelJobs\LaravelJobsRunner) writes here too.
                'laravel-jobs' => ['label' => 'laravel-jobs capture: every in-process scenario as the host observed it, what JobsClient got back over HTTP, whether the seeded posting was visible, /up; each driver\'s output, the host\'s migrate and seed, and the served host\'s log',
                    'globs' => ['laravel-jobs-result.json', 'laravel-jobs-php.json', 'laravel-jobs-js.json', 'laravel-jobs-php.log', 'laravel-jobs-js.log',
                        'laravel-jobs-migrate.log', 'laravel-jobs-server.log']],
                // A laravel-host lane (App\Lab\LaravelHost\LaravelHostRunner) writes here too.
                'laravel-host' => ['label' => 'laravel-host capture: every in-process scenario as the host observed it, what the served host answered the client leg, whether the seeded fixture was visible, /up; each driver\'s output, the host\'s migrate and seed, the served host\'s log, and (fancy-live) every request the fake Pusher API received',
                    'globs' => ['laravel-host-result.json', 'laravel-host-php.json', 'laravel-host-live.json', 'laravel-host-php.log', 'laravel-host-live.log',
                        'laravel-host-migrate.log', 'laravel-host-server.log', 'laravel-host-aux.log', 'laravel-host-aux-requests.log']],
                'fms-http' => ['label' => 'FMS HTTP observations, exact selected bytes, bounded parent-return witnesses and finite driver logs',
                    'globs' => ['fms-*.json', 'fms-execution.jsonl', 'fms-*.log']],
                'teachers-aid' => ['label' => 'Teachers-aid original job and exit evidence; HTTP, SQL and method-return observations are in the Laravel host capture',
                    'globs' => ['teachers-job.json', 'teachers-exit.json']],
                'job' => ['label' => 'Job handed to the driver', 'globs' => ['inspect-job.json', 'copilot-job.json', 'sidecar-job.json', 'passkeys-job.json', 'cowork-job.json', 'agent-chat-job.json', 'fun-lab-job.json', 'sign-job.json', 'template-job.json', 'pixel-job.json', 'graph-job.json', 'map-job.json', 'template-builder-job.json',
                    'http-guard-laravel-job.json', 'http-guard-fastapi-job.json', 'git-adapter-server-job.json', 'git-adapter-js-job.json', 'git-adapter-php-job.json',
                    'laravel-jobs-php-job.json', 'laravel-jobs-js-job.json', 'laravel-host-php-job.json', 'laravel-host-live-job.json', 'connector-forward-js-job.json', 'connector-forward-php-job.json',
                    'twins-php-job.json', 'twins-node-job.json', 'twins-python-job.json', 'twins-*-input.json', 'agent-flo-job.json']],
                'site' => ['label' => 'The site document served (site.json)', 'globs' => ['site.json']],
                'media' => ['label' => 'Site media', 'globs' => ['media/*.webp', 'media/*.png', 'media/*.jpg', 'media/*.svg']],
                'coverage' => ['label' => 'Coverage summary and converter exits', 'globs' => ['ssr-coverage.json', 'relay-coverage.json', 'node-coverage.json', 'ssr-coverage.log', 'relay-coverage.log', 'node-coverage.log']],
                'raw-coverage' => ['label' => 'Raw V8 coverage', 'globs' => ['ssr-coverage/*.json', 'relay-coverage/*.json', 'node-coverage/*.json']],
                'log' => ['label' => 'Log', 'globs' => ['inspect.log', 'copilot.log', 'php-server.log', 'ssr-server.log', 'classes.log', 'storage/logs/*.log',
                    'sidecar.log', 'sidecar-process.log', 'host-driver.log', 'storage/logs/laravel.log', 'driver.log', 'sockets.log']],
                'server-diagnostics' => ['label' => 'Server diagnostics', 'globs' => ['php-server.log.meta.json', 'ssr-server.log.meta.json', 'server-pump-error.json']],
                'database' => ['label' => 'The served site\'s database', 'globs' => ['site.sqlite', 'host.sqlite', 'host-*.sqlite']],
            ],
        ],
        'judging-point' => [
            'root' => 'judging_points.artifact_dir',
            'page' => 'judging/points/{id}',
            'types' => [
                'capture' => ['label' => 'Capture', 'globs' => ['captures/*.png']],
                'inspector-screenshot' => ['label' => 'Inspector screenshot', 'globs' => ['inspector-screenshots/*.png']],
                'ssr-html' => ['label' => 'SSR HTML (first byte)', 'globs' => ['html/*.ssr.html']],
                'html' => ['label' => 'Rendered HTML (hydrated DOM)', 'globs' => ['html/*.html']],
                'gates' => ['label' => 'Gates', 'globs' => ['gates.json', 'gates-result.json']],
                'inspection' => ['label' => 'Inspection (axe, contrast, keyboard, console)', 'globs' => ['inspection.json', 'inspect-result.json']],
                'measures' => ['label' => 'Measures', 'globs' => ['measures.json']],
                'job' => ['label' => 'Job handed to the driver', 'globs' => ['gates-job.json', 'inspect-job.json']],
                'log' => ['label' => 'Log', 'globs' => ['gates.log', 'inspect.log', 'serve/php-server.log', 'serve/ssr-server.log', 'serve/classes.log', 'serve/storage/logs/*.log']],
                'server-diagnostics' => ['label' => 'Server diagnostics', 'globs' => ['serve/php-server.log.meta.json', 'serve/ssr-server.log.meta.json', 'serve/server-pump-error.json']],
                'site' => ['label' => 'The site document served (site.json)', 'globs' => ['serve/site.json']],
                'media' => ['label' => 'Site media', 'globs' => ['serve/media/*.webp', 'serve/media/*.png', 'serve/media/*.jpg', 'serve/media/*.svg']],
                'raw-coverage' => ['label' => 'Raw V8 coverage', 'globs' => ['serve/ssr-coverage/*.json', 'serve/relay-coverage/*.json', 'serve/ssr-coverage.json', 'serve/relay-coverage.json']],
                'database' => ['label' => 'The served site\'s database', 'globs' => ['serve/site.sqlite']],
            ],
        ],
        'kit-host' => [
            'root' => 'storage/app/kit-site',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'Golden host record (.kit-host.json)', 'globs' => ['golden/*/.kit-host.json']],
                'build-log' => ['label' => 'Host build log', 'globs' => ['golden/*/build.log']],
                'candidates' => ['label' => 'Site-project candidates', 'globs' => ['candidates.json', 'golden/*/lab-candidates.json']],
            ],
        ],
        'sidecar-host' => [
            'root' => 'storage/app/sidecar',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'Sidecar host record (.sidecar-host.json)', 'globs' => ['hosts/*/.sidecar-host.json']],
                'build-log' => ['label' => 'Sidecar host build log', 'globs' => ['hosts/*/build.log']],
                'candidates' => ['label' => 'The candidate the host requires', 'globs' => ['hosts/*/lab-candidates.json']],
                'database' => ['label' => 'The build\'s scratch database (empty)', 'globs' => ['hosts/*/database/build.sqlite']],
            ],
        ],
        // The passkeys benchmark (App\Lab\Passkeys): its Laravel host (built by
        // SidecarHost::forPasskeys) and its Node fixture project.
        'passkeys-host' => [
            'root' => 'storage/app/passkeys',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'Passkeys host record (.sidecar-host.json)', 'globs' => ['hosts/*/.sidecar-host.json']],
                'build-log' => ['label' => 'Passkeys host and fixture build log', 'globs' => ['hosts/*/build.log', 'fixture/*/build.log']],
                'candidates' => ['label' => 'The candidate the host requires', 'globs' => ['hosts/*/lab-candidates.json']],
                'database' => ['label' => 'The build\'s scratch database (empty)', 'globs' => ['hosts/*/database/build.sqlite']],
                'fixture-record' => ['label' => 'Passkeys fixture record (.fixture.json): the packed candidates and the WebAuthn peers', 'globs' => ['fixture/*/.fixture.json']],
                'bundle' => ['label' => 'The browser app built from the UI candidate', 'globs' => ['fixture/*/dist/index.html', 'fixture/*/dist/assets/*.js', 'fixture/*/dist/assets/*.css', 'fixture/*/dist/assets/*.js.map']],
            ],
        ],
        // The cowork benchmark (App\Lab\Cowork): its Laravel host (built by
        // SidecarHost::forCowork), its Node host project (CoworkNodeHost) and its
        // browser fixture project.
        'cowork-host' => [
            'root' => 'storage/app/cowork',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'Co-work host record (.sidecar-host.json)', 'globs' => ['hosts/*/.sidecar-host.json']],
                'node-host-record' => ['label' => 'Co-work Node host record (.host.json): the packed fancy-cowork-js candidate (cowork-node-v1)', 'globs' => ['node-host/*/.host.json']],
                'build-log' => ['label' => 'Co-work host and fixture build log', 'globs' => ['hosts/*/build.log', 'fixture/*/build.log', 'node-host/*/build.log']],
                'candidates' => ['label' => 'The candidates the host and the fixture load', 'globs' => ['hosts/*/lab-candidates.json', 'fixture/*/lab-candidates.json', 'node-host/*/lab-candidates.json']],
                'database' => ['label' => 'The build\'s scratch database (empty)', 'globs' => ['hosts/*/database/build.sqlite']],
                'fixture-record' => ['label' => 'Co-work fixture record (.fixture.json): the packed agent-integrations and fancy-query candidates', 'globs' => ['fixture/*/.fixture.json']],
                'bundle' => ['label' => 'The browser app built from the client candidates', 'globs' => ['fixture/*/dist/index.html', 'fixture/*/dist/assets/*.js', 'fixture/*/dist/assets/*.js.map']],
            ],
        ],
        // The agent-chat benchmark (App\Lab\AgentChat): its Laravel host (the
        // starter kit + the fancy-chat-php candidate + prism-graph) and its browser fixture.
        'agent-chat-host' => [
            'root' => 'storage/app/agent-chat',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'Agent chat host record (.agent-chat-host.json): the fancy-chat-php candidate', 'globs' => ['hosts/*/.agent-chat-host.json']],
                'graph-provenance' => ['label' => 'Selected knowledge candidate lock evidence', 'globs' => ['hosts/*/graph-base.lock', 'hosts/*/graph-lock-difference.json']],
                'build-log' => ['label' => 'Agent chat host and fixture build log', 'globs' => ['hosts/*/build.log', 'fixture/*/build.log']],
                'candidates' => ['label' => 'The candidates the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
                'database' => ['label' => 'The build\'s scratch database (empty)', 'globs' => ['hosts/*/database/build.sqlite']],
                'fixture-record' => ['label' => 'Agent chat fixture record (.fixture.json): the packed fancy-chat-ui and fancy-chat-js candidates and the react-fancy they build against', 'globs' => ['fixture/*/.fixture.json']],
                'bundle' => ['label' => 'The browser app built from the UI candidates', 'globs' => ['fixture/*/dist/index.html', 'fixture/*/dist/assets/*.js', 'fixture/*/dist/assets/*.css', 'fixture/*/dist/assets/*.js.map']],
            ],
        ],
        // The fun-lab benchmark (App\Lab\FunLab): its Laravel host (the starter
        // kit + the laravel-fun-lab candidate) and the candidate tree.
        'fun-lab-host' => [
            'root' => 'storage/app/fun-lab',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'fun-lab host record (.fun-lab-host.json): the laravel-fun-lab candidate', 'globs' => ['hosts/*/.fun-lab-host.json']],
                'fixture-record' => ['label' => 'fun-lab Node fixture record (.fixture.json): the packed fancy-fun-lab-js candidate', 'globs' => ['fixture/*/.fixture.json']],
                'build-log' => ['label' => 'fun-lab host and Node fixture build log', 'globs' => ['hosts/*/build.log', 'fixture/*/build.log']],
                'candidates' => ['label' => 'The candidates the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
                'database' => ['label' => 'The build\'s scratch database (empty)', 'globs' => ['hosts/*/database/build.sqlite']],
            ],
        ],
        // The sign benchmark (App\Lab\Sign): its Laravel host (the starter kit
        // + the fancy-sign and fine-print candidates) and its browser fixture.
        'sign-host' => [
            'root' => 'storage/app/sign',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'sign host record (.sign-host.json): the fancy-sign and fine-print candidates', 'globs' => ['hosts/*/.sign-host.json']],
                'build-log' => ['label' => 'sign host and fixture build logs', 'globs' => ['hosts/*/build.log', 'fixture/*/build.log']],
                'candidates' => ['label' => 'The candidates the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
                'database' => ['label' => 'The build\'s scratch database (empty)', 'globs' => ['hosts/*/database/build.sqlite']],
                'fixture-record' => ['label' => 'sign fixture record (.fixture.json): the fancy-sign-ui candidate', 'globs' => ['fixture/*/.fixture.json']],
                'bundle' => ['label' => 'The browser app built from the fancy-sign-ui candidate', 'globs' => ['fixture/*/dist/index.html', 'fixture/*/dist/assets/*.js', 'fixture/*/dist/assets/*.css', 'fixture/*/dist/assets/*.js.map']],
            ],
        ],
        // The template benchmark (App\Lab\Template): its bare Composer host
        // (the fancy-template candidate + fine-print from Packagist).
        'template-host' => [
            'root' => 'storage/app/template',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'template host record (.template-host.json): the fancy-template candidate and the fine-print constraint', 'globs' => ['hosts/*/.template-host.json']],
                'build-log' => ['label' => 'template host build log', 'globs' => ['hosts/*/build.log']],
                'candidates' => ['label' => 'The candidate the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
            ],
        ],
        // The http-guard benchmark (App\Lab\HttpGuard): its Laravel host (the
        // starter kit + the fancy-http-guard candidate, SidecarHost::forHttpGuard).
        'http-guard-host' => [
            'root' => 'storage/app/http-guard',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'http-guard host record (.sidecar-host.json): the starter commit and the fancy-http-guard candidate', 'globs' => ['hosts/*/.sidecar-host.json']],
                'build-log' => ['label' => 'http-guard host build log', 'globs' => ['hosts/*/build.log']],
                'candidates' => ['label' => 'The candidate the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
            ],
        ],
        'agent-flo-host' => [
            'root' => 'storage/app/agent-flo',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'Selected agent-flo consumer and resolved dependencies', 'globs' => ['hosts/*/.agent-flo-host.json']],
                'build-log' => ['label' => 'Independent consumer dependency build', 'globs' => ['hosts/*/build.log']],
                'candidates' => ['label' => 'Exact selected candidate', 'globs' => ['hosts/*/lab-candidates.json']],
            ],
        ],
        // The connector-forward benchmark (App\Lab\ConnectorForward): its Composer
        // Inbox host and its Node Inbox fixture, both from the one candidate tree.
        'connector-forward-host' => [
            'root' => 'storage/app/connector-forward',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'connector-forward host record (.connector-forward-host.json): the candidate commit, its release and the overlay hash', 'globs' => ['hosts/*/.connector-forward-host.json']],
                'fixture-record' => ['label' => 'connector-forward fixture record (.fixture.json): the commit, the packed tarball and its integrity', 'globs' => ['fixture/*/.fixture.json']],
                'build-log' => ['label' => 'connector-forward host or fixture build log', 'globs' => ['hosts/*/build.log', 'fixture/*/build.log']],
                'candidates' => ['label' => 'The candidate the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
            ],
        ],
        // The laravel-jobs benchmark (App\Lab\LaravelJobs): its Laravel host (the
        // starter kit + the laravel-jobs candidate + the host overlay,
        // SidecarHost::forLaravelJobs).
        'laravel-jobs-host' => [
            'root' => 'storage/app/laravel-jobs',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'laravel-jobs host record (.sidecar-host.json): the starter commit, the laravel-jobs candidate and the overlay hash', 'globs' => ['hosts/*/.sidecar-host.json']],
                'build-log' => ['label' => 'laravel-jobs host build log (the overlay files it copied are listed in it)', 'globs' => ['hosts/*/build.log']],
                'candidates' => ['label' => 'The candidate the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
            ],
        ],
        // The laravel-host benchmarks (App\Lab\LaravelHost): one Laravel host per
        // package (the starter kit + the candidate + its host overlay,
        // SidecarHost::forLaravelHost), each under its own root.
        'laravel-host-host' => [
            'root' => 'storage/app/laravel-host',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'laravel-host host record (.sidecar-host.json): the starter commit, the package candidate and the overlay hash', 'globs' => ['*/hosts/*/.sidecar-host.json']],
                'build-log' => ['label' => 'laravel-host host build log (the overlay files it copied are listed in it)', 'globs' => ['*/hosts/*/build.log']],
                'candidates' => ['label' => 'The candidate the host loads', 'globs' => ['*/hosts/*/lab-candidates.json']],
            ],
        ],
        // The git-adapter benchmark (App\Lab\GitAdapter): one Composer host and
        // one Node fixture per provider, each holding that provider's adapter candidate.
        'git-adapter-host' => [
            'root' => 'storage/app/git-adapter',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'git-adapter host record (.git-adapter-host.json): the provider and the PHP candidates it loads', 'globs' => ['hosts/*/.git-adapter-host.json']],
                'fixture-record' => ['label' => 'git-adapter fixture record (.fixture.json): the provider and the packed TypeScript candidates it installs', 'globs' => ['fixture/*/.fixture.json']],
                'build-log' => ['label' => 'git-adapter host or fixture build log', 'globs' => ['hosts/*/build.log', 'fixture/*/build.log']],
                'candidates' => ['label' => 'The candidates the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
            ],
        ],
        // The language-twins benchmark (App\Lab\LanguageTwins): per family, one
        // Composer project and one Node project holding that family's packages.
        'language-twins-host' => [
            'root' => 'storage/app/language-twins',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'language-twins project record (.language-twins-host.json): the family, the language and the candidate it holds', 'globs' => ['*/hosts/*/.language-twins-host.json', '*/fixture/*/.language-twins-host.json']],
                'build-log' => ['label' => 'language-twins project build log', 'globs' => ['*/hosts/*/build.log', '*/fixture/*/build.log']],
                'candidates' => ['label' => 'The candidate the PHP project loads', 'globs' => ['*/hosts/*/lab-candidates.json']],
            ],
        ],
        // The pixel benchmark (App\Lab\Pixel): its Composer host (the
        // fancy-heuristics candidate) and its fixture (the fancy-pixel candidate).
        'pixel-host' => [
            'root' => 'storage/app/pixel',
            'page' => 'records/kit-host',
            'types' => [
                'host-record' => ['label' => 'pixel host record (.pixel-host.json): the fancy-heuristics candidate', 'globs' => ['hosts/*/.pixel-host.json']],
                'build-log' => ['label' => 'pixel host and fixture build logs', 'globs' => ['hosts/*/build.log', 'fixture/*/build.log']],
                'candidates' => ['label' => 'The candidate the host loads', 'globs' => ['hosts/*/lab-candidates.json']],
                'fixture-record' => ['label' => 'pixel fixture record (.fixture.json): the fancy-pixel candidate', 'globs' => ['fixture/*/.fixture.json']],
            ],
        ],
        // The graph benchmark (App\Lab\Graph): its fixture (the packed
        // fancy-graph candidate with fancy-3d-three, built with Vite).
        'graph-host' => [
            'root' => 'storage/app/graph',
            'page' => 'records/kit-host',
            'types' => [
                'fixture-record' => ['label' => 'graph fixture record (.fixture.json): the fancy-graph candidate and the fancy-3d-three it built against', 'globs' => ['fixture/*/.fixture.json']],
                'build-log' => ['label' => 'graph fixture build log', 'globs' => ['fixture/*/build.log']],
            ],
        ],
        // The map benchmark (App\Lab\Map): its fixture (the packed fancy-map
        // candidate with Leaflet, built with Vite).
        'map-host' => [
            'root' => 'storage/app/map',
            'page' => 'records/kit-host',
            'types' => [
                'fixture-record' => ['label' => 'map fixture record (.fixture.json): the fancy-map candidate and the versions installed with it', 'globs' => ['fixture/*/.fixture.json']],
                'build-log' => ['label' => 'map fixture build log', 'globs' => ['fixture/*/build.log']],
            ],
        ],
        'screens-host' => [
            'root' => 'storage/app/screens',
            'page' => 'records/kit-host',
            'types' => [
                'fixture-record' => ['label' => 'Screens selected candidate and retained consumer record', 'globs' => ['fixture/*/.fixture.json']],
                'source-proof' => ['label' => 'Screens fixture input and built-asset fingerprints', 'globs' => ['fixture/*/screens-source.json']],
                'build-log' => ['label' => 'Screens consumer and optional adapter build logs', 'globs' => ['fixture/*/build.log', 'fixture/*/adapter/build.log']],
            ],
        ],
        // The cli benchmark (App\Lab\Cli): its fixture project (the packed
        // fancy-cli candidate) and the scratch app each lane vendored into.
        'cli-host' => [
            'root' => 'storage/app/cli',
            'page' => 'records/kit-host',
            'types' => [
                'fixture-record' => ['label' => 'fancy-cli fixture record (.fixture.json): the packed candidate', 'globs' => ['fixture/*/.fixture.json']],
                'build-log' => ['label' => 'fancy-cli fixture build log', 'globs' => ['fixture/*/build.log']],
                'app-config' => ['label' => 'The scratch app\'s fancy.json, as the candidate\'s init wrote it', 'globs' => ['apps/*/fancy.json']],
                'bundle' => ['label' => 'The scratch app built from what the candidate vendored', 'globs' => ['apps/*/index.html', 'apps/*/dist/index.html', 'apps/*/dist/assets/*.js']],
            ],
        ],
    ];

    /**
     * File names the writers' source mentions that are NOT run artifacts.
     * Normalised the way CliSurfacesTest normalises a literal: no leading quote
     * or slash, every interpolation replaced by `*`.
     */
    public const NOT_ARTIFACTS = [
        '.terminal-run.json' => 'internal: owned terminal run tag and project identity, verified before starting any host',
        '.flabs-terminal-probe.json' => 'internal: the private host preload proves only the owned PID and tag',
        '.meta.json' => 'a suffix appended to the owned server log path; the complete php-server.log.meta.json and ssr-server.log.meta.json files are registered server diagnostics, never a standalone suffix file',
        'baseline.json' => 'internal: the verified pre-install Composer snapshot manifest, never a lane result',
        'record.json' => 'internal: sealed before/after dependency fingerprints in private Composer restore history',
        'pending.json' => 'internal: interrupted Composer transaction marker; preserve it for recovery, never expose as a run artifact',
        'selected-state.json' => 'internal: exact candidate selection bytes used for safe Composer rollback',
        'journal.json' => 'internal: private Composer component-swap recovery journal',
        'verified.json' => 'internal: verified restoration receipt retained with the outgoing dependency tree',
        'candidate-build.sqlite' => 'internal: SQLite path forced into the private npm build environment; never a judged run artifact',
        'scenarios-v1.json' => 'committed original git-adapter criteria for historical captures, read by versioned checks and never written by a run',
        'package.json' => 'read: a package manifest, never written into a run directory',
        'package-lock.json' => 'read: the starter kit lockfile the host key hashes',
        'npm-shrinkwrap.json' => 'read: a candidate\'s lockfile, checked before packing',
        'composer.json' => 'read: the host\'s Composer manifest',
        'installed.json' => 'read: the isolated PHP consumer\'s Composer package metadata, never written as run evidence',
        'manifest.json' => 'read: the committed reference-site media manifest under resources/kit-site',
        'catalogue.json' => 'read: fancy-cms-ui\'s generated kit island catalogue (KitCatalogue) and the frozen Google font catalogue (SiteFrozenFonts), never written by a run',
        'hidden-islands.json' => 'read: the kit inspector\'s per-island declarations of islands invisible on purpose (HiddenIslands), never written by a run',
        'families.json' => 'read: fancy-cms-ui\'s kit package families beside its catalogue (KitCatalogue), never written by a run',
        'template.sqlite' => 'internal: the migrated database template each served site is copied from; site.sqlite is the artifact',
        '.built.json' => 'internal: the marker SocketServer writes last in a fancy-sockets build tree (storage/app/cowork/sockets/<sha>), never in a run directory',
        '.socket-host.json' => 'internal: the isolated socket host cache checkpoint contains selection and byte provenance; it is never a run artifact or public certificate field',
        '.peer-runtime.json' => 'internal: the job-board peer fixture cache records its source candidate, packed react-fancy peer and installed runtime hash under storage/app/laravel-jobs/fixture/<key>, never in a run directory; measured package usage is persisted on the lane',
        '.graph-adapter.json' => 'internal: the immutable graph peer fixture records its verified parent, selected core/adapter and runtime hash under storage/app/graph/fixture/<key>; measured package usage is persisted on the lane, never as this cache file',
        'fancy-ws-candidate.json' => 'read: fancy-sockets\' tracked pin of the fancy-ws commit its lockfile resolves to before fancy-ws is on npm (SocketServer::dependencies), never written by a run',
        'built.json' => 'read: the build record fancy-sockets\' candidate script writes in .fancy-ws-candidate/ of a build tree, never in a run directory',
        'driver-unused.sqlite' => 'internal: the database path KitProcessEnv forces into the sign driver\'s scrubbed environment; the driver opens no database, so it is never created',
        '.sockets-apps.json' => 'internal: the per-run fancy-sockets app (with its secret), deleted as soon as the server has read it; never kept, never shown',
        'input.json' => 'read: a language-twins family\'s committed cases (lanes/language-twins), never written by a run; twins-*-input.json is the artifact',
        'host.json' => 'committed: what the fake Git host answers in a language-twins git provider family (lanes/language-twins/git-*), served by TwinGitHost, never written by a run',
        'expected.json' => 'read: the committed answers TwinChecks judges a language-twins run by, never written by a run',
        'notes.txt' => 'internal: a file in the temporary git repositories a language-twins git lane works in (TwinGitWorkspace), removed after the run',
        'feature.txt' => 'internal: a file in the temporary language-twins git repositories, removed after the run',
        'remote.txt' => 'internal: a file in the temporary language-twins git repositories, removed after the run',
        '*.svg' => 'not a file: the address of a map tile the map lane draws in memory on loopback (lanes/map/driver.mjs), never written to disk',
        'x.txt' => 'internal: a file in the temporary language-twins git repositories, removed after the run',
        'one.txt' => 'internal: a file outside the temporary language-twins git repositories that no package may read, removed after the run',
        'two.txt' => 'internal: a file outside the temporary language-twins git repositories that no package may read, removed after the run',
        '.json' => 'an extension test, not a file name',
        'SOURCE.json' => 'committed: where the cli benchmark\'s registry snapshot came from (lanes/cli/registry, written by lanes/cli/snapshot.mjs), never written by a run',
        'index.json' => 'committed: the cli benchmark\'s snapshot registry index (lanes/cli/registry/r), served by its driver, never written by a run',
        'quote.json' => 'committed: the template benchmark\'s quote template, its control and its data (lanes/template/quote.json), read by its driver, never written by a run',
        'scenarios.json' => 'committed: the http-guard benchmark\'s scenarios (lanes/http-guard/scenarios.json, fancy-conformance http/request-guards rows) and the git-adapter benchmark\'s (lanes/git-adapter/scenarios.json, hand-written per provider) and the laravel-jobs benchmark\'s (lanes/laravel-jobs/scenarios.json, its script and fixture constants) and each laravel-host package\'s (lanes/laravel-host/<lane>/scenarios.json, its script, environment and fixture constants) and the connector-forward benchmark\'s (lanes/connector-forward/scenarios.json, hand-written inbound mail), read by their runners, hosts, drivers and the fake provider, never written by a run',
        'envelope.schema.json' => 'committed: the error envelope\'s JSON Schema (lanes/http-guard/envelope.schema.json, a byte copy of fancy-conformance\'s), read by App\Lab\HttpGuard\EnvelopeSchema, never written by a run',
        'registry.json' => 'read: the showcase registry a cli snapshot is made from, and the $schema URL it declares; never written by a run',
        'node-registry.json' => 'a $schema URL in the cli benchmark\'s snapshot node index, not a file written',
        'particle-academy__ui_effect.json' => 'committed: the snapshot node the cli driver vendors (lanes/cli/registry/r/nodes), served, never written by a run',
        'robots.txt' => 'a route the gates request from the served site, not a file written',
        'llms.txt' => 'a fancy-seo route the laravel-host fancy-seo lane requests from the served host (lanes/laravel-host/fancy-seo), never a file written',
        'llms-full.txt' => 'a fancy-seo route the laravel-host fancy-seo lane requests from the served host, never a file written',
        'security.txt' => 'a fancy-seo route (/.well-known/security.txt and /security.txt) the laravel-host fancy-seo lane requests from the served host, never a file written',
        'humans.txt' => 'a fancy-seo route the laravel-host fancy-seo lane requests from the served host, never a file written',
        'default-card.png' => 'a social-card image URL in the fancy-seo lane\'s host config (lanes/laravel-host/fancy-seo/host/config/fancy-seo.php), rendered into og:image, never a file',
        '.png' => 'the suffix of a guide page\'s og:image URL in the fancy-seo lane (/images/guides/<slug>.png), never a file',
        'pixel.png' => 'a route and image refs in the agent-chat host (lanes/agent-chat/lab-host.php: /lab/pixel.png, and the foreign //evil.example/pixel.png the page must refuse), never a file written',
        'seeded-defect-missing.png' => 'a media URL a seeded defect points at so the image is missing, never a file',
        'data.json' => 'read: the graph benchmark\'s input graph (lanes/graph/app/data.json), which the fixture app renders and App\Lab\Graph\GraphChecks derives every expectation from',
        'direct_url.json' => 'read: the PEP 610 record of a Python distribution, where a git install\'s commit is read back',
        '.package-lock.json' => 'read: npm\'s hidden lockfile in node_modules, where a --no-save candidate\'s integrity is checked',
        '.html' => 'an extension key in the passkeys front\'s content-type map, not a file name',
        '.svg' => 'an extension key in the passkeys front\'s content-type map, not a file name',
        '.sqlite' => 'the suffix of host-<phase>.sqlite, which the database type matches as host-*.sqlite',
        'unused.sqlite' => 'a database path the passkeys fixture build hands KitProcessEnv and never opens',
        'inbox-*.sqlite' => 'scratch: each connector-forward Inbox host\'s own SQLite file, deleted when its driver exits; what it stored is in connector-forward-<twin>.json',
        'twin-unused.sqlite' => 'a database path the fun-lab runner hands KitProcessEnv to scrub the twin drivers\' environment; never opened',
        'index.html' => 'the passkeys bundle\'s entry, under fixture/*/dist (passkeys-host bundle); the driver serves it, never writes it',
    ];

    /**
     * Every file a writer creates goes in one of these. Paths relative to the
     * lab's base path; explicit source files and directories are scanned for
     * .php and .mjs (not vendored node_modules). A single-file writer need not
     * pull unrelated readers in its directory into the artifact inventory.
     */
    public const WRITERS = [
        'app/Lab/Certify/ComposerCandidateHistory.php',
        'app/Lab/KitSite',
        'app/Lab/Judging',
        'lanes/node/kit-site',
        'lanes/node/judging',
        'app/Lab/InertiaServer',
        'lanes/inertia-server',
        'app/Lab/Sidecar',
        'lanes/sidecar',
        'app/Lab/Passkeys',
        'lanes/passkeys',
        'app/Lab/Cowork',
        'lanes/cowork',
        'app/Lab/Cli',
        'lanes/cli',
        'app/Lab/AgentChat',
        'lanes/agent-chat',
        'app/Lab/FunLab',
        'lanes/fun-lab',
        'app/Lab/Sign',
        'lanes/sign',
        'app/Lab/Template',
        'lanes/template',
        'app/Lab/Heuristics',
        'lanes/heuristics',
        'app/Lab/Pixel',
        'lanes/pixel',
        'app/Lab/Terminal',
        'lanes/terminal',
        'app/Lab/Graph',
        'lanes/graph',
        'app/Lab/Map',
        'lanes/map',
        'app/Lab/Screens',
        'lanes/screens',
        'lanes/template-builder',
        'app/Lab/HttpGuard',
        'lanes/http-guard',
        'app/Lab/GitAdapter',
        'lanes/git-adapter',
        'app/Lab/LaravelJobs',
        'lanes/laravel-jobs',
        'app/Lab/LaravelHost',
        'lanes/laravel-host',
        'app/Lab/ConnectorForward',
        'lanes/connector-forward',
        'app/Lab/LanguageTwins',
        'lanes/language-twins',
    ];

    /** A file-name literal in a writer: quoted, ending in an artifact extension. */
    public const LITERAL = '/[\'"`\/]([A-Za-z0-9_.{}$-]*\.(?:json|log|png|html|sqlite|webp|txt|jpg|svg))[\'"`]/';

    /** Normalise a literal the way NOT_ARTIFACTS is keyed: interpolations become `*`. */
    public static function normalise(string $literal): string
    {
        $name = ltrim($literal, '/');
        $name = (string) preg_replace('/\$\{[^}]*\}|\{\$[^}]*\}/', '*', $name);
        // A literal cut mid-template ("'}-${width}.png`") began inside an
        // interpolation: what it continues is a `*` too.
        if (str_starts_with($name, '}')) {
            $name = '*'.substr($name, 1);
        }

        return (string) preg_replace('/^[^A-Za-z0-9_.*-]+/', '', $name);
    }

    /**
     * The artifact type a relative path is, in one place, or null.
     *
     * @return array{type:string, label:string}|null
     */
    public static function classify(string $where, string $relative): ?array
    {
        foreach (self::ARTIFACTS[$where]['types'] as $type => $def) {
            foreach ($def['globs'] as $glob) {
                if (fnmatch($glob, $relative, FNM_PATHNAME)) {
                    return ['type' => $type, 'label' => $def['label']];
                }
            }
        }

        return null;
    }

    /**
     * Whether a bare file name (no directory) is one some artifact type in any
     * location recognises -- what the source scan needs, since a writer's
     * literal rarely carries the directory it lands in.
     */
    public static function recognisesName(string $name): bool
    {
        foreach (self::ARTIFACTS as $where) {
            foreach ($where['types'] as $def) {
                foreach ($def['globs'] as $glob) {
                    $base = basename($glob);
                    // A bare `*.json` base would recognise every JSON name, so
                    // it proves nothing about a NEW file: only a base with a
                    // name of its own counts here.
                    if (preg_match('/^\*\.[a-z]+$/', $base) === 1) {
                        continue;
                    }
                    if (fnmatch($base, $name) || fnmatch($name, $base)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
