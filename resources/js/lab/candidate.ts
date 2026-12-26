/**
 * A lane whose writer is a pre-release commit `lab:install-candidate` put in
 * front of the lab (SiteGuideVersion `writer.candidate`). A release has no
 * candidate, so this returns null for it.
 */
export interface LaneCandidate {
    commit: string;
    short: string;
    source: string;
    branch: string | null;
    standsInFor: string | null;
    label: string;
}

export function candidateOf(stack: Record<string, unknown> | null | undefined): LaneCandidate | null {
    const writer = stack?.writer as Record<string, unknown> | undefined;
    const c = writer?.candidate as Record<string, unknown> | undefined;
    if (!c || typeof c.commit !== 'string' || typeof c.source !== 'string') {
        return null;
    }
    const branch = typeof c.branch === 'string' ? c.branch : null;
    const standsInFor = typeof c.stands_in_for === 'string' ? c.stands_in_for : null;
    const short = c.commit.slice(0, 7);

    return {
        commit: c.commit,
        short,
        source: c.source,
        branch,
        standsInFor,
        label: `candidate ${short} from ${c.source}${branch ? ` (${branch})` : ''}${standsInFor ? `, standing in for ${standsInFor}` : ''}; not a release`,
    };
}
