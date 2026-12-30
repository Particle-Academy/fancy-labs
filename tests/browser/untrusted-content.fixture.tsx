import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
import LabTest from '../../resources/js/Pages/LabTest';
import SitesFindings from '../../resources/js/Pages/SitesFindings';
import { Findings, type Learning } from '../../resources/js/lab/Findings';
import { LaneInspector } from '../../resources/js/lab/LaneInspector';
import type { RunLane, TestSpec } from '../../resources/js/lab/types';

declare global {
    interface Window {
        proseCase: 'reference' | 'site-finding' | 'finding' | 'thought';
        proseText: string;
    }
}

const test: TestSpec = {
    id: 1, key: 'test-1', slug: null, lab: 'documents', title: 'Reference prose',
    kind: 'document', package: null, brief: 'A fixture brief.', structural: 'Readable output.',
    semantic: 'Accurate output.', mustUseKinds: [], expectsPause: false, input: {},
    hasReferenceGraph: false, referenceIds: [1], status: 'draft', revision: 1,
    author: 'operator', digest: 'fixture-digest', createdAt: '2026-01-01 00:00:00', url: '/tests/1',
};

const lane: RunLane = {
    id: 1, run_id: 1, test_lane_id: null, position: 1, runtime: 'php', builder: 'reference',
    model: null, reference: 'fixture', label: 'Reference lane', status: 'clean',
    structural: 'pass', structural_reasoning: null, semantic: 'unknown', semantic_reasoning: null,
    report: null, stack: null, error: null, started_at: null, finished_at: null,
};

const learning: Learning = {
    id: 'finding-1', title: 'A measured finding', severity: 'info',
    filedAt: '2026-01-01T00:00:00Z', observedAt: null, languages: null,
    dismissed: false, dismissedReason: null, annotated: false, file: 'finding.md',
    content: window.proseText, notes: [], dismissal: null, body: window.proseText,
};

function Fixture() {
    if (window.proseCase === 'reference') return <LabTest
        test={test} digestIntact canRun={false} approval={null} lanes={[]}
        catalog={{ runtimes: [], models: [], references: [], canReference: false,
            starter: { runtime: 'php', builder: 'reference', model: null, reference: null } }}
        runs={[]} runHistory={{ totalRuns: 0, unlinkedRuns: 0, unlinkedLanes: 0, latest: null }}
        references={[{ id: 1, url: '/reference.png', description: window.proseText, error: null }]}
        chain={[]}
    />;
    if (window.proseCase === 'site-finding') return <SitesFindings
        findings={[]} known_red={[]} known_red_events={[]} markdown={window.proseText} sources={['findings.md']}
    />;
    if (window.proseCase === 'finding') return <Findings learnings={[learning]} />;
    return <LaneInspector lane={lane} lab="flow" test={test} onLane={() => {}} />;
}

createInertiaApp({
    page: { component: 'Fixture', props: {}, url: '/', version: null } as never,
    resolve: () => Fixture,
    setup: ({ el, App, props }) => { createRoot(el!).render(<App {...props} />); },
    progress: false,
});
