/**
 * The shapes the lab pages receive, written ONCE.
 *
 * Each page used to declare its own copy of "a test" — camelCase on one page,
 * snake_case on the next, the built-ins in a third shape — so a field added on
 * the server reached some pages and silently not others. The server now has one
 * presenter (`TestPresenter`), and this is its one mirror.
 *
 * Sources, so a reader can check a field rather than trust it:
 *
 * - `TestSpec`           — `TestPresenter::spec()`
 * - `TestLane`           — `TestLanes::shape()`
 * - `LaneResult`         — `TestPresenter::laneResult()`
 * - `Run` / `RunLane`    — `LabRuns::find()` / `LabRuns::shapeLane()`
 * - `Activity`           — `LaneActivity::after()`
 * - `LaneCatalog`        — `TestPresenter::page()['catalog']`
 *
 * Types only: nothing here exists at runtime, so a pure helper can import from
 * it and still run under `node --test`.
 */

import type { SiteReservationChargeTotals } from './siteReservationChargeText';

export type LabName = 'flow' | 'documents' | 'sites';

export type TestStatusValue = 'draft' | 'awaiting_approval' | 'approved' | 'superseded';

/** `pass` and `fail`, or `unknown` when the reviewer could not reach a verdict. */
export type Outcome = 'pass' | 'fail' | 'unknown';

export type LaneStatus = 'queued' | 'running' | 'clean' | 'failed' | 'unjudged' | 'cancelled';

export type Builder = 'model' | 'reference';

/** A test as every surface shows it: the spec half. */
export type TestSpec = {
    id: number;
    key: string;
    /** Set on the tests flabs ships with (`author: builtin`). */
    slug: string | null;
    lab: LabName;
    title: string;
    /** The document kind for a documents test; null for flow. */
    kind: string | null;
    /** The writer package for a documents test; null for flow. */
    package: string | null;
    brief: string;
    structural: string;
    semantic: string;
    mustUseKinds: string[];
    expectsPause: boolean;
    /** The flow test's trigger input. An empty list when it has none. */
    input: Record<string, unknown> | unknown[];
    hasReferenceGraph: boolean;
    referenceIds: number[];
    status: TestStatusValue | string;
    /** Set on a test retired by `lab:supersede` / Supersede this test: what replaced it, and why. */
    supersededBy?: { id: number; title: string; reason: string; actor: string; at: string } | null;
    revision: number;
    /** `builtin`, `operator` (a person) or `overseer`. */
    author: string;
    digest: string;
    createdAt: string;
    url: string;
};

/**
 * Who approved a test, and when. Null until it is approved. `recorded` is false
 * for an approval made before approvers were recorded (2026-11-07).
 */
export type TestApproval = {
    approvedAt: string | null;
    recorded: boolean;
    approvedBy: { id: number; name: string | null; email: string | null } | null;
    /** An AGENT approved this zero-paid test, under the owner's ruling (q_0c6611d8). */
    agent?: { name: string; ruling: { question: string; answer?: string; text: string; at: string } | null } | null;
};

/** How a lane is run: a runtime, and a builder that is a model or a control. */
export type LaneConfig = {
    runtime: string;
    builder: Builder | string;
    model: string | null;
    reference: string | null;
    /** Per-page build limit override in USD (website model lanes); null = the config default. */
    page_limit_usd?: number | null;
};

/** A configured lane, as a lane mutation returns it. */
export type TestLane = LaneConfig & {
    id: number;
    test_id: number;
    position: number;
    /** `node · Haiku 4.5`, `php · Reference graph` — the server's wording. */
    label: string;
};

/** A lane's latest settled run, trimmed to what a row shows. */
export type LaneResult = {
    id: number;
    runId: number;
    status: LaneStatus | string;
    label: string;
    score: number | null;
    /** The builder that PRODUCED this result. The lane may have been edited since. */
    builder: Builder | string;
    structural: Outcome | string | null;
    semantic: Outcome | string | null;
    /** The kinds the graph actually used. Empty for documents and for a lane that built nothing. */
    kindsUsed: string[];
    /** The 0L this lane filed (flow model lanes), by its frontmatter id: `0L-0001`. */
    learningId: string | null;
    finishedAt: string | null;
    /** `/runs/{runId}?lane={id}`. */
    url: string;
};

/** A lane as a lab's test list shows it. */
export type SummaryLane = TestLane & { latest: LaneResult | null };

/** A lane as the test page shows it: with why this machine cannot run it, if it cannot. */
export type PageLane = SummaryLane & { refusal: string | null };

/** A test in a lab's list. */
export type RunOutcomeStatus = 'passed' | 'failed' | 'builder_failed' | 'unjudged' | 'cancelled' | 'running' | 'queued';

export type RunHistory = {
    totalRuns: number;
    unlinkedRuns: number;
    unlinkedLanes: number;
    latest: { id: number; url: string; state: string; startedAt: string | null; finishedAt: string | null;
        outcome: { status: RunOutcomeStatus; counts: Record<RunOutcomeStatus, number> }; lanes: LaneResult[] } | null;
};

export type TestSummary = TestSpec & { lanes: SummaryLane[]; runHistory: RunHistory };

export type CatalogOption = { id: string; label: string };

export type LaneCatalog = {
    runtimes: string[];
    models: CatalogOption[];
    references: CatalogOption[];
    /** False for a flow test with no reference graph: there is no control to run. */
    canReference: boolean;
    starter: LaneConfig;
};

export type VerdictReport = { outcome: Outcome | string; reasoning: string; evidence: string[] };

/** SiteRunReport::toArray() evidence. Scores stay null when no review occurred. */
export type SiteReviewVerdict = {
    judged: boolean;
    score: number | null;
    professional: boolean | null;
    dimensions: Record<string, number>;
    gates_hit: string[];
    defects: { location: string; dimension: string; severity: string; description: string }[];
    summary: string;
    not_judged_because: string | null;
    measured: Record<number, { viewportWidth: number; scrollWidth: number; pageHeight: number }>;
    build_cost: number;
    review_cost: number;
    session_cost: number;
    session_limit: number | null;
    pending_cost: number;
    /** The builder's closing call was refused for budget AFTER a ready cms_finish; the page was still judged (run 516). */
    build_closing_refused?: string | null;
    /** Built nodes carrying a worked-example motif, by id or shape. */
    motif_reuse?: import('./status').MotifReuse | null;
    /** Charlotte's design critic (render, critique, revise), counted under the page limit. */
    critic_cost?: number;
    critique?: import('./status').SiteCritique | null;
    page_limit?: number | null;
    build_model: string | null;
    review_model: string;
    /** A builder page's target: the premium reference's running average by the same judge (owner ruling q_940013cf). */
    reference_target?: ReferenceTarget | null;
};

/** ReferenceTarget::measure() plus whether this page meets it. Computed from stored reference scores, never typed in. */
export type ReferenceTarget = {
    measured: boolean;
    overall: number | null;
    visual: number | null;
    samples: number;
    source: { run: number; lane: number; score: number; visual: number }[];
    reference: string;
    review_model: string;
    label: string;
    why_unmeasured: string | null;
    ruling: string;
    meets: boolean | null;
    /** Compared with today's target when the lab page was read, for a page judged before the ruling. */
    read_now?: boolean;
};

export type SiteCapture = { width: number; captured_width: number; height: number; bytes: number; url: string; sha256: string };
export type PageCheck = { code: string; severity: string; message: string; node?: string };

/**
 * What a settled lane stored: `RunReport::toArray()` for flow,
 * `DocRunReport::toArray()` for documents, plus `learning_id` on a flow lane.
 * Every field is optional because a lane that errored stores none of them.
 */
export type LaneReport = {
    /** The test's id. Was `scenario`. */
    test?: number;
    title?: string;
    clean?: boolean;
    structural?: VerdictReport;
    semantic?: VerdictReport;
    filed_at?: string;

    // Flow.
    mode?: string;
    gap?: string | null;
    kinds_used?: string[];
    /** The graph the verdict is about: what the builder exported, or the reference a control ran. */
    exported?: Record<string, unknown> | null;
    /** The 0L this lane filed, by its frontmatter id. */
    learning_id?: string | null;

    // Documents.
    kind?: string;
    package?: string;
    observations?: string[];
    read_as_plain?: boolean;
    artifact?: string | null;
    artifact_run?: string | null;
    read_back?: Record<string, unknown> | null;
    read_back_error?: string | null;

    // Sites.
    site?: SiteReviewVerdict;
    captures?: SiteCapture[];
    checks?: PageCheck[];
    revision?: string | null;

    [key: string]: unknown;
};

/** One lane of one run. */
export type RunLane = {
    id: number;
    run_id: number;
    /** Null for a lane that was not one of the test's configured lanes (CLI, ad hoc). */
    test_lane_id: number | null;
    position: number;
    runtime: string;
    builder: Builder | string;
    model: string | null;
    reference: string | null;
    /** The per-page build limit this lane ran under, when overridden (recorded at queue time). */
    page_limit_usd?: number | null;
    label: string;
    status: LaneStatus | string;
    structural: Outcome | string | null;
    structural_reasoning: string | null;
    semantic: Outcome | string | null;
    semantic_reasoning: string | null;
    report: LaneReport | null;
    reservation_charges?: SiteReservationChargeTotals | null;
    stack: Record<string, unknown> | null;
    error: string | null;
    /** The site this lane left, saved as fancy-cms configuration, when it has one. */
    saved_site_url?: string | null;
    started_at: string | null;
    finished_at: string | null;
};

export type RunMode = 'lane' | 'queue';

/** A run: one lane now, or a queue of lanes run one after another. */
export type Run = {
    review_policy?: 'model' | 'checks';
    id: number;
    test_id: number;
    lab: LabName;
    mode: RunMode | string;
    digest: string;
    lane_order: number[];
    /** `running`, then `done` or `cancelled`. */
    state: string;
    guidance: string | null;
    started_at: string | null;
    finished_at: string | null;
    url: string;
    lanes: RunLane[];
    /** Charlotte's design-critique A/B over this run's lanes (App\Lab\Sites\CritiqueAb); null with no critique. Also `lab:critique-ab`. */
    critique_ab?: import('./status').CritiqueAbSummary | null;
};

export type Activity = {
    id: number;
    kind: string;
    summary: string;
    detail: Record<string, unknown> | null;
    level: 'info' | 'good' | 'bad' | string;
    at: string;
};

export type Reference = { id: number; url: string; description: string | null; error: string | null };

export type ChainEntry = { id: number; revision: number; title: string; digest: string; createdAt: string };

export type KindRow = {
    name: string;
    category: string;
    label: string;
    isHostKind: boolean;
    coverable: boolean;
    uncoverableReason: string | null;
    /** The first approved test that requires this kind. */
    committedBy: { id: number; title: string } | null;
};

export type KindSummary = { rows: KindRow[]; total: number; uncoverable: Record<string, string> };

export type ToolPath = { mode: string; toolCount: number; tools: string[]; gap: string | null; at: string };

export type Writer = { kind: string; package: string; tests: number };

/**
 * Where a lab lives and what it is called. One table, because every page that
 * links back to a lab used to decide it with `lab === 'documents' ? … : …`,
 * which sent every websites test to the flow lab.
 */
export const LABS: Record<LabName, { nav: 'flow' | 'docs' | 'sites'; href: string; name: string }> = {
    flow: { nav: 'flow', href: '/', name: 'Flow lab' },
    documents: { nav: 'docs', href: '/docs', name: 'Documents lab' },
    sites: { nav: 'sites', href: '/sites', name: 'Websites lab' },
};

/** The table entry for a lab name, falling back to the flow lab for an unknown one. */
export function labInfo(lab: string): (typeof LABS)[LabName] {
    return (LABS as Record<string, (typeof LABS)[LabName]>)[lab] ?? LABS.flow;
}
