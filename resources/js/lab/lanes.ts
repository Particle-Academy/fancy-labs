import type { CatalogOption, LaneCatalog, LaneConfig } from './types';

/**
 * The lane editor's decisions, kept out of the component so they are tested.
 *
 * A test's lanes are rows a person configures and runs one at a time or as a
 * queue. What was "all or nothing" is now a handful of small choices — which
 * builder options to offer, what a builder switch fills in, which lanes a queue
 * runs and in what order, and why a Run button is disabled — and each of those
 * is a place a page quietly gets it wrong. So each is a function here.
 */

export const BUILDER_MODEL = 'model';
export const BUILDER_REFERENCE = 'reference';

/** A lane whose builder is a control: the reference, not a model. */
export function isControl(lane: { builder: string }): boolean {
    return lane.builder === BUILDER_REFERENCE;
}

export function configOf(lane: LaneConfig): LaneConfig {
    return { runtime: lane.runtime, builder: lane.builder, model: lane.model, reference: lane.reference };
}

export function sameConfig(a: LaneConfig, b: LaneConfig): boolean {
    return a.runtime === b.runtime && a.builder === b.builder && (a.model ?? null) === (b.model ?? null) && (a.reference ?? null) === (b.reference ?? null);
}

/**
 * The builders a lane may choose.
 *
 * A control is only offered when the test has one to run — a flow test with no
 * reference graph has nothing to compare against. A lane that is ALREADY a
 * control keeps the option, so the select still shows what the lane is.
 */
export function builderChoices(catalog: Pick<LaneCatalog, 'canReference'>, current?: string): CatalogOption[] {
    const choices: CatalogOption[] = [{ id: BUILDER_MODEL, label: 'Model' }];

    if (catalog.canReference || current === BUILDER_REFERENCE) {
        choices.push({ id: BUILDER_REFERENCE, label: 'Control (reference)' });
    }

    return choices;
}

/**
 * Apply a change to a lane's configuration, the way the server will store it.
 *
 * Model and reference are one or the other, never both: the server drops the
 * one that does not match the builder, and so does this — a stale model left on
 * a control would label the row with a builder that is not running. Switching
 * builder fills the empty side from the catalog (the starter's model, the first
 * control), so the row the person sees is a lane that can be saved.
 *
 * It fills only an EMPTY side. A model the catalog no longer lists is left as it
 * is and refused by the server, in words, rather than silently swapped for
 * another model on an unrelated edit.
 */
export function applyChange(config: LaneConfig, patch: Partial<LaneConfig>, catalog: Pick<LaneCatalog, 'models' | 'references' | 'starter'>): LaneConfig {
    const next: LaneConfig = { ...config, ...patch };

    if (next.builder === BUILDER_REFERENCE) {
        return {
            runtime: next.runtime,
            builder: BUILDER_REFERENCE,
            model: null,
            reference: next.reference ? next.reference : (catalog.references[0]?.id ?? null),
        };
    }

    const starterModel = catalog.starter.model && catalog.models.some((m) => m.id === catalog.starter.model) ? catalog.starter.model : null;

    return {
        runtime: next.runtime,
        builder: BUILDER_MODEL,
        model: next.model ? next.model : (starterModel ?? catalog.models[0]?.id ?? null),
        reference: null,
    };
}

/** The 1-based position a lane moves to, or null when it is already at that end. */
export function moveTarget(position: number, direction: 'up' | 'down', count: number): number | null {
    const target = direction === 'up' ? position - 1 : position + 1;

    return target < 1 || target > count ? null : target;
}

/**
 * Keep the queue selection in step with the lanes.
 *
 * Every lane starts selected — a queue of all of them is the default — and that
 * includes a lane added after the page loaded: `known` is the set of lanes the
 * selection has already seen, so a NEW lane is selected while a lane the person
 * deliberately unticked stays unticked. A removed lane drops out.
 */
export function reconcileSelection(selected: number[], known: number[], laneIds: number[]): number[] {
    return laneIds.filter((id) => selected.includes(id) || !known.includes(id));
}

/** The lanes a queue runs, in the order it runs them: their configured position. */
export function queueIds(lanes: { id: number; position: number }[], selected: number[]): number[] {
    return [...lanes]
        .filter((lane) => selected.includes(lane.id))
        .sort((a, b) => a.position - b.position)
        .map((lane) => lane.id);
}

export type Gate = { canRun: boolean; digestIntact: boolean; status: string };

/**
 * Why this test cannot run at all, or null.
 *
 * `canRun` is the server's answer and the only one trusted; the status and the
 * digest only choose the words. A page that re-derived "may run" from the
 * status would one day disagree with the server that enforces it.
 */
export function gateBlock(gate: Gate): string | null {
    if (gate.canRun) return null;

    if (!gate.digestIntact) {
        return 'The test’s words no longer match its approved digest. Draft a new revision instead of running it.';
    }

    switch (gate.status) {
        case 'draft':
            return 'This test is a draft. Request approval and approve it before it can run.';
        case 'awaiting_approval':
            return 'This test is awaiting approval. Approve it above before it can run.';
        case 'superseded':
            return 'This revision was superseded. Run the latest revision instead.';
        default:
            return 'Only an approved test can run.';
    }
}

/** Why one lane cannot run now, or null. */
export function laneRunBlock(gate: Gate, lane: { refusal: string | null }): string | null {
    const blocked = gateBlock(gate);
    if (blocked !== null) return blocked;

    return lane.refusal === null ? null : `This machine cannot run this lane: ${lane.refusal}`;
}

/**
 * Why the selected lanes cannot be queued, or null.
 *
 * The server refuses a whole queue if any lane in it cannot run — a queue that
 * started the lanes it could and dropped the rest would look complete — so the
 * page names the refused lanes the person has selected, which makes the fix
 * one untick away.
 */
export function queueBlock(gate: Gate, lanes: { id: number; label: string; refusal: string | null }[], selected: number[]): string | null {
    const blocked = gateBlock(gate);
    if (blocked !== null) return blocked;

    const chosen = lanes.filter((lane) => selected.includes(lane.id));
    if (chosen.length === 0) return 'Select at least one lane to queue.';

    const refused = chosen.filter((lane) => lane.refusal !== null);
    if (refused.length > 0) {
        return `This machine cannot run ${refused.map((lane) => `${lane.label} (${lane.refusal})`).join('; ')}. Untick ${refused.length === 1 ? 'it' : 'them'} to queue the rest.`;
    }

    return null;
}

/** Why this test's lanes cannot be edited, or null. Editing never needs approval. */
export function editBlock(status: string): string | null {
    return status === 'superseded' ? 'This revision was superseded; its lanes moved to the latest revision.' : null;
}
