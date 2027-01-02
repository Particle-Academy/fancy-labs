<?php

declare(strict_types=1);
use App\Support\OfficeBinary;
use ChangeCouncil\StepUp\OwnerAction;

return [
    'shared_npm' => [
        'root' => env('FLABS_SHARED_NPM_ROOT', storage_path('app/shared-npm')),
    ],
    /*
    | The model that BUILDS. Sonnet is the default because the lab's subject is
    | the tools and the engine, not the frontier of model capability -- a
    | harness that only passes on the largest model is not telling you your API
    | is usable.
    |
    | It must be a CURRENT model, and that is a separate claim from the one
    | above. This sat on `claude-sonnet-4-5` a generation after the Claude 5
    | family shipped, which quietly changed what the lab measures: results about
    | a model nobody is pointing at our tools any more. Same shape as a suite
    | running versions nobody ships.
    */
    'model' => env('FLABS_MODEL', 'claude-sonnet-5'),

    /*
    | The model that REVIEWS. Separate key so the two can differ: a reviewer is
    | doing a different job from a builder, and being able to raise one without
    | the other is worth the extra line.
    */
    'reviewer_model' => env('FLABS_REVIEWER_MODEL'),

    /*
    | How much of a document's text the reviewer is shown (App\Lab\Docs\DocumentText).
    | Generous on purpose: about ten dense pages. A document past it is cut at a
    | paragraph boundary and the reviewer is told how much it saw.
    */
    'evidence_text_chars' => (int) env('FLABS_EVIDENCE_TEXT_CHARS', 40000),

    // Site screenshots require a separately calibrated visual reviewer. Keep
    // documents' model/reviewer defaults and their calibration history intact.
    'site_reviewer_model' => env('FLABS_SITE_REVIEWER_MODEL', 'claude-sonnet-5-5'),

    // Charlotte's design critique A/B (App\Lab\Sites\Charlotte\SiteCritiqueArm):
    // does a lane's one revision get the critic's items WITH the captures they
    // concern, or as text only? on, off, or alternate (by lane position: lane
    // 1 on, lane 2 off, ...). Unset: Charlotte's default (on). Every revised
    // lane's page is judged before and after; lab:critique-ab and the run page
    // show how often the revision made it worse, per arm.
    'sites' => [
        'critique_revision_screenshot' => env('FLABS_CRITIQUE_REVISION_SCREENSHOT'),
    ],

    /*
    | Hand dark-slide's layout findings (Agent::lint) back from write_deck, on
    | the first two writes, so a deck agent fixes overflows and overlaps it
    | cannot see. On in every lane: the shipped guide tells agents to lint.
    */
    'deck_lint' => (bool) env('FLABS_DECK_LINT', true),

    /*
    | How many tool-calling steps a build gets. A complex flow is 20+ calls --
    | list, describe several kinds, create, add each node, connect each edge,
    | validate, fix, export -- so a low cap reads as "the agent could not build
    | it" when it means "the agent ran out of turns".
    */
    'max_steps' => (int) env('FLABS_MAX_STEPS', 40),

    // Thinking and the tool/text reply share this allowance. Run 1444 spent
    // all 4096 tokens thinking, leaving no workflow. 16K leaves reply room;
    // every call still reserves its full worst case against the SAME USD caps.
    'max_output_tokens_per_call' => (int) env('FLABS_MAX_OUTPUT_TOKENS_PER_CALL', 16384),
    // Anthropic model table, verified 2026-11-27:
    // https://platform.claude.com/docs/en/models/overview
    // Clamp requests to these published maxima, never infer them from names.
    'model_output_token_limits' => [
        'claude-sonnet-5' => 128000,
        'claude-sonnet-5-5' => 128000,
        'claude-haiku-5-5' => 128000,
        'claude-haiku-4-5-20251001' => 64000,
        'claude-opus-5' => 128000,
        'claude-opus-5-5' => 128000,
        'claude-fable-5-2' => 128000,
    ],

    /*
    | What a Flow run's `lab_snapshot` nodes recorded, as the semantic reviewer
    | is shown it (App\Lab\Lanes\SnapshotEvidence). The node emits nothing by
    | design, so without these the reviewer reads `snap: null` and guesses.
    |
    | `max_count` caps how many snapshots one run carries (every lane runner
    | stops collecting there and counts the rest as omitted). `max_value_bytes`
    | caps one snapshot's value, measured as JSON with its keys sorted; a larger
    | value is cut to that many bytes and marked `truncated`.
    */
    'snapshots' => [
        'max_count' => (int) env('FLABS_SNAPSHOT_MAX_COUNT', 20),
        'max_value_bytes' => (int) env('FLABS_SNAPSHOT_MAX_VALUE_BYTES', 8192),
    ],

    /*
    | The executors behind non-PHP lanes.
    |
    | `node` runs the Node ports from this app's own node_modules. `python` is
    | the interpreter that CREATES the lanes virtualenv; the lanes themselves
    | run the venv's interpreter, whose packages `lanes/python/requirements.txt`
    | pins (`php artisan lab:lanes-install`). A lane whose executor is missing is
    | refused at launch by name, never run half-installed.
    */
    /*
    | Every built flow lane files a 0L, pass or fail (see LearningFiler), into
    | `learnings_path`. The path is config so a test can file into a directory
    | of its own instead of the repo's record.
    */
    'file_learnings' => (bool) env('FLABS_FILE_LEARNINGS', true),
    'learnings_path' => env('FLABS_LEARNINGS_PATH', base_path('.ai/learnings')),

    /*
    | The "Needs you?" banner (App\Lab\Attention\OwnerAttention). A run still
    | "running" this many hours after it started is reported as probably stuck.
    */
    /*
    | Garbage collection (App\Lab\Gc\LabGc, `lab:gc`; owner 2026-11-15, the
    | day the C: drive filled to 0 bytes). Daily sweep, dry run every six hours, and a
    | disk guard every ten minutes (routes/console.php). Every limit here is a
    | setting; the urgent sweep the guard runs uses `urgent.*` instead.
    |
    | Never deleted, whatever these say: a run a lab certificate cites, a run
    | queued or running, a run a calibration or the judging record holds, and
    | the latest `keep_latest_runs` runs of every test.
    */
    'gc' => [
        'keep_latest_runs' => (int) env('FLABS_GC_KEEP_LATEST_RUNS', 5),
        'run_retention_days' => (float) env('FLABS_GC_RUN_RETENTION_DAYS', 30),
        'cache_idle_days' => (float) env('FLABS_GC_CACHE_IDLE_DAYS', 7),
        'temp_age_hours' => (float) env('FLABS_GC_TEMP_AGE_HOURS', 24),
        'guard_free_gb' => (float) env('FLABS_GC_GUARD_FREE_GB', 20),
        'urgent' => [
            'cache_idle_days' => (float) env('FLABS_GC_URGENT_CACHE_IDLE_DAYS', 1),
            'temp_age_hours' => (float) env('FLABS_GC_URGENT_TEMP_AGE_HOURS', 1),
            // Runs are evidence: an urgent sweep keeps them as long as a daily one unless told otherwise.
            'run_retention_days' => (float) env('FLABS_GC_URGENT_RUN_RETENTION_DAYS', env('FLABS_GC_RUN_RETENTION_DAYS', 30)),
        ],
        // The guard runs one urgent sweep, then waits this long before another.
        'urgent_cooldown_minutes' => (int) env('FLABS_GC_URGENT_COOLDOWN_MINUTES', 60),
        // The banner says so when the last sweep is older than this.
        'stale_sweep_hours' => (float) env('FLABS_GC_STALE_SWEEP_HOURS', 48),
        // Dry-run reports kept (the preview every six hours); real sweeps are kept forever.
        'keep_reports' => (int) env('FLABS_GC_KEEP_REPORTS', 48),
    ],

    'attention' => [
        'stale_run_hours' => (float) env('FLABS_STALE_RUN_HOURS', 3),
    ],

    'rust_candidates' => [
        'root' => env('FLABS_RUST_CANDIDATES_ROOT', storage_path('app/rust-candidates')),
        'build_timeout_seconds' => (int) env('FLABS_RUST_CANDIDATE_BUILD_TIMEOUT_SECONDS', 1800),
        'cargo_home' => env('FLABS_RUST_CANDIDATE_CARGO_HOME', storage_path('app/rust-candidates/cargo-cache')),
        'build_jobs' => (int) env('FLABS_RUST_CANDIDATE_BUILD_JOBS', 1),
    ],

    'lanes' => [
        'node' => env('FLABS_NODE', 'node'),
        'python' => env('FLABS_PYTHON', 'python'),
        'python_venv' => env('FLABS_PYTHON_VENV', storage_path('app/lanes/python-venv')),
        'npm_candidates' => env('FLABS_NPM_CANDIDATES_ROOT', storage_path('app/lanes/npm-candidates')),
        // Cargo's --target-dir for the Rust lane runner (lanes/rust), kept out of
        // the repo like the venv.
        'cargo' => env('FLABS_CARGO', 'cargo'),
        'rust_target' => env('FLABS_RUST_TARGET', storage_path('app/lanes/rust-target')),
        'timeout' => (int) env('FLABS_LANE_PROCESS_TIMEOUT', 120),
    ],

    /*
    | Rendering (ArtifactRenderer): headless LibreOffice turns an artifact into a
    | PDF, and a workbook into its computed values. The default is the standard
    | install path on Windows and `soffice` on PATH elsewhere; set FLABS_SOFFICE
    | to point anywhere else. `soffice.com` on Windows, not `soffice.exe`: the
    | .com is the console launcher that waits for the conversion and reports its
    | exit code; the .exe returns immediately.
    */
    /*
    | Prices per MILLION tokens, USD, for the cost ledger (document-builder plan
    | 1.8). Every number has a source and the date it was read; none is typed from
    | memory, and a price change must never rewrite history -- the cost of a run is
    | computed and STORED when it happens.
    |
    | Source, read 2026-10-18: the claude-api skill's model table (cached
    | 2026-10-06), whose live source is
    | https://platform.claude.com/docs/en/about-claude/pricing.md ; cache economics
    | from its prompt-caching reference: cache reads 0.1x input (0.05x on Opus 5.5),
    | cache writes 1.25x input for the 5-minute TTL.
    | Haiku 5.5's prices hold for prompts up to 100K tokens ($0.50 / $2.50 beyond);
    | document builds stay far under that.
    */
    'prices' => [
        'source' => 'claude-api skill model table (cached 2026-10-06), read 2026-10-18; re-checked against the live page 2026-10-23: https://platform.claude.com/docs/en/about-claude/pricing.md',
        // Tool-use and vision bounds rechecked 2026-10-24. Use the maximum of
        // auto/none and any/tool overheads. High-resolution models (4.7+) have
        // at most 4,784 visual tokens/image; 5,000 includes extra padding.
        // Haiku 4.5's standard tier is at most 1,568; reserve 1,600 per image.
        // https://platform.claude.com/docs/en/about-claude/pricing.md
        // https://platform.claude.com/docs/en/build-with-claude/vision
        'inference_geo' => ['global' => 1.0, 'us' => 1.1],
        'models' => [
            // Sonnet 5.5, Opus 5.5 and Haiku 5.5 (incl. the Haiku >100K tier and
            // the tool-use system-prompt tokens) re-verified 2026-11-13 against
            // https://platform.claude.com/docs/en/about-claude/pricing (LatestModelLanesTest).
            // cache_read corrected 0.20 -> 0.10 on 2026-10-23 against the live page.
            'claude-sonnet-5-5' => ['input' => 2.00, 'output' => 10.00, 'cache_write' => 2.50, 'cache_read' => 0.10, 'tool_overhead_tokens' => 286, 'image_token_bound' => 5000],
            'claude-sonnet-5' => ['input' => 2.00, 'output' => 10.00, 'cache_write' => 2.50, 'cache_read' => 0.20, 'tool_overhead_tokens' => 474, 'image_token_bound' => 5000],
            'claude-haiku-5-5' => [
                'input' => 0.10, 'output' => 0.50, 'cache_write' => 0.125, 'cache_read' => 0.01,
                'tool_overhead_tokens' => 406, 'image_token_bound' => 5000,
                'tiers' => [['above_input_tokens' => 100000, 'input' => 0.50, 'output' => 2.50, 'cache_write' => 0.625, 'cache_read' => 0.05]],
            ],
            'claude-haiku-4-5-20251001' => ['input' => 1.00, 'output' => 5.00, 'cache_write' => 1.25, 'cache_read' => 0.10, 'tool_overhead_tokens' => 588, 'image_token_bound' => 1600],
            'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00, 'cache_write' => 5.00, 'cache_read' => 0.20, 'tool_overhead_tokens' => 286, 'image_token_bound' => 5000],
            // Claude Fable 5.2: token prices from
            // https://platform.claude.com/docs/en/about-claude/pricing , read 2026-11-13
            // ($8 input, $40 output, $10 5m cache write, $0.20 cache read).
            // PROVISIONAL: tool_overhead_tokens 286 is Opus 5.5's figure, NOT Fable's.
            // The pricing page's tool-use table has no Fable row; the owner approved
            // 286 provisionally (ForceTheQuestion q_b389c15e-8276-42bb-af37-e5a0575da661,
            // 2026-11-13). Replace it once Anthropic publishes Fable's figure.
            'claude-fable-5-2' => ['input' => 8.00, 'output' => 40.00, 'cache_write' => 10.00, 'cache_read' => 0.20, 'tool_overhead_tokens' => 286, 'image_token_bound' => 5000],
            'claude-opus-5' => ['input' => 5.00, 'output' => 25.00, 'cache_write' => 6.25, 'cache_read' => 0.50, 'tool_overhead_tokens' => 406, 'image_token_bound' => 5000],
        ],
    ],

    /*
    | The owner's budget for the document-builder project (2026-10-18):
    | "$15 tops" per session, and "no more than $1 per document on sonnet, much less
    | on haiku, some wiggle room on opus". The haiku and opus figures are MY reading
    | of those words, provisional until the owner names numbers -- change them here.
    | Per-document cost is the BUILDER's tokens (incl. its previews); the lab's
    | reviewer is overhead, recorded in the same ledger under its own purpose.
    */
    'budget' => [
        // Owner, 2026-10-23: "$10 per session, hard; per page <= $1 sonnet,
        // <= $0.25 haiku." Reviews share the session cap, under their own purpose.
        // Missing/invalid site caps refuse; never fall back to document budgets.
        'sites' => [
            'session_usd' => 10.00,
            // Opus, owner 2026-11-13 (q_6497d32b): lanes for the latest models,
            // "default stays $1". A lane may override its own page limit
            // (lab_lanes.page_limit_usd), never above session_usd.
            // Fable: $1 default too (owner, q_b389c15e); a higher limit is set per run.
            'per_page_usd' => ['sonnet' => 1.00, 'haiku' => 0.25, 'opus' => 1.00, 'fable' => 1.00],
            // A Charlotte build's output tokens per provider call, THINKING
            // INCLUDED (App\Lab\Sites\Charlotte\SiteCharlotteContexts). Haiku 5.5
            // thinks by default; at 4096 one call spent 4000 thinking and run 581
            // ended output_limit. A token cap, not a cost cap: the page and
            // session caps above still bound every call's reservation.
            // Fable 5.2 writes a page in large cms_apply batches: at 4096 three or
            // four calls in a row stopped at max_tokens and runs 612 and 655
            // ended output_limit, well inside their page limit.
            'max_output_tokens_per_call' => ['default' => 4096, 'haiku' => 16384, 'fable' => 16384],
        ],
        'session_usd' => (float) env('FLABS_SESSION_BUDGET', 15),
        'per_document_usd' => [
            'sonnet' => 1.00,
            'haiku' => 0.25,
            'opus' => 1.50,
        ],
        // Flow authoring has its own allowance (owner approval q_e506292e,
        // 2026-11-27). Each build's calls share this run cap; all runs and
        // reviews still share session_usd. Never borrow a document allowance.
        'flows' => [
            'per_run_usd' => [
                'haiku' => (float) env('FLABS_FLOW_RUN_BUDGET_HAIKU', 0.75),
                'sonnet' => (float) env('FLABS_FLOW_RUN_BUDGET_SONNET', 2.50),
                'opus' => (float) env('FLABS_FLOW_RUN_BUDGET_OPUS', 5.00),
                'fable' => (float) env('FLABS_FLOW_RUN_BUDGET_FABLE', 10.00),
            ],
        ],
    ],

    /*
    | Lab-run certificates (`lab:certify`, .ai/plans/lab-run-certificates.md).
    | The secret key lives ONLY in .env, written there by `lab:certify-keygen`;
    | every public key the lab has signed with is in the committed key list
    | `lab-cert-keys.json` (LabKeys), with its validity window. Rotation:
    | `lab:certify-keygen --force` (.ai/plans/lab-cert-key-rotation.md).
    */
    'certify' => [
        'secret_key' => env('LAB_CERT_SECRET_KEY'),
        'keys_path' => base_path('lab-cert-keys.json'),
        // A clone of the repo below: lab:certify writes the certificate here,
        // commits it and pushes, with the machine's own git credentials.
        'path' => env('LAB_CERT_PATH') ?: storage_path('lab-certificates'),
        'remote' => env('LAB_CERT_REMOTE') ?: 'https://github.com/Particle-Academy/lab-certificates.git',
        // The old kit lines lab:maintenance-exception may sign a security
        // backport for. The release gate keeps its own list and must agree.
        // Line `5` is react-fancy 5.x only (MaintenanceException::SCOPES).
        'maintenance_lines' => ['0.4', '5'],
        // Where lab:install-candidate records what it replaced, for --restore.
        'candidates' => storage_path('app/lab-candidates.json'),
        // Where --source=local finds the checkouts. Empty: the folder the lab is in.
        'local_repos' => env('LAB_LOCAL_REPOS'),
    ],

    /*
    | The kit site benchmark (.ai/plans/lab-full-kit-site-benchmark.md). A
    | "golden" host is the starter kit at its pinned commit with the WHOLE kit
    | installed, built once per key and served for every run.
    |
    | The browser is the prism-browser sidecar's Playwright (the version the
    | envelope pins in .ai/tools/playwright-version; run records read it via
    | App\Lab\KitSite\BrowserLabel) and its headless shell, from the browsers
    | Genie hosts at PLAYWRIGHT_BROWSERS_PATH. Nothing is downloaded. Set
    | FLABS_KIT_SITE_BROWSER_CHANNEL=chrome to drive an installed Chrome instead
    | (used 2026-11-10/11 while no Playwright build was installed).
    */
    'kit_site' => [
        'root' => env('FLABS_KIT_SITE_ROOT', storage_path('app/kit-site')),
        'starter' => env('FLABS_KIT_SITE_STARTER', dirname(base_path()).'/fancy-starter-kit'),
        'manifest' => resource_path('kit-site/kit.json'),
        'playwright' => env('FLABS_KIT_SITE_PLAYWRIGHT', base_path('vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs')),
        'channel' => env('FLABS_KIT_SITE_BROWSER_CHANNEL', ''),
        'executable' => env('FLABS_KIT_SITE_BROWSER'),
        'php' => env('FLABS_KIT_SITE_PHP', PHP_BINARY),
        'composer' => env('FLABS_COMPOSER', 'composer'),
        'npm' => env('FLABS_NPM', 'npm'),
        'build_timeout' => (int) env('FLABS_KIT_SITE_BUILD_TIMEOUT', 1800),
        'inspect_timeout' => (int) env('FLABS_KIT_SITE_INSPECT_TIMEOUT', 900),
        'server_log_max_bytes' => (int) env('FLABS_KIT_SITE_SERVER_LOG_MAX_BYTES', 1024 * 1024),
        'server_log_write_attempts' => (int) env('FLABS_KIT_SITE_SERVER_LOG_WRITE_ATTEMPTS', 3),
        'server_error_tail_chars' => (int) env('FLABS_KIT_SITE_SERVER_ERROR_TAIL_CHARS', 1500),
        'server_poll_ms' => (int) env('FLABS_KIT_SITE_SERVER_POLL_MS', 50),
        'diagnostics' => [
            'max_entries' => (int) env('FLABS_KIT_SITE_DIAGNOSTIC_MAX_ENTRIES', 100),
            'max_text_chars' => (int) env('FLABS_KIT_SITE_DIAGNOSTIC_MAX_TEXT_CHARS', 600),
            'summary_entries' => (int) env('FLABS_KIT_SITE_DIAGNOSTIC_SUMMARY_ENTRIES', 3),
            'hydration_timeout_ms' => (int) env('FLABS_KIT_SITE_HYDRATION_TIMEOUT_MS', 5000),
            'validation_timeout_ms' => (int) env('FLABS_KIT_SITE_VALIDATION_TIMEOUT_MS', 5000),
            'network_idle_timeout_ms' => (int) env('FLABS_KIT_SITE_NETWORK_IDLE_TIMEOUT_MS', 15000),
            'island_timeout_ms' => (int) env('FLABS_KIT_SITE_ISLAND_TIMEOUT_MS', 15000),
            'island_sample_ms' => (int) env('FLABS_KIT_SITE_ISLAND_SAMPLE_MS', 50),
        ],
        // Node heap for building a release candidate (react-fancy needs more than the default).
        'build_memory_mb' => (int) env('FLABS_KIT_SITE_BUILD_MEMORY_MB', 8192),
        'widths' => [375, 768, 1280],
    ],

    /*
    | The `sidecar-auth` benchmark (App\Lab\Sidecar). Its Laravel host is the
    | starter kit with the fancy-service-token candidate and nothing else,
    | built once per key under `root`; its run directories live with the kit
    | runs (kit_site.root/runs/lane-<id>) so the run page shows them.
    */
    'sidecar' => [
        'root' => env('FLABS_SIDECAR_ROOT', storage_path('app/sidecar')),
        'timeout' => (int) env('FLABS_SIDECAR_TIMEOUT', 300),
        // How long the previous key stays inside its grace window after the
        // sidecar starts: long enough for the in-window scenarios to run.
        'grace_s' => (int) env('FLABS_SIDECAR_GRACE', 20),
    ],

    /*
    | The `passkeys` benchmark (App\Lab\Passkeys). A Laravel host (the starter
    | kit with the fancy-passkeys-php candidate) and a Node host (the
    | fancy-passkeys-js candidate) each serve a browser app built from the
    | fancy-passkeys-ui candidate, driven in the sidecar's headless browser with
    | Chromium's virtual WebAuthn authenticator. Hosts, the fixture project and
    | the candidates live under `root`; run directories live with the kit runs.
    */
    'passkeys' => [
        'root' => env('FLABS_PASSKEYS_ROOT', storage_path('app/passkeys')),
        'timeout' => (int) env('FLABS_PASSKEYS_TIMEOUT', 600),
    ],

    /*
    | The `cowork` benchmark (App\Lab\Cowork): its Laravel host (the starter kit
    | + the fancy-cowork-php candidate), its browser fixture, and the
    | fancy-cowork-php candidate tree all live under `root`; run directories
    | live with the kit runs.
    */
    'cowork' => [
        'root' => env('FLABS_COWORK_ROOT', storage_path('app/cowork')),
        'timeout' => (int) env('FLABS_COWORK_TIMEOUT', 600),
        // `fancy-sockets` is the default: a pinned commit, one loopback process
        // and one app per run, with direct presence and a stamped sender.
        // FLABS_COWORK_SOCKETS=genie selects Genie's shared WebSockets service
        // instead, with presence routed through the server.
        'sockets' => [
            'server' => env('FLABS_COWORK_SOCKETS', 'fancy-sockets'),
            'commit' => env('FLABS_COWORK_SOCKETS_COMMIT', 'f7b1dc18d6ef230cc961b1b17f739dc24ede7acf'),
            'git' => env('FLABS_GIT', 'git'),
            'build_timeout_seconds' => (int) env('FLABS_SOCKET_CANDIDATE_BUILD_TIMEOUT_SECONDS', 900),
            'measurement_timeout_ms' => (int) env('FLABS_SOCKET_MEASUREMENT_TIMEOUT_MS', 5000),
        ],
    ],

    /*
    | The `agent-chat` benchmark (App\Lab\AgentChat): its Laravel host (the
    | starter kit + the fancy-chat-php and fancy-chat-prism-php candidates +
    | prism-graph), its browser fixture (the fancy-chat-ui and fancy-chat-js
    | candidates) and the candidates themselves live under `root`; run
    | directories live with the kit runs. `timeout` is the whole driver, in s.
    */
    'agent_chat' => [
        'root' => env('FLABS_AGENT_CHAT_ROOT', storage_path('app/agent-chat')),
        'timeout' => (int) env('FLABS_AGENT_CHAT_TIMEOUT', 900),
        'graph_execution' => [
            'bytes' => (int) env('FLABS_AGENT_CHAT_GRAPH_BYTES', 4194304),
            'events' => (int) env('FLABS_AGENT_CHAT_GRAPH_EVENTS', 4096),
            'trace_depth' => (int) env('FLABS_AGENT_CHAT_GRAPH_TRACE_DEPTH', 64),
        ],
    ],

    /*
    | The `cli` benchmark (App\Lab\Cli): its fixture project (the packed
    | fancy-cli candidate), the candidate itself and each lane's scratch app live
    | under `root`; run directories live with the kit runs. `timeout` is the
    | whole driver, in seconds.
    */
    'cli' => [
        'root' => env('FLABS_CLI_ROOT', storage_path('app/cli')),
        'timeout' => (int) env('FLABS_CLI_TIMEOUT', 900),
    ],

    /*
    | The `fun-lab` benchmark (App\Lab\FunLab): its Laravel host (the starter
    | kit with the laravel-fun-lab candidate) and the candidate tree live under
    | `root`; run directories live with the kit runs. `timeout` is the whole
    | season, in seconds.
    */
    'fun_lab' => [
        'root' => env('FLABS_FUN_LAB_ROOT', storage_path('app/fun-lab')),
        'timeout' => (int) env('FLABS_FUN_LAB_TIMEOUT', 300),
    ],

    /*
    | The `sign` benchmark (App\Lab\Sign): its Laravel host (the starter kit
    | with the fancy-sign and fine-print candidates) and its browser fixture
    | (the fancy-sign-ui candidate) live under `root`; run directories live
    | with the kit runs. `timeout` is the whole driven ceremony, in seconds.
    */
    'sign' => [
        'root' => env('FLABS_SIGN_ROOT', storage_path('app/sign')),
        'timeout' => (int) env('FLABS_SIGN_TIMEOUT', 600),
    ],

    /*
    | The `template` benchmark (App\Lab\Template): its Composer host (the
    | fancy-template candidate on a path repository, fine-print from Packagist)
    | and the driver's time limit.
    */
    'template' => [
        'root' => env('FLABS_TEMPLATE_ROOT', storage_path('app/template')),
        'timeout' => (int) env('FLABS_TEMPLATE_TIMEOUT', 300),
        // template-builder-v1: a headless browser builds the quote, so it needs longer.
        'builder_timeout' => (int) env('FLABS_TEMPLATE_BUILDER_TIMEOUT', 600),
    ],

    // Retained trading artifacts and finite plain Node consumer bounds.
    'trading_core' => [
        'root' => env('FLABS_TRADING_CORE_ROOT', storage_path('app/trading-core')),
        'install_timeout' => (int) env('FLABS_TRADING_CORE_INSTALL_TIMEOUT', 180),
        'timeout' => (int) env('FLABS_TRADING_CORE_TIMEOUT', 60),
        'max_result_bytes' => (int) env('FLABS_TRADING_CORE_RESULT_BYTES', 2097152),
        'max_error_chars' => (int) env('FLABS_TRADING_CORE_ERROR_CHARS', 2048),
        'max_sources' => (int) env('FLABS_TRADING_CORE_SOURCES', 32),
        'max_functions' => (int) env('FLABS_TRADING_CORE_FUNCTIONS', 1024),
    ],

    // Retained Node MCP artifacts and finite stdio bounds. Run receipts use
    // kit_site.root so the existing artifact pages serve them.
    'flow_mcp' => [
        'root' => env('FLABS_FLOW_MCP_ROOT', storage_path('app/flow-mcp-node')),
        'timeout' => (int) env('FLABS_FLOW_MCP_TIMEOUT', 180),
        'timeout_ms' => (int) env('FLABS_FLOW_MCP_REPLY_MS', 15000),
        'total_timeout_ms' => (int) env('FLABS_FLOW_MCP_TOTAL_MS', 150000),
        'stop_timeout_ms' => (int) env('FLABS_FLOW_MCP_STOP_MS', 5000),
        'max_frame_bytes' => (int) env('FLABS_FLOW_MCP_FRAME_BYTES', 1048576),
        'max_exchanges' => (int) env('FLABS_FLOW_MCP_EXCHANGES', 100),
        'max_coverage_files' => (int) env('FLABS_FLOW_MCP_COVERAGE_FILES', 10),
        'max_coverage_bytes' => (int) env('FLABS_FLOW_MCP_COVERAGE_BYTES', 16777216),
    ],

    // Python catalog candidate retention and finite HTTP consumer bounds.
    'catalog_python' => [
        'root' => env('FLABS_CATALOG_PYTHON_ROOT', storage_path('app/catalog-python')),
        'timeout' => (int) env('FLABS_CATALOG_PYTHON_TIMEOUT', 120),
        'http_timeout' => (int) env('FLABS_CATALOG_HTTP_TIMEOUT', 5),
        'max_body_bytes' => (int) env('FLABS_CATALOG_BODY_BYTES', 2097152),
        'max_requests' => (int) env('FLABS_CATALOG_REQUESTS', 100),
    ],

    // Finite Python feature consumer: process and HTTP timeouts are seconds.
    'features_python' => [
        'root' => env('FLABS_FEATURES_PYTHON_ROOT', storage_path('app/features-python')),
        'timeout' => (int) env('FLABS_FEATURES_PYTHON_TIMEOUT', 120),
        'http_timeout' => (int) env('FLABS_FEATURES_HTTP_TIMEOUT', 5),
        'max_body_bytes' => (int) env('FLABS_FEATURES_BODY_BYTES', 2097152),
        'max_requests' => (int) env('FLABS_FEATURES_REQUESTS', 100),
    ],

    // Finite Python PDF upload processor; PHP supplies independent fixtures/readbacks.
    'pdf_reader_python' => [
        'root' => env('FLABS_PDF_READER_PYTHON_ROOT', storage_path('app/pdf-reader-python')),
        'timeout' => (int) env('FLABS_PDF_READER_PYTHON_TIMEOUT', 180),
        'max_file_bytes' => (int) env('FLABS_PDF_READER_MAX_FILE_BYTES', 8388608),
        'php' => env('FLABS_PDF_READER_PHP', PHP_BINARY),
        'composer' => env('FLABS_PDF_READER_COMPOSER', 'composer'),
        'php_version' => env('FLABS_PDF_READER_PHP_VERSION', '>=0.11 <1.0'),
    ],

    // Finite Python chat consumer: process and HTTP timeouts are seconds.
    'chat_python' => [
        'root' => env('FLABS_CHAT_PYTHON_ROOT', storage_path('app/chat-python')),
        'timeout' => (int) env('FLABS_CHAT_PYTHON_TIMEOUT', 120),
        'http_timeout' => (int) env('FLABS_CHAT_HTTP_TIMEOUT', 5),
        'max_body_bytes' => (int) env('FLABS_CHAT_BODY_BYTES', 2097152),
    ],

    // Production PWA lifecycle: timeout is seconds; readiness, settle and poll
    // intervals are milliseconds.
    // Finite catalog consumers and their local HTTP Stripe stand-in.
    'catalog_http' => [
        'root' => env('FLABS_CATALOG_HTTP_ROOT', storage_path('app/catalog-http')),
        'php' => env('FLABS_CATALOG_HTTP_PHP', PHP_BINARY),
        'timeout' => (int) env('FLABS_CATALOG_HTTP_TIMEOUT', 120),
        'timeout_ms' => (int) env('FLABS_CATALOG_CONSUMER_TIMEOUT_MS', 60000),
        'stop_timeout_ms' => (int) env('FLABS_CATALOG_STOP_TIMEOUT_MS', 5000),
        'http_timeout_ms' => (int) env('FLABS_CATALOG_REQUEST_TIMEOUT_MS', 5000),
        'max_body_bytes' => (int) env('FLABS_CATALOG_HTTP_BODY_BYTES', 2097152),
        'max_requests' => (int) env('FLABS_CATALOG_HTTP_REQUESTS', 100),
        'max_log_bytes' => (int) env('FLABS_CATALOG_HTTP_LOG_BYTES', 2097152),
        'poll_ms' => (int) env('FLABS_CATALOG_HTTP_POLL_MS', 20),
        'max_coverage_files' => (int) env('FLABS_CATALOG_HTTP_COVERAGE_FILES', 20),
        'max_coverage_bytes' => (int) env('FLABS_CATALOG_HTTP_COVERAGE_BYTES', 16777216),
    ],

    // An actual owned PTY and bounded external MCP consumer. Millisecond
    // deadlines leave a stop margin before the outer timeout in seconds.
    'tui' => [
        'root' => env('FLABS_TUI_ROOT', storage_path('app/tui-consumer')),
        'timeout' => (int) env('FLABS_TUI_TIMEOUT', 120),
        'total_timeout_ms' => (int) env('FLABS_TUI_TOTAL_TIMEOUT_MS', 90000),
        'step_timeout_ms' => (int) env('FLABS_TUI_STEP_TIMEOUT_MS', 10000),
        'call_timeout_ms' => (int) env('FLABS_TUI_CALL_TIMEOUT_MS', 3000),
        'stop_timeout_ms' => (int) env('FLABS_TUI_STOP_TIMEOUT_MS', 5000),
        'poll_ms' => (int) env('FLABS_TUI_POLL_MS', 20),
        'max_frame_bytes' => (int) env('FLABS_TUI_FRAME_BYTES', 262144),
        'max_total_bytes' => (int) env('FLABS_TUI_PROTOCOL_BYTES', 4194304),
        'max_output_bytes' => (int) env('FLABS_TUI_OUTPUT_BYTES', 2097152),
        'max_exchanges' => (int) env('FLABS_TUI_EXCHANGES', 1000),
        'max_connections' => (int) env('FLABS_TUI_CONNECTIONS', 1),
        'max_error_chars' => (int) env('FLABS_TUI_ERROR_CHARS', 2000),
        'max_coverage_files' => (int) env('FLABS_TUI_COVERAGE_FILES', 20),
        'max_coverage_bytes' => (int) env('FLABS_TUI_COVERAGE_BYTES', 33554432),
    ],

    // A finite generated-audio browser consumer, with no device access.
    'audio' => [
        'root' => env('FLABS_AUDIO_ROOT', storage_path('app/audio-consumer')),
        'timeout' => (int) env('FLABS_AUDIO_TIMEOUT', 150),
        'total_timeout_ms' => (int) env('FLABS_AUDIO_TOTAL_TIMEOUT_MS', 120000),
        'step_timeout_ms' => (int) env('FLABS_AUDIO_STEP_TIMEOUT_MS', 15000),
        'stop_timeout_ms' => (int) env('FLABS_AUDIO_STOP_TIMEOUT_MS', 5000),
        'poll_ms' => (int) env('FLABS_AUDIO_POLL_MS', 20),
        'max_error_chars' => (int) env('FLABS_AUDIO_ERROR_CHARS', 2000),
        'max_coverage_bytes' => (int) env('FLABS_AUDIO_COVERAGE_BYTES', 33554432),
        'max_requests' => (int) env('FLABS_AUDIO_REQUESTS', 256),
        'max_response_bytes' => (int) env('FLABS_AUDIO_RESPONSE_BYTES', 16777216),
    ],

    'pwa' => [
        'root' => env('FLABS_PWA_ROOT', storage_path('app/pwa')),
        'timeout' => (int) env('FLABS_PWA_TIMEOUT', 180),
        'ready_timeout' => (int) env('FLABS_PWA_READY_TIMEOUT', 20000),
        'settle_ms' => (int) env('FLABS_PWA_SETTLE_MS', 1000),
        'poll_interval' => (int) env('FLABS_PWA_POLL_INTERVAL', 5000),
        'width' => (int) env('FLABS_PWA_WIDTH', 1024),
        'height' => (int) env('FLABS_PWA_HEIGHT', 768),
        'max_console_entries' => (int) env('FLABS_PWA_MAX_CONSOLE_ENTRIES', 100),
        'max_requests' => (int) env('FLABS_PWA_MAX_REQUESTS', 1000),
    ],

    'screens_template' => [
        'build_timeout' => (int) env('FLABS_SCREENS_TEMPLATE_BUILD_TIMEOUT', 600),
        'timeout' => (int) env('FLABS_SCREENS_TEMPLATE_TIMEOUT', 180),
        'ready_timeout' => (int) env('FLABS_SCREENS_TEMPLATE_READY_TIMEOUT', 20000),
        'width' => (int) env('FLABS_SCREENS_TEMPLATE_WIDTH', 1280),
        'height' => (int) env('FLABS_SCREENS_TEMPLATE_HEIGHT', 1000),
        'max_console_entries' => (int) env('FLABS_SCREENS_TEMPLATE_MAX_CONSOLE_ENTRIES', 100),
        'geometry_tolerance' => (float) env('FLABS_SCREENS_TEMPLATE_GEOMETRY_TOLERANCE', 1),
        'path_samples' => (int) env('FLABS_SCREENS_TEMPLATE_PATH_SAMPLES', 17),
    ],

    'code_editor' => [
        'root' => env('FLABS_CODE_EDITOR_ROOT', storage_path('app/code-editor')),
        'timeout' => (int) env('FLABS_CODE_EDITOR_TIMEOUT', 900),
        'ready_timeout' => (int) env('FLABS_CODE_EDITOR_READY_TIMEOUT', 120000),
        'width' => (int) env('FLABS_CODE_EDITOR_WIDTH', 1000),
        'height' => (int) env('FLABS_CODE_EDITOR_HEIGHT', 600),
        'long_lines' => (int) env('FLABS_CODE_EDITOR_LONG_LINES', 180),
        'max_console_entries' => (int) env('FLABS_CODE_EDITOR_MAX_CONSOLE_ENTRIES', 100),
        'gutter_viewport_height' => (int) env('FLABS_CODE_EDITOR_GUTTER_VIEWPORT_HEIGHT', 900),
        'max_gutter_rows' => (int) env('FLABS_CODE_EDITOR_MAX_GUTTER_ROWS', 256),
        'max_colour_nodes' => (int) env('FLABS_CODE_EDITOR_MAX_COLOUR_NODES', 10000),
        'caret_tolerance_px' => (float) env('FLABS_CODE_EDITOR_CARET_TOLERANCE_PX', 4),
    ],

    'native_ui' => [
        'root' => env('FLABS_NATIVE_UI_ROOT', storage_path('app/native-ui')),
        'command_timeout' => (int) env('FLABS_NATIVE_UI_COMMAND_TIMEOUT', 1800),
        'case_timeout_ms' => (int) env('FLABS_NATIVE_UI_CASE_TIMEOUT_MS', 30000),
        'map_bytes' => (int) env('FLABS_NATIVE_UI_MAP_BYTES', 134217728),
        'receipt_bytes' => (int) env('FLABS_NATIVE_UI_RECEIPT_BYTES', 4194304),
        'device_timeout' => (int) env('FLABS_NATIVE_UI_DEVICE_TIMEOUT', 15),
        'device_response_bytes' => (int) env('FLABS_NATIVE_UI_DEVICE_RESPONSE_BYTES', 1048576),
        'device_max_runs' => (int) env('FLABS_NATIVE_UI_DEVICE_MAX_RUNS', 20),
        'device_max_jobs' => (int) env('FLABS_NATIVE_UI_DEVICE_MAX_JOBS', 20),
    ],
    'devtools' => [
        'root' => env('FLABS_DEVTOOLS_ROOT', storage_path('app/devtools')),
        'timeout' => (int) env('FLABS_DEVTOOLS_TIMEOUT', 300),
        'ready_timeout' => (int) env('FLABS_DEVTOOLS_READY_TIMEOUT', 15000),
        'max_console_entries' => (int) env('FLABS_DEVTOOLS_MAX_CONSOLE_ENTRIES', 100),
        'width' => (int) env('FLABS_DEVTOOLS_WIDTH', 1280),
        'height' => (int) env('FLABS_DEVTOOLS_HEIGHT', 900),
    ],
    'heuristics_collector' => [
        'root' => env('FLABS_HEURISTICS_COLLECTOR_ROOT', storage_path('app/heuristics-collector')),
        'timeout' => (int) env('FLABS_HEURISTICS_COLLECTOR_TIMEOUT', 240),
        'ready_timeout' => (int) env('FLABS_HEURISTICS_COLLECTOR_READY_TIMEOUT', 30),
        'poll_timeout' => (int) env('FLABS_HEURISTICS_COLLECTOR_POLL_TIMEOUT', 20),
        'quiet_ms' => (int) env('FLABS_HEURISTICS_COLLECTOR_QUIET_MS', 250),
        'shutdown_timeout' => (int) env('FLABS_HEURISTICS_COLLECTOR_SHUTDOWN_TIMEOUT', 20),
        'max_body_bytes' => (int) env('FLABS_HEURISTICS_COLLECTOR_MAX_BODY_BYTES', 1048576),
        'server_version' => env('FLABS_HEURISTICS_COLLECTOR_SERVER_VERSION', '0.9.0'),
    ],

    // Python heuristics: a retained candidate and a finite cross-origin browser
    // control through the stdlib HTTP bridge. Time limits are seconds.
    'heuristics_python' => [
        'root' => env('FLABS_HEURISTICS_PYTHON_ROOT', storage_path('app/heuristics-python')),
        'prepare_timeout' => (int) env('FLABS_HEURISTICS_PYTHON_PREPARE_TIMEOUT', 300),
        'timeout' => (int) env('FLABS_HEURISTICS_PYTHON_TIMEOUT', 180),
        'ready_timeout' => (int) env('FLABS_HEURISTICS_PYTHON_READY_TIMEOUT', 30),
        'poll_timeout' => (int) env('FLABS_HEURISTICS_PYTHON_POLL_TIMEOUT', 30),
        'shutdown_timeout' => (int) env('FLABS_HEURISTICS_PYTHON_SHUTDOWN_TIMEOUT', 20),
    ],

    /*
    | The `pixel` benchmark (App\Lab\Pixel): its fixture (the packed
    | fancy-pixel candidate) and its Composer host (the fancy-heuristics
    | candidate) live under `root`; run directories live with the kit runs.
    | `timeout` is the whole driven browser session, in seconds.
    */
    'pixel' => [
        'root' => env('FLABS_PIXEL_ROOT', storage_path('app/pixel')),
        'timeout' => (int) env('FLABS_PIXEL_TIMEOUT', 300),
    ],

    // The scripted protocol fixture uses a retained Python candidate and a
    // finite loopback host/browser. Time limits are seconds; size limits bytes.
    'inertia_server' => [
        'root' => env('FLABS_INERTIA_SERVER_ROOT', storage_path('app/inertia-server')),
        'timeout' => (int) env('FLABS_INERTIA_SERVER_TIMEOUT', 240),
        'startup_timeout' => (int) env('FLABS_INERTIA_SERVER_STARTUP_TIMEOUT', 30),
        'shutdown_timeout' => (int) env('FLABS_INERTIA_SERVER_SHUTDOWN_TIMEOUT', 15),
        'request_timeout' => (int) env('FLABS_INERTIA_SERVER_REQUEST_TIMEOUT', 15),
        'max_header_bytes' => (int) env('FLABS_INERTIA_SERVER_MAX_HEADER_BYTES', 16384),
        'max_body_bytes' => (int) env('FLABS_INERTIA_SERVER_MAX_BODY_BYTES', 1048576),
    ],

    // The `language-twins` benchmark (App\Lab\LanguageTwins): each family's PHP
    // and Node projects and the retained candidates live under `root`.
    // `timeout` bounds each language's driver, in seconds.
    'language_twins' => [
        'root' => env('FLABS_LANGUAGE_TWINS_ROOT', storage_path('app/language-twins')),
        'timeout' => (int) env('FLABS_LANGUAGE_TWINS_TIMEOUT', 120),
    ],

    // The `map` benchmark (App\Lab\Map): its fixture project (the packed
    // fancy-map candidate with Leaflet) and candidates live under `root`.
    // `timeout` bounds the driven browser in seconds, `wait_ms` each wait in it.
    'terminal' => [
        'root' => env('FLABS_TERMINAL_ROOT', storage_path('app/terminal')),
        'parser_sizes' => array_map('intval', explode(',', (string) env('FLABS_TERMINAL_PARSER_SIZES', '2048,4096,8192'))),
        'parser_rounds' => (int) env('FLABS_TERMINAL_PARSER_ROUNDS', 5),
        'parser_calibration_us' => (int) env('FLABS_TERMINAL_PARSER_CALIBRATION_US', 50000),
        'parser_max_iterations' => (int) env('FLABS_TERMINAL_PARSER_MAX_ITERATIONS', 32768),
        'parser_warmup_calls' => (int) env('FLABS_TERMINAL_PARSER_WARMUP_CALLS', 8),
        'parser_safety_cpu_us' => (int) env('FLABS_TERMINAL_PARSER_SAFETY_CPU_US', 30000000),
        'parser_timeout_ms' => (int) env('FLABS_TERMINAL_PARSER_TIMEOUT_MS', 60000),
        'parser_growth_max' => (float) env('FLABS_TERMINAL_PARSER_GROWTH_MAX', 2.6),
        'timeout_ms' => (int) env('FLABS_TERMINAL_TIMEOUT_MS', 20000),
        'poll_ms' => (int) env('FLABS_TERMINAL_POLL_MS', 25),
        'max_bytes' => (int) env('FLABS_TERMINAL_MAX_BYTES', 65536),
        'max_resize_probes' => (int) env('FLABS_TERMINAL_MAX_RESIZE_PROBES', 10),
        'max_command_bytes' => (int) env('FLABS_TERMINAL_MAX_COMMAND_BYTES', 128),
        'max_requests' => (int) env('FLABS_TERMINAL_MAX_REQUESTS', 20),
        'max_coverage_files' => (int) env('FLABS_TERMINAL_MAX_COVERAGE_FILES', 64),
        'max_coverage_bytes' => (int) env('FLABS_TERMINAL_MAX_COVERAGE_BYTES', 16777216),
        'max_functions' => (int) env('FLABS_TERMINAL_MAX_FUNCTIONS', 200000),
        'max_startup_files' => (int) env('FLABS_TERMINAL_MAX_STARTUP_FILES', 64),
        'max_packed_files' => (int) env('FLABS_TERMINAL_MAX_PACKED_FILES', 4096),
        'max_packed_bytes' => (int) env('FLABS_TERMINAL_MAX_PACKED_BYTES', 128 * 1024 * 1024),
        'build_timeout_seconds' => (int) env('FLABS_TERMINAL_BUILD_TIMEOUT_SECONDS', 180),
        'capture_timeout_seconds' => (float) env('FLABS_TERMINAL_CAPTURE_TIMEOUT_SECONDS', 180),
        'max_receipt_bytes' => (int) env('FLABS_TERMINAL_MAX_RECEIPT_BYTES', 2 * 1024 * 1024),
    ],

    'map' => [
        'root' => env('FLABS_MAP_ROOT', storage_path('app/map')),
        'timeout' => (int) env('FLABS_MAP_TIMEOUT', 600),
        'wait_ms' => (int) env('FLABS_MAP_WAIT_MS', 10000),
    ],

    // The scripted screens consumer uses only an isolated fixture and loopback.
    // Whole-run timeout is seconds; browser/SSR action limits are milliseconds.
    'screens' => [
        'root' => env('FLABS_SCREENS_ROOT', storage_path('app/screens')),
        'timeout' => (int) env('FLABS_SCREENS_TIMEOUT', 120),
        'action_timeout_ms' => (int) env('FLABS_SCREENS_ACTION_TIMEOUT_MS', 10000),
        'ssr_timeout_ms' => (int) env('FLABS_SCREENS_SSR_TIMEOUT_MS', 10000),
        'diagnostic_limit' => (int) env('FLABS_SCREENS_DIAGNOSTIC_LIMIT', 20),
        'diagnostic_chars' => (int) env('FLABS_SCREENS_DIAGNOSTIC_CHARS', 1000),
        'settle_frames' => (int) env('FLABS_SCREENS_SETTLE_FRAMES', 30),
        'stable_frames' => (int) env('FLABS_SCREENS_STABLE_FRAMES', 3),
        'quiet_window_ms' => (int) env('FLABS_SCREENS_QUIET_WINDOW_MS', 750),
    ],

    /*
    | The `http-guard` benchmark (App\Lab\HttpGuard): its Laravel host (the
    | starter kit with the fancy-http-guard candidate) and the candidate tree
    | live under `root`; run directories live with the kit runs. The FastAPI
    | host runs under the lanes venv, the normaliser from the lab's
    | node_modules. `timeout` bounds the normaliser's Node process, in seconds.
    */
    'http_guard' => [
        'root' => env('FLABS_HTTP_GUARD_ROOT', storage_path('app/http-guard')),
        'timeout' => (int) env('FLABS_HTTP_GUARD_TIMEOUT', 120),
    ],

    /*
    | The `git-adapter` benchmark (App\Lab\GitAdapter): each provider's Composer
    | host (the PHP adapter candidate), Node fixture (the packed TypeScript
    | adapter candidate) and the candidate trees live under `root`; run
    | directories live with the kit runs. `timeout` bounds each twin's driver
    | process, in seconds.
    */
    'git_adapter' => [
        'root' => env('FLABS_GIT_ADAPTER_ROOT', storage_path('app/git-adapter')),
        'timeout' => (int) env('FLABS_GIT_ADAPTER_TIMEOUT', 300),
    ],

    /*
    | The `laravel-jobs` benchmark (App\Lab\LaravelJobs): its Laravel host (the
    | starter kit with the laravel-jobs candidate and the committed host
    | overlay lanes/laravel-jobs/host) and the candidate trees live under
    | `root`; run directories live with the kit runs. `timeout` bounds each
    | driver process (the in-process PHP scenarios, the Node client leg), and
    | the host's migrate and seed, in seconds.
    */
    'laravel_jobs' => [
        'root' => env('FLABS_LARAVEL_JOBS_ROOT', storage_path('app/laravel-jobs')),
        'timeout' => (int) env('FLABS_LARAVEL_JOBS_TIMEOUT', 300),
    ],

    /*
    | The `laravel-host` benchmarks (App\Lab\LaravelHost): fancy-seo,
    | laravel-courses, fancy-mlm-php and fancy-live, each in its own Laravel
    | host (the starter kit, the candidate and the committed overlay
    | lanes/laravel-host/<lane>/host), built under `root`/<lane>, so building
    | one never evicts another's. Candidate trees live under `root`/candidates.
    | `timeout` bounds each driver process and the host's migrate and seed.
    */
    'laravel_host' => [
        'teachers_receipt_bytes' => (int) env('FLABS_TEACHERS_RECEIPT_BYTES', 1048576),
        'teachers_trace_records' => (int) env('FLABS_TEACHERS_TRACE_RECORDS', 512),
        // Bounds for the separate HTTP-only FMS consumer and its execution receipts.
        'fms_startup_timeout' => (int) env('FLABS_FMS_STARTUP_TIMEOUT', 60),
        'fms_request_timeout' => (int) env('FLABS_FMS_REQUEST_TIMEOUT', 20),
        'fms_receipt_bytes' => (int) env('FLABS_FMS_RECEIPT_BYTES', 1048576),
        'fms_trace_bytes' => (int) env('FLABS_FMS_TRACE_BYTES', 1048576),
        'fms_trace_records' => (int) env('FLABS_FMS_TRACE_RECORDS', 512),
        'matcher_budget_ms' => (int) env('FLABS_LARAVEL_HOST_MATCHER_BUDGET_MS', 1000),
        'root' => env('FLABS_LARAVEL_HOST_ROOT', storage_path('app/laravel-host')),
        'timeout' => (int) env('FLABS_LARAVEL_HOST_TIMEOUT', 300),
    ],

    /*
    | The hash-chain consumer uses an isolated Composer candidate and its own
    | SQLite file or generated PostgreSQL database. The maintenance transport
    | never becomes a Laravel application connection or a saved report field.
    */
    'chart_mail' => [
        'root' => env('FLABS_CHART_MAIL_ROOT', storage_path('app/chart-mail')),
        'cms_version' => env('FLABS_CHART_MAIL_CMS_VERSION', '0.13.0'),
        'fine_print_version' => env('FLABS_CHART_MAIL_FINE_PRINT_VERSION', '0.10.0'),
        'laravel_version' => env('FLABS_CHART_MAIL_LARAVEL_VERSION', '^13.0'),
        'width' => (int) env('FLABS_CHART_MAIL_WIDTH', 420),
        'height' => (int) env('FLABS_CHART_MAIL_HEIGHT', 280),
        'density' => (float) env('FLABS_CHART_MAIL_DENSITY', 2),
        'refusal_pixels' => (int) env('FLABS_CHART_MAIL_REFUSAL_PIXELS', 1000),
        'refusal_points' => (int) env('FLABS_CHART_MAIL_REFUSAL_POINTS', 3),
        'timeout' => (int) env('FLABS_CHART_MAIL_TIMEOUT', 180),
        'worker_timeout' => (int) env('FLABS_CHART_MAIL_WORKER_TIMEOUT', 90),
        'max_artifact_bytes' => (int) env('FLABS_CHART_MAIL_MAX_ARTIFACT_BYTES', 8388608),
        'max_decode_pixels' => (int) env('FLABS_CHART_MAIL_MAX_DECODE_PIXELS', 4000000),
        'max_header_bytes' => (int) env('FLABS_CHART_MAIL_MAX_HEADER_BYTES', 32768),
        'mime_depth' => (int) env('FLABS_CHART_MAIL_MIME_DEPTH', 8),
        'mime_parts' => (int) env('FLABS_CHART_MAIL_MIME_PARTS', 32),
        'min_bar_height_px' => (int) env('FLABS_CHART_MAIL_MIN_BAR_HEIGHT_PX', 16),
        'min_bar_width_px' => (int) env('FLABS_CHART_MAIL_MIN_BAR_WIDTH_PX', 16),
        'ratio_tolerance' => (float) env('FLABS_CHART_MAIL_RATIO_TOLERANCE', 0.035),
        'slot_tolerance' => (float) env('FLABS_CHART_MAIL_SLOT_TOLERANCE', 0.1),
        'baseline_tolerance_px' => (int) env('FLABS_CHART_MAIL_BASELINE_TOLERANCE_PX', 3),
    ],

    'hash_chain' => [
        'root' => env('FLABS_HASH_CHAIN_ROOT', storage_path('app/hash-chain')),
        'package_repos' => env('FLABS_HASH_CHAIN_PACKAGE_REPOS', base_path('..')),
        'timeout' => (int) env('FLABS_HASH_CHAIN_TIMEOUT', 300),
        'process_timeout' => (int) env('FLABS_HASH_CHAIN_PROCESS_TIMEOUT', 30),
        'max_result_bytes' => (int) env('FLABS_HASH_CHAIN_MAX_RESULT_BYTES', 524288),
        'max_evidence_bytes' => (int) env('FLABS_HASH_CHAIN_MAX_EVIDENCE_BYTES', 4194304),
        'poll_ms' => (int) env('FLABS_HASH_CHAIN_POLL_MS', 20),
        'sqlite_busy_timeout_ms' => (int) env('FLABS_HASH_CHAIN_SQLITE_BUSY_TIMEOUT_MS', 3000),
        'database_timeout_ms' => (int) env('FLABS_HASH_CHAIN_DATABASE_TIMEOUT_MS', 10000),
        'connect_timeout' => (int) env('FLABS_HASH_CHAIN_CONNECT_TIMEOUT', 5),
        'postgres_start_timeout' => (int) env('FLABS_HASH_CHAIN_POSTGRES_START_TIMEOUT', 30),
        'postgres_stop_timeout' => (int) env('FLABS_HASH_CHAIN_POSTGRES_STOP_TIMEOUT', 15),
        'postgres_bin' => env('FLABS_HASH_CHAIN_POSTGRES_BIN', ''),
        // Used only by the explicit throwaway-database factory, never a Laravel connection.
        'postgres_admin' => [
            'host' => env('FLABS_HASH_CHAIN_POSTGRES_HOST', env('DB_HOST', '')),
            'port' => env('FLABS_HASH_CHAIN_POSTGRES_PORT', env('DB_PORT', '')),
            'username' => env('FLABS_HASH_CHAIN_POSTGRES_USERNAME', env('DB_USERNAME', '')),
            'password' => env('FLABS_HASH_CHAIN_POSTGRES_PASSWORD', env('DB_PASSWORD', '')),
        ],
    ],

    'agent_flo' => [
        'root' => env('FLABS_AGENT_FLO_ROOT', storage_path('app/agent-flo')),
        'timeout' => (int) env('FLABS_AGENT_FLO_TIMEOUT', 180),
        'max_steps' => (int) env('FLABS_AGENT_FLO_MAX_STEPS', 12),
        'max_responses' => (int) env('FLABS_AGENT_FLO_MAX_RESPONSES', 128),
        'max_result_bytes' => (int) env('FLABS_AGENT_FLO_MAX_RESULT_BYTES', 65536),
        'max_evidence_bytes' => (int) env('FLABS_AGENT_FLO_MAX_EVIDENCE_BYTES', 1048576),
        'race_timeout' => (int) env('FLABS_AGENT_FLO_RACE_TIMEOUT', 15),
        'race_poll_ms' => (int) env('FLABS_AGENT_FLO_RACE_POLL_MS', 10),
        'sqlite_busy_timeout_ms' => (int) env('FLABS_AGENT_FLO_SQLITE_BUSY_TIMEOUT_MS', 10000),
    ],

    /*
    | The connector-forward Composer Inbox host, packed Node twin and candidate
    | tree live under `root`. `timeout` bounds each twin's driver, in seconds.
    */
    'connector_forward' => [
        'root' => env('FLABS_CONNECTOR_FORWARD_ROOT', storage_path('app/connector-forward')),
        'timeout' => (int) env('FLABS_CONNECTOR_FORWARD_TIMEOUT', 300),
    ],

    /*
    | The owner's passkey step-up before Change Council owner actions
    | (App\Lab\Owner\PasskeyStepUp, owner 2026-11-13). Every owner action is
    | gated by default; `actions` narrows it (OwnerAction constant values).
    | FLABS_STEP_UP=false turns it off and is meant for nothing but an
    | emergency: with it off, anything that reaches the lab acts as the owner.
    */
    'step_up' => [
        'enabled' => (bool) env('FLABS_STEP_UP', true),
        'actions' => OwnerAction::ALL,
    ],

    // This named Node reference has no provider calls or model review.
    'flow_ux' => [
        'root' => env('FLABS_FLOW_UX_ROOT', storage_path('app/flow-ux')),
        'prepare_timeout_seconds' => (int) env('FLABS_FLOW_UX_PREPARE_TIMEOUT', 120),
        'timeout_seconds' => (int) env('FLABS_FLOW_UX_TIMEOUT', 120),
        'max_functions' => (int) env('FLABS_FLOW_UX_MAX_FUNCTIONS', 256),
        'max_source_bytes' => (int) env('FLABS_FLOW_UX_MAX_SOURCE_BYTES', 10 * 1024 * 1024),
        'max_artifact_bytes' => (int) env('FLABS_FLOW_UX_MAX_ARTIFACT_BYTES', 64 * 1024 * 1024),
        'max_artifact_files' => (int) env('FLABS_FLOW_UX_MAX_ARTIFACT_FILES', 4096),
    ],

    'renderer' => [
        'soffice' => env('FLABS_SOFFICE', OfficeBinary::discover((string) env('ProgramFiles', ''))),
        'timeout' => (int) env('FLABS_RENDER_TIMEOUT', 120),
    ],
];
