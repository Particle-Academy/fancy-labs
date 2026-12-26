import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Badge, Button, Callout, Card, Checkbox, Select, Table, Textarea } from '@particle-academy/react-fancy';
import { deleteJson, patchJson, postJson, refusalOf, reloadProps, type Answer } from './http';
import {
    applyChange,
    builderChoices,
    configOf,
    editBlock,
    gateBlock,
    isControl,
    laneRunBlock,
    moveTarget,
    queueBlock,
    queueIds,
    reconcileSelection,
    sameConfig,
    type Gate,
} from './lanes';
import { findingUrl, pageLimitLabel, semanticApplies } from './status';
import { ControlBadge, LaneStatusBadge, VerdictChips } from './Verdict';
import type { LaneCatalog, LaneConfig, PageLane, TestSpec } from './types';

/**
 * A test's lanes: the rows a person adds, edits, reorders, removes and runs.
 *
 * ## Why rows, and not "launch"
 *
 * Lanes used to be a runtime × model matrix frozen into the test and launched
 * all at once, so the only question the page could ask was "all of them?". The
 * questions a person actually has are "run this one again on node", "add a
 * Haiku lane", "queue these three". Each row answers one of them.
 *
 * ## Editing is not behind the gate; running is
 *
 * A lane is how a test is run, not what it asks, so changing one never touches
 * the approval. Only the Run buttons wait for an approved test with an intact
 * digest, and each disabled button says why.
 *
 * ## The server is the source of every row
 *
 * Every change is sent, and the rows are then re-read from the page's props
 * (`lanes` and `catalog`): a lane mutation answers with the stored lanes, but
 * without each lane's refusal or latest result, which only the page carries.
 * While a change is on its way the row shows what was asked for, disabled, so a
 * select does not snap back and forth; a refusal puts the stored value back and
 * says why on the row.
 */

type Busy = 'saving' | 'moving' | 'removing' | 'running';

const option = (o: { id: string; label: string }) => ({ value: o.id, label: o.label });

export function LaneEditor({
    test,
    lanes,
    catalog,
    canRun,
    digestIntact,
    hasRuns = false,
}: {
    test: TestSpec;
    lanes: PageLane[];
    catalog: LaneCatalog;
    canRun: boolean;
    digestIntact: boolean;
    hasRuns?: boolean;
}) {
    const ids = lanes.map((lane) => lane.id);
    const [selected, setSelected] = useState<number[]>(ids);
    const [known, setKnown] = useState<number[]>(ids);
    const [drafts, setDrafts] = useState<Record<number, LaneConfig>>({});
    const [busy, setBusy] = useState<Record<number, Busy>>({});
    const [rowErrors, setRowErrors] = useState<Record<number, string>>({});
    const [guidance, setGuidance] = useState('');
    const [reviewPolicy, setReviewPolicy] = useState('model');
    const [queueing, setQueueing] = useState(false);
    const [queueError, setQueueError] = useState<string | null>(null);

    // A lane added since the page loaded joins the queue; one the person
    // unticked stays unticked; a removed one drops out.
    const idsKey = ids.join(',');
    useEffect(() => {
        setSelected((prev) => reconcileSelection(prev, known, ids));
        setKnown(ids);
        // Keyed on the ids themselves, not the array: every reload builds a new array.
    }, [idsKey]);

    const gate: Gate = { canRun, digestIntact, status: test.status };
    const locked = gateBlock(gate);
    const readOnly = editBlock(test.status);
    const anyBusy = Object.keys(busy).length > 0 || queueing;
    const queue = queueIds(lanes, selected);
    const queueBlocked = queueBlock(gate, lanes, selected)
        ?? (reviewPolicy === 'checks' && lanes.some((lane) => selected.includes(lane.id) && !isControl(lane))
            ? 'Checks and captures only requires reference lanes.' : null);

    const mark = (laneId: number, state: Busy | null) =>
        setBusy((prev) => {
            const next = { ...prev };
            if (state === null) delete next[laneId];
            else next[laneId] = state;

            return next;
        });

    const noteError = (laneId: number, message: string | null) =>
        setRowErrors((prev) => {
            const next = { ...prev };
            if (message === null) delete next[laneId];
            else next[laneId] = message;

            return next;
        });

    const dropDraft = (laneId: number) =>
        setDrafts((prev) => {
            const next = { ...prev };
            delete next[laneId];

            return next;
        });

    /** Send one lane change, then re-read the lanes. A refusal is shown on the row. */
    const mutate = async (laneId: number, state: Busy, request: () => Promise<Answer>, fallback: string) => {
        mark(laneId, state);
        noteError(laneId, null);

        const answer = await request();

        if (answer.ok) {
            await reloadProps(['lanes', 'catalog']);
        } else {
            noteError(laneId, refusalOf(answer, fallback));
        }

        dropDraft(laneId);
        mark(laneId, null);
    };

    const change = (lane: PageLane, patch: Partial<LaneConfig>) => {
        const from = drafts[lane.id] ?? configOf(lane);
        const to = applyChange(from, patch, catalog);

        if (sameConfig(from, to)) return;

        setDrafts((prev) => ({ ...prev, [lane.id]: to }));
        void mutate(lane.id, 'saving', () => patchJson(`/lab/test-lanes/${lane.id}`, to), 'That lane change was refused.');
    };

    const move = (lane: PageLane, direction: 'up' | 'down') => {
        const position = moveTarget(lane.position, direction, lanes.length);
        if (position === null) return;

        void mutate(lane.id, 'moving', () => postJson(`/lab/test-lanes/${lane.id}/move`, { position }), 'The lane could not be moved.');
    };

    const remove = (lane: PageLane) => {
        void mutate(lane.id, 'removing', () => deleteJson(`/lab/test-lanes/${lane.id}`), 'The lane could not be removed.');
    };

    const runLane = async (lane: PageLane) => {
        mark(lane.id, 'running');
        noteError(lane.id, null);

        const answer = await postJson<{ url?: string }>(`/lab/test-lanes/${lane.id}/run`, { guidance, review_policy: reviewPolicy });

        if (answer.ok && typeof answer.json.url === 'string') {
            router.visit(answer.json.url);

            return;
        }

        noteError(lane.id, refusalOf(answer, 'The lane was refused before it started.'));
        mark(lane.id, null);
    };

    const runQueue = async () => {
        setQueueing(true);
        setQueueError(null);

        const answer = await postJson<{ url?: string }>(`/lab/tests/${test.id}/queue`, { lanes: queue, guidance, review_policy: reviewPolicy });

        if (answer.ok && typeof answer.json.url === 'string') {
            router.visit(answer.json.url);

            return;
        }

        setQueueError(refusalOf(answer, 'The queue was refused before anything ran.'));
        setQueueing(false);
    };

    const allSelected = ids.length > 0 && ids.every((id) => selected.includes(id));

    return (
        <Card data-testid="lane-editor">
            <div className="space-y-4 p-4">
                <div className="flex flex-wrap items-baseline gap-2">
                    <div className="text-xs uppercase tracking-wide text-zinc-500">Lanes</div>
                    <span className="text-xs text-zinc-500">
                        {lanes.length} — each runs the same frozen test through a runtime and a builder. Run one now, or tick several
                        and run them as a queue, one after another in this order.
                    </span>
                </div>

                {readOnly && <Callout color="zinc">{readOnly}</Callout>}

                {locked && !readOnly && (
                    <Callout color="amber" data-testid="run-locked">
                        <div className="font-semibold">Running is locked</div>
                        <p className="text-sm">{locked} Lanes can still be edited while you wait.</p>
                    </Callout>
                )}

                {/* ONE steer for both kinds of run, above the buttons that use it. */}
                {test.lab === 'sites' && (
                    <Select
                        id="run-review-policy"
                        label="Review"
                        description="Checks and captures only runs reference pages without model calls. Scores remain unjudged."
                        list={[
                            { value: 'model', label: 'Model review (paid)' },
                            { value: 'checks', label: 'Checks and captures only (zero paid)' },
                        ]}
                        value={reviewPolicy}
                        onValueChange={setReviewPolicy}
                        disabled={anyBusy}
                        data-field="review-policy"
                    />
                )}
                <Textarea
                    id="run-guidance"
                    label="Steer the builders (optional)"
                    description="Sent as a labelled instruction beside the brief and recorded on the run. A steered run is a different measurement from an unsteered one — compare like with like."
                    value={guidance}
                    onValueChange={setGuidance}
                    rows={2}
                    placeholder="e.g. use switch_case rather than nested branches"
                    disabled={queueing}
                    data-field="guidance"
                />

                <Table className="overflow-x-auto" data-testid="lanes">
                    <Table.Head>
                        <Table.Row>
                            <Table.Cell header className="w-16">
                                <Checkbox
                                    id="queue-select-all"
                                    label="#"
                                    checked={allSelected}
                                    indeterminate={selected.length > 0 && !allSelected}
                                    onCheckedChange={(checked) => setSelected(checked ? ids : [])}
                                    disabled={lanes.length === 0 || queueing}
                                    data-action="select-all-lanes"
                                />
                            </Table.Cell>
                            <Table.Cell header>Runtime</Table.Cell>
                            <Table.Cell header>Builder</Table.Cell>
                            <Table.Cell header>Model or control</Table.Cell>
                            <Table.Cell header>Last result</Table.Cell>
                            <Table.Cell header className="text-right">
                                Actions
                            </Table.Cell>
                        </Table.Row>
                    </Table.Head>
                    <Table.Body>
                        {lanes.length === 0 && (
                            <Table.Row>
                                <Table.Cell colSpan={6} className="text-center text-zinc-500">
                                    No lanes. Add one below — a test runs only through its lanes.
                                </Table.Cell>
                            </Table.Row>
                        )}
                        {lanes.map((lane) => {
                            const config = drafts[lane.id] ?? configOf(lane);
                            const state = busy[lane.id];
                            const disabled = state !== undefined || readOnly !== null || queueing;
                            const runBlocked = laneRunBlock(gate, lane)
                                ?? (reviewPolicy === 'checks' && !isControl(lane) ? 'Checks and captures only requires a reference lane.' : null);
                            const error = rowErrors[lane.id];
                            const tray =
                                lane.refusal !== null || error ? (
                                    <div className="space-y-2 px-4 py-2">
                                        {lane.refusal !== null && (
                                            <Callout color="amber" data-testid={`lane-refusal-${lane.id}`}>
                                                This machine cannot run this lane: {lane.refusal}
                                            </Callout>
                                        )}
                                        {error && (
                                            <Callout color="red" data-testid={`lane-error-${lane.id}`}>
                                                <span className="whitespace-pre-wrap">{error}</span>
                                            </Callout>
                                        )}
                                    </div>
                                ) : undefined;

                            return (
                                <Table.Row
                                    key={lane.id}
                                    tray={tray}
                                    expanded={tray !== undefined}
                                    trayTriggerPosition="hidden"
                                    data-lane-id={lane.id}
                                    data-position={lane.position}
                                    data-busy={state ?? undefined}
                                >
                                    <Table.Cell className="align-top">
                                        <Checkbox
                                            id={`queue-select-${lane.id}`}
                                            label={`#${lane.position}`}
                                            checked={selected.includes(lane.id)}
                                            onCheckedChange={(checked) =>
                                                setSelected((prev) => (checked ? [...prev.filter((id) => id !== lane.id), lane.id] : prev.filter((id) => id !== lane.id)))
                                            }
                                            disabled={queueing}
                                            data-action="select-lane"
                                            data-lane-id={lane.id}
                                        />
                                    </Table.Cell>
                                    <Table.Cell className="align-top">
                                        <Select
                                            id={`lane-${lane.id}-runtime`}
                                            label="Runtime"
                                            labelHidden
                                            size="sm"
                                            list={catalog.runtimes}
                                            value={config.runtime}
                                            onValueChange={(runtime) => change(lane, { runtime })}
                                            disabled={disabled}
                                            data-lane-id={lane.id}
                                            data-field="runtime"
                                        />
                                    </Table.Cell>
                                    <Table.Cell className="align-top">
                                        <Select
                                            id={`lane-${lane.id}-builder`}
                                            label="Builder"
                                            labelHidden
                                            size="sm"
                                            list={builderChoices(catalog, config.builder).map(option)}
                                            value={config.builder}
                                            onValueChange={(builder) => change(lane, { builder })}
                                            disabled={disabled}
                                            data-lane-id={lane.id}
                                            data-field="builder"
                                        />
                                    </Table.Cell>
                                    <Table.Cell className="align-top">
                                        <BuilderSelect id={`lane-${lane.id}`} laneId={lane.id} config={config} catalog={catalog} disabled={disabled} onChange={(patch) => change(lane, patch)} />
                                        {test.lab === 'sites' && config.builder === 'model' && (
                                            <div className="mt-1 flex flex-wrap items-center gap-1">
                                                {pageLimitLabel(lane.page_limit_usd) && (
                                                    <Badge color="amber" variant="soft" className="text-[10px]" data-field="page_limit_usd" data-value={lane.page_limit_usd ?? ''}>
                                                        {pageLimitLabel(lane.page_limit_usd)}
                                                    </Badge>
                                                )}
                                                <Button
                                                    size="xs"
                                                    variant="ghost"
                                                    disabled={disabled}
                                                    data-action="set-page-limit"
                                                    data-lane-id={lane.id}
                                                    id={`lane-${lane.id}-page-limit`}
                                                    title="Override this lane's per-page build limit (USD). Empty = the configured default. Never above the sites session cap."
                                                    onClick={() => {
                                                        const answer = window.prompt(
                                                            `Per-page build limit for lane ${lane.id}, in USD. Leave empty for the configured default.`,
                                                            lane.page_limit_usd == null ? '' : String(lane.page_limit_usd),
                                                        );
                                                        if (answer === null) return;
                                                        const value = answer.trim() === '' ? null : Number(answer.trim());
                                                        void mutate(lane.id, 'saving', () => patchJson(`/lab/test-lanes/${lane.id}`, { page_limit_usd: value }), 'That page limit was refused.');
                                                    }}
                                                >
                                                    {lane.page_limit_usd == null ? 'Page limit: default' : 'Change page limit'}
                                                </Button>
                                            </div>
                                        )}
                                    </Table.Cell>
                                    <Table.Cell className="align-top">
                                        <LatestResult lane={lane} lab={test.lab} hasRuns={hasRuns} />
                                    </Table.Cell>
                                    <Table.Cell className="align-top">
                                        <div className="flex flex-wrap items-center justify-end gap-1">
                                            <Button
                                                size="xs"
                                                variant="ghost"
                                                onClick={() => move(lane, 'up')}
                                                disabled={disabled || lane.position === 1}
                                                title="Move up: earlier in a queue"
                                                aria-label={`Move ${lane.label} up`}
                                                data-action="move-lane-up"
                                                data-lane-id={lane.id}
                                                id={`move-lane-up-${lane.id}`}
                                            >
                                                ↑
                                            </Button>
                                            <Button
                                                size="xs"
                                                variant="ghost"
                                                onClick={() => move(lane, 'down')}
                                                disabled={disabled || lane.position === lanes.length}
                                                title="Move down: later in a queue"
                                                aria-label={`Move ${lane.label} down`}
                                                data-action="move-lane-down"
                                                data-lane-id={lane.id}
                                                id={`move-lane-down-${lane.id}`}
                                            >
                                                ↓
                                            </Button>
                                            <Button
                                                size="xs"
                                                variant="ghost"
                                                color="red"
                                                onClick={() => remove(lane)}
                                                disabled={disabled}
                                                data-action="remove-lane"
                                                data-lane-id={lane.id}
                                                id={`remove-lane-${lane.id}`}
                                            >
                                                {state === 'removing' ? 'Removing…' : 'Remove'}
                                            </Button>
                                            <Button
                                                size="xs"
                                                color="violet"
                                                onClick={() => void runLane(lane)}
                                                disabled={runBlocked !== null || anyBusy}
                                                title={runBlocked ?? `Run ${lane.label} now`}
                                                data-action="run-lane"
                                                data-lane-id={lane.id}
                                                data-blocked={runBlocked ?? undefined}
                                                id={`run-lane-${lane.id}`}
                                            >
                                                {state === 'running' ? 'Starting…' : 'Run'}
                                            </Button>
                                        </div>
                                        {state === 'saving' || state === 'moving' ? <div className="mt-1 text-right text-[11px] text-zinc-500">Saving…</div> : null}
                                    </Table.Cell>
                                </Table.Row>
                            );
                        })}
                    </Table.Body>
                </Table>

                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        color="violet"
                        onClick={() => void runQueue()}
                        disabled={queueBlocked !== null || anyBusy}
                        title={queueBlocked ?? undefined}
                        data-action="run-queue"
                        data-blocked={queueBlocked ?? undefined}
                        id="run-queue"
                    >
                        {queueing ? 'Queueing…' : `Run queue (${queue.length} ${queue.length === 1 ? 'lane' : 'lanes'})`}
                    </Button>
                    {queueBlocked !== null && !locked && (
                        <span className="text-xs text-zinc-500" data-testid="queue-blocked">
                            {queueBlocked}
                        </span>
                    )}
                    {!queueBlocked && queue.length > 0 && (
                        <span className="text-xs text-zinc-500">
                            Runs {queue.map((id) => lanes.find((lane) => lane.id === id)?.label).join(' → ')}
                        </span>
                    )}
                </div>
                {queueError && (
                    <Callout color="red" data-testid="queue-error">
                        <span className="whitespace-pre-wrap">{queueError}</span>
                    </Callout>
                )}

                {readOnly === null && <AddLane testId={test.id} catalog={catalog} disabled={queueing} />}
            </div>
        </Card>
    );
}

/** The model select for a model lane, the control select for a control. */
function BuilderSelect({
    id,
    laneId,
    config,
    catalog,
    disabled,
    onChange,
    showLabel = false,
}: {
    id: string;
    laneId?: number;
    /** Draw the label (the add-lane form); a table row's column header already names it. */
    showLabel?: boolean;
    config: LaneConfig;
    catalog: LaneCatalog;
    disabled: boolean;
    onChange: (patch: Partial<LaneConfig>) => void;
}) {
    if (isControl(config)) {
        return (
            <Select
                id={`${id}-reference`}
                label="Control"
                labelHidden={!showLabel}
                size="sm"
                list={catalog.references.map(option)}
                value={config.reference ?? ''}
                placeholder={catalog.references.length === 0 ? 'No control for this test' : undefined}
                onValueChange={(reference) => onChange({ reference })}
                disabled={disabled || !catalog.canReference}
                data-lane-id={laneId}
                data-field="reference"
            />
        );
    }

    return (
        <Select
            id={`${id}-model`}
            label="Model"
            labelHidden={!showLabel}
            size="sm"
            list={catalog.models.map(option)}
            value={config.model ?? ''}
            onValueChange={(model) => onChange({ model })}
            disabled={disabled}
            data-lane-id={laneId}
            data-field="model"
        />
    );
}

/** How the lane last ran, linking to that run with the lane open. */
function LatestResult({ lane, lab, hasRuns }: { lane: PageLane; lab: string; hasRuns: boolean }) {
    if (lane.latest === null) {
        return <span className="text-xs text-zinc-500">{hasRuns ? 'No linked result' : 'Never run'}</span>;
    }

    const latest = lane.latest;
    // The result belongs to the builder that PRODUCED it. A lane edited since
    // (a model lane turned into a control, say) must not read as if its current
    // builder earned this result.
    const ranAsOther = latest.builder !== lane.builder;

    return (
        <div className="flex flex-col items-start gap-1" data-testid={`lane-latest-${lane.id}`} data-result-builder={latest.builder}>
            <span className="flex flex-wrap items-center gap-1">
                <LaneStatusBadge status={latest.status} />
                {latest.score !== null && <Badge color="zinc" variant="outline" data-score={latest.score}>{latest.score}</Badge>}
                {ranAsOther &&
                    (isControl(latest) ? (
                        <ControlBadge />
                    ) : (
                        <Badge color="zinc" variant="outline" className="text-[10px]" title="This result was produced by a model, before the lane was changed.">
                            ran as model
                        </Badge>
                    ))}
            </span>
            <VerdictChips structural={latest.structural} semantic={latest.semantic} semanticApplies={semanticApplies(lab, latest.builder)} laneStatus={latest.status} />
            <span className="flex flex-wrap items-center gap-1">
                <Button href={latest.url} as={Link} size="xs" variant="ghost" data-action="open-lane-result" data-lane-id={lane.id} id={`open-lane-result-${lane.id}`}>
                    Run #{latest.runId}
                    {latest.finishedAt ? ` · ${latest.finishedAt}` : ''} →
                </Button>
                {latest.learningId && (
                    <Button
                        href={findingUrl(latest.learningId)}
                        as={Link}
                        size="xs"
                        variant="ghost"
                        title="The finding this lane filed"
                        data-action="open-finding"
                        data-learning-id={latest.learningId}
                        id={`open-lane-finding-${lane.id}`}
                    >
                        {latest.learningId}
                    </Button>
                )}
            </span>
        </div>
    );
}

/** A new lane, configured before it is added. Starts from the catalog's starter lane. */
function AddLane({ testId, catalog, disabled }: { testId: number; catalog: LaneCatalog; disabled: boolean }) {
    const [config, setConfig] = useState<LaneConfig>(() => applyChange(catalog.starter, {}, catalog));
    const [adding, setAdding] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const add = async () => {
        setAdding(true);
        setError(null);

        const answer = await postJson(`/lab/tests/${testId}/lanes`, config);

        if (answer.ok) {
            await reloadProps(['lanes', 'catalog']);
        } else {
            setError(refusalOf(answer, 'The lane was refused.'));
        }

        setAdding(false);
    };

    const busy = disabled || adding;

    return (
        <div className="rounded-lg border border-dashed border-zinc-300 p-3 dark:border-zinc-700" data-testid="add-lane">
            <div className="mb-2 flex items-center gap-2">
                <span className="text-xs uppercase tracking-wide text-zinc-500">Add a lane</span>
                {isControl(config) && <ControlBadge />}
                {catalog.canReference ? null : (
                    <Badge color="zinc" variant="outline" className="text-[10px]" title="A flow test needs its own reference graph before a control can run.">
                        no control available
                    </Badge>
                )}
            </div>
            <div className="flex flex-wrap items-end gap-2">
                <Select
                    id="add-lane-runtime"
                    label="Runtime"
                    size="sm"
                    list={catalog.runtimes}
                    value={config.runtime}
                    onValueChange={(runtime) => setConfig((prev) => applyChange(prev, { runtime }, catalog))}
                    disabled={busy}
                    data-field="runtime"
                />
                <Select
                    id="add-lane-builder"
                    label="Builder"
                    size="sm"
                    list={builderChoices(catalog).map(option)}
                    value={config.builder}
                    onValueChange={(builder) => setConfig((prev) => applyChange(prev, { builder }, catalog))}
                    disabled={busy}
                    data-field="builder"
                />
                <BuilderSelect
                    id="add-lane"
                    config={config}
                    catalog={catalog}
                    disabled={busy}
                    showLabel
                    onChange={(patch) => setConfig((prev) => applyChange(prev, patch, catalog))}
                />
                <Button onClick={() => void add()} disabled={busy} data-action="add-lane" id="add-lane">
                    {adding ? 'Adding…' : 'Add lane'}
                </Button>
            </div>
            {error && (
                <Callout color="red" className="mt-2" data-testid="add-lane-error">
                    {error}
                </Callout>
            )}
        </div>
    );
}
