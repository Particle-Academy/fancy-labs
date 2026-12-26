import { useState } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import { Badge, Callout, Card, Progress, Tabs } from '@particle-academy/react-fancy';
import { coverageFrom } from '@/lab/coverage';
import { Findings, type Learning } from '@/lab/Findings';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { queryParam } from '@/lab/status';
import { TestComposer } from '@/lab/TestComposer';
import { TestList } from '@/lab/TestList';
import type { KindSummary, LabName, TestSummary, ToolPath, Writer } from '@/lab/types';
import type { SiteRsiSummary } from '@/lab/SiteRsiLedger';
import { PageIntro } from '@/components/PageIntro';

/**
 * flabs — a lab: its tests, and what they have shown.
 *
 * ONE page for both labs. The flow lab and the documents lab had a page each,
 * with their own list shapes and their own ways to run, while asking the same
 * question of different packages. A lab is now its tests — every test is a
 * brief, the spec of a measurement — plus what only that lab measures: node
 * kind coverage and findings for flow, the writers for documents.
 *
 * Built from Fancy Dev Kit primitives throughout, which is not decoration: a lab for
 * the kit that was not made of the kit would be the one surface in the estate
 * that never exercises what it sells.
 *
 * ## Nothing runs from here
 *
 * A test runs from its own page, where its lanes are. This page reads state and
 * links to it.
 *
 * ## THE CRITICAL NUMBERS DO NOT SCROLL AWAY
 *
 * A sticky band for the numbers, tabs for the things you might be doing.
 */

type Props = {
    lab: LabName;
    tests: TestSummary[];
    /** Flow only. Null until a run has observed it — the page never probes. */
    toolPath?: ToolPath | null;
    kinds?: KindSummary;
    learnings?: Learning[];
    /** Documents only. */
    writers?: Writer[];
    /** Sites only: which parts of a run this machine can do today. */
    readiness?: Readiness[];
    rsiSessions?: SiteRsiSummary[];
};

type Readiness = { label: string; ok: boolean };

export default function Lab({ lab, tests, toolPath = null, kinds, learnings = [], writers = [], readiness = [], rsiSessions = [] }: Props) {
    const flow = lab === 'flow';
    const docs = lab === 'documents';
    const sites = lab === 'sites';
    const page = usePage();
    // `?tab=findings&finding=0L-0001` is how a lane's filed finding links here.
    const focus = flow ? queryParam(page.url, 'finding') : null;
    const [tab, setTab] = useState(() => {
        const asked = queryParam(page.url, 'tab') ?? (focus !== null ? 'findings' : null);
        const tabs = flow ? ['tests', 'kinds', 'findings'] : docs ? ['tests', 'writers'] : ['tests'];

        return asked !== null && tabs.includes(asked) ? asked : 'tests';
    });

    const coverage = coverageFrom(tests);
    const toReview = tests.filter((t) => t.status === 'draft' || t.status === 'awaiting_approval').length;
    const approved = tests.filter((t) => t.status === 'approved').length;

    const coverable = kinds?.rows.filter((k) => k.coverable) ?? [];
    const total = kinds?.total ?? 0;
    const builtCount = coverable.filter((k) => coverage.built.has(k.name)).length;
    const coveredCount = coverable.filter((k) => coverage.covered.has(k.name)).length;
    const kindTone = (kind: string) => (coverage.covered.has(kind) ? 'green' : coverage.built.has(kind) ? 'amber' : 'zinc') as 'green' | 'amber' | 'zinc';

    return (
        <>
            <Head title={flow ? 'flabs — fancy-flow lab' : docs ? 'flabs — the document lab' : 'flabs — the websites lab'} />

            <LabChrome
                aside={
                    flow ? (
                        // "Not yet checked" is its own state, not a quiet "native".
                        // The page triggers nothing on load, so before the first
                        // run there is genuinely nothing observed.
                        toolPath ? (
                            <Badge color={toolPath.mode === 'wire' ? 'green' : 'amber'} variant="soft" data-testid="tool-path">
                                {toolPath.toolCount} tools · {toolPath.mode}
                            </Badge>
                        ) : (
                            <Badge color="zinc" variant="outline" title="The page probes nothing on load. Run a lane and the run reports it." data-testid="tool-path">
                                tool path not yet checked
                            </Badge>
                        )
                    ) : undefined
                }
                stats={
                    <>
                        {flow && (
                            <>
                                <StickyStat
                                    label="built with"
                                    value={`${builtCount}/${total}`}
                                    tone={total > 0 && builtCount === total ? 'green' : 'zinc'}
                                    title="Kinds a model lane's graph actually used, in a latest result that passed the structural check."
                                />
                                <StickyStat
                                    label="fully covered"
                                    value={`${coveredCount}/${total}`}
                                    tone={total > 0 && coveredCount === total ? 'green' : 'zinc'}
                                    title="Kinds a model lane's graph actually used, in a latest result that passed BOTH verdicts."
                                />
                            </>
                        )}
                        <StickyStat label="tests" value={String(tests.length)} />
                        <StickyStat label="approved" value={String(approved)} tone={approved > 0 ? 'green' : 'zinc'} />
                        {toReview > 0 && <StickyStat label="to review" value={String(toReview)} tone="amber" />}
                        {docs && <StickyStat label="writers" value={String(writers.length)} />}
                        <StickyStat label="lanes clean" value={`${coverage.lanesClean}/${coverage.lanesRan}`} title="Each lane's latest result." />
                        {coverage.lanesFailed > 0 && <StickyStat label="lanes failed" value={String(coverage.lanesFailed)} tone="red" />}
                    </>
                }
                band={
                    flow ? (
                        <Progress
                            value={total === 0 ? 0 : (builtCount / total) * 100}
                            color={total > 0 && builtCount === total ? 'green' : 'violet'}
                            aria-label={`${builtCount} of ${total} node kinds built with`}
                        />
                    ) : undefined
                }
            >
                <div data-testid={flow ? 'flow-lab' : docs ? 'document-lab' : 'sites-lab'} data-lab={lab}>
                    <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">{flow ? 'Flow lab' : docs ? 'Documents lab' : 'Websites lab'}</h1>
                    <PageIntro />
                    {flow && toolPath?.gap && (
                        // A result from the in-process fallback is a weaker claim
                        // than one over MCP, and a page that did not say so would
                        // be overstating itself.
                        <Callout color="amber" className="mb-6">
                            <div className="font-semibold">Running via {toolPath.mode}</div>
                            {toolPath.gap}
                        </Callout>
                    )}

                    {sites && (
                        <>
                            <Callout className="mb-6">
                                <strong>Can an agent build a web page a design studio would ship, live, with a person watching?</strong> Each
                                test hands the website-builder agent one brief and fancy-cms&rsquo;s own editing tools, then judges the page
                                it built: structurally by machine, and visually from captures at phone, tablet and desktop widths.
                            </Callout>
                            <SitesReadiness readiness={readiness} />
                            {rsiSessions.length > 0 && <Card className="mb-6"><Card.Body className="space-y-2">
                                <h2 className="font-semibold">Improvement sessions</h2>
                                {rsiSessions.map((session) => <Link key={session.id} href={`/sites/rsi/${session.id}`}
                                    id={`site-rsi-session-${session.id}`} className="block text-sm text-violet-600">
                                    {session.build_model} · {session.state.replaceAll('_', ' ')} · {session.id.slice(0, 8)}
                                </Link>)}
                            </Card.Body></Card>}
                        </>
                    )}

                    {docs && (
                        <Callout className="mb-6">
                            <strong>Can an agent build a document someone would be PROUD to send?</strong> Each test hands a builder one
                            writer and that package&rsquo;s own published schema, then judges the file it produced &mdash; structurally by
                            machine, and semantically from evidence read out of the file rather than from the schema it submitted.
                        </Callout>
                    )}

                    <Tabs activeTab={tab} onTabChange={setTab} variant="underline">
                        <Tabs.List>
                            <Tabs.Tab value="tests" id="lab-tab-tests">
                                Tests ({tests.length})
                            </Tabs.Tab>
                            {flow && kinds && (
                                <Tabs.Tab value="kinds" id="lab-tab-kinds">
                                    Node kinds ({total})
                                </Tabs.Tab>
                            )}
                            {flow && (
                                <Tabs.Tab value="findings" id="lab-tab-findings">
                                    Findings ({learnings.filter((l) => !l.dismissed).length})
                                </Tabs.Tab>
                            )}
                            {docs && (
                                <Tabs.Tab value="writers" id="lab-tab-writers">
                                    Writers ({writers.length})
                                </Tabs.Tab>
                            )}
                        </Tabs.List>

                        <Tabs.Panels className="mt-6">
                            <Tabs.Panel value="tests">
                                <TestComposer lab={lab} />
                                <TestList tests={tests} kindTone={flow ? kindTone : undefined} />
                            </Tabs.Panel>

                            {flow && kinds && (
                                <Tabs.Panel value="kinds">
                                    <KindsPanel kinds={kinds} built={coverage.built} covered={coverage.covered} />
                                </Tabs.Panel>
                            )}

                            {flow && (
                                <Tabs.Panel value="findings">
                                    <p className="text-xs text-zinc-500">
                                        Filed when a lane teaches something that outlives it. Dismiss the ones that are not worth keeping — a
                                        channel full of noise stops being read exactly when the next real finding arrives.
                                    </p>
                                    <Findings learnings={learnings} focus={focus} />
                                </Tabs.Panel>
                            )}

                            {docs && (
                                <Tabs.Panel value="writers">
                                    <WritersPanel writers={writers} />
                                </Tabs.Panel>
                            )}
                        </Tabs.Panels>
                    </Tabs>
                </div>
            </LabChrome>
        </>
    );
}

/**
 * Every node kind the flow lab is responsible for, from the live registry.
 *
 * Green: a model lane used it in a run that passed BOTH verdicts. Amber: its
 * graph held together but did not do what was asked. And which approved test
 * commits to the kind — a kind no test requires is one nothing will ever cover.
 */
function KindsPanel({ kinds, built, covered }: { kinds: KindSummary; built: Set<string>; covered: Set<string> }) {
    const uncommitted = kinds.rows.filter((k) => k.coverable && k.committedBy === null).length;

    return (
        <div data-testid="kinds">
            <p className="mb-3 text-xs text-zinc-500">
                Green means a model lane used it in a run that passed <strong>both</strong> verdicts; amber means the graph held
                together but did not do what was asked. Counted from the kinds each graph actually used, in each lane&rsquo;s latest
                result — and only a model&rsquo;s result: a control proves the reference runs, not that an agent can build with its
                kinds. Excluded:{' '}
                {Object.entries(kinds.uncoverable).map(([name, why]) => (
                    <span key={name} title={why} className="font-mono">
                        {name}{' '}
                    </span>
                ))}
                (hover for why).
                {uncommitted > 0 && ` ${uncommitted} coverable ${uncommitted === 1 ? 'kind has' : 'kinds have'} no approved test requiring it.`}
            </p>
            <div className="grid gap-1.5 sm:grid-cols-2 lg:grid-cols-3">
                {kinds.rows.map((kind) => (
                    <div
                        key={kind.name}
                        className="flex items-center gap-2 rounded-md border border-zinc-200 px-2.5 py-1.5 dark:border-zinc-800"
                        title={kind.uncoverableReason ?? kind.label}
                        data-kind={kind.name}
                        data-coverage={!kind.coverable ? 'excluded' : covered.has(kind.name) ? 'covered' : built.has(kind.name) ? 'built' : 'none'}
                    >
                        <span
                            className={`size-1.5 shrink-0 rounded-full ${
                                !kind.coverable
                                    ? 'bg-zinc-300'
                                    : covered.has(kind.name)
                                      ? 'bg-green-500'
                                      : built.has(kind.name)
                                        ? 'bg-amber-500'
                                        : 'bg-zinc-300 dark:bg-zinc-700'
                            }`}
                        />
                        <span className="truncate font-mono text-[11px]">{kind.name}</span>
                        <span className="ml-auto flex shrink-0 items-center gap-1">
                            {kind.isHostKind && (
                                <Badge color="violet" variant="soft" className="text-[10px]">
                                    host
                                </Badge>
                            )}
                            {kind.committedBy ? (
                                <Link
                                    href={`/tests/${kind.committedBy.id}`}
                                    className="text-[10px] text-zinc-500 hover:underline"
                                    title={`Required by “${kind.committedBy.title}”`}
                                    data-action="open-committing-test"
                                >
                                    #{kind.committedBy.id}
                                </Link>
                            ) : (
                                kind.coverable && (
                                    <Badge color="zinc" variant="outline" className="text-[10px]" title="No approved test requires this kind.">
                                        no test
                                    </Badge>
                                )
                            )}
                        </span>
                    </div>
                ))}
            </div>
        </div>
    );
}

/**
 * What a websites run can do on this machine today. Shown, not hidden: a lab
 * that cannot judge a page yet must not look like one that judged it and found
 * nothing.
 */
function SitesReadiness({ readiness }: { readiness: Readiness[] }) {
    const ready = readiness.length > 0 && readiness.every((r) => r.ok);

    return (
        <Card className="mb-6 p-4" data-testid="sites-readiness">
            <div className="mb-3 flex items-center gap-2">
                <span className="text-sm font-semibold text-zinc-900 dark:text-zinc-100">Run readiness</span>
                <Badge color={ready ? 'green' : 'amber'} variant="soft">
                    {ready ? 'ready to run' : 'not every part is in place yet'}
                </Badge>
            </div>
            <ul className="grid gap-2 sm:grid-cols-2">
                {readiness.map((r) => (
                    <li key={r.label} className="flex items-center gap-2 text-sm" data-ready={r.ok ? 'yes' : 'no'}>
                        <Badge color={r.ok ? 'green' : 'zinc'} variant={r.ok ? 'soft' : 'outline'}>
                            {r.ok ? 'ready' : 'pending'}
                        </Badge>
                        <span className="text-zinc-700 dark:text-zinc-300">{r.label}</span>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

/** The writers the documents lab tests, and how many approved tests each has. */
function WritersPanel({ writers }: { writers: Writer[] }) {
    return (
        <div className="grid gap-3 sm:grid-cols-3" data-testid="writers">
            {writers.map((writer) => (
                <Card key={writer.kind} data-writer={writer.kind}>
                    <div className="p-4">
                        <div className="text-xs uppercase tracking-wide text-zinc-500">{writer.kind}</div>
                        <div className="mt-1 font-mono text-sm font-semibold text-zinc-900 dark:text-zinc-100">{writer.package}</div>
                        <div className="mt-2 text-xs text-zinc-500">
                            {writer.tests === 0 ? (
                                <Badge color="amber" variant="soft" className="text-[10px]">
                                    no approved tests
                                </Badge>
                            ) : (
                                `${writer.tests} approved ${writer.tests === 1 ? 'test' : 'tests'}`
                            )}
                        </div>
                    </div>
                </Card>
            ))}
        </div>
    );
}
