import { createRoot } from 'react-dom/client';
import { createInertiaApp, router } from '@inertiajs/react';
import { TestList } from '../../resources/js/lab/TestList';
import type { TestSummary } from '../../resources/js/lab/types';

const fixture = window as any;
fixture.visits = [];
router.visit = ((url: string) => { fixture.visits.push(String(url)); }) as typeof router.visit;
const states = [null, 'unjudged', 'failed', 'builder_failed', 'passed'];
const tests = states.map((status, index) => {
    const id = index + 1;
    const lane = { id: id + 100, runId: id + 10, status: status === 'builder_failed' ? 'unjudged' : status === 'passed' ? 'clean' : status,
        label: 'php · Sonnet 5', score: status === 'failed' ? 59.7 : status === 'passed' ? 95 : null, builder: 'model', structural: status === 'builder_failed' ? 'unknown' : 'pass', semantic: status === 'failed' ? 'fail' : status === 'passed' ? 'pass' : 'unknown', kindsUsed: [], learningId: null, finishedAt: '2026-10-30 21:10:00', url: '/runs/'+(id+10)+'?lane='+(id+100) };
    return { id, key: 'test-'+id, title: status === null ? 'Never run example' : status+' example', slug: null, lab: 'sites', kind: null, package: null,
        brief: 'A frozen approved brief.', structural: 'Valid page.', semantic: 'Professional page.', mustUseKinds: [], expectsPause: false, input: {}, hasReferenceGraph: false, referenceIds: [], status: 'approved', revision: 1, author: 'operator', digest: 'fixture', createdAt: '2026-10-30 20:00:00', url: '/tests/'+id,
        lanes: [{ id, test_id: id, position: 1, runtime: 'php', builder: 'model', model: 'claude-sonnet-5', reference: null, label: 'php · Sonnet 5', latest: status === null ? null : lane }],
        runHistory: { totalRuns: status === null ? 0 : 1, unlinkedRuns: 0, unlinkedLanes: 0, latest: status === null ? null : { id: id+10, url: '/runs/'+(id+10), state: 'done', startedAt: '2026-10-30 21:08:00', finishedAt: '2026-10-30 21:10:00', outcome: { status, counts: { [status]: 1 } }, lanes: [lane] } },
    };
}) as unknown as TestSummary[];

createInertiaApp({page: {component: 'Fixture', props: {}, url: '/', version: null} as any, resolve: () => () => <TestList tests={tests} />,
    setup: ({el, App, props}) => { createRoot(el).render(<App {...props} />); }, progress: false });
