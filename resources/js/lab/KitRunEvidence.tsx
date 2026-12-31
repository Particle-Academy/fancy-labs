import { useEffect, useState } from 'react';
import { Accordion, Badge, Callout, Table } from '@particle-academy/react-fancy';
import { ArtifactFiles, type ArtifactFile } from './ArtifactFiles';
import { getJson } from './http';

/**
 * Everything a kit-site or kit-copilot lane wrote, on its run page: the
 * screenshots at every width, axe and contrast per page, the copilot's step
 * results, the acceptance items and failures, the packages the run used with
 * their commits, and every file in the run directory -- the same evidence
 * `lab:run` leaves under storage/app/kit-site/runs/lane-<id>.
 *
 * Read once the lane has settled: the run directory is rewritten while a lane
 * runs, and Genie serves the lab through a single worker.
 */

type Rule = { id: string; impact: string | null; help: string; nodes: { target: string; summary: string }[] };
type PageChecks = {
    route: string;
    width: number;
    axe_serious: Rule[];
    axe_other: Rule[];
    contrast: Rule[];
    keyboard: { tabbable?: number; reached?: number; unreached?: unknown[]; trapped?: boolean; focusInvisible?: unknown[] } | null;
    console_errors: number;
    ssr_status: number | null;
    render_status: number | null;
    overflow: boolean;
};
type Used = { repo: string; name: string; ecosystem: string; version: string | null; reference: string | null };
type Step = { index: number; call: string; human?: boolean; by?: string; pass: boolean; ms?: number; problems?: unknown[]; activity?: unknown; text?: unknown };

/** A step field as text: the driver writes strings for some steps and objects for others. */
const asText = (v: unknown): string => (v === undefined || v === null ? '' : typeof v === 'string' ? v : JSON.stringify(v));
export type KitArtifacts = {
    kind: 'pdf-reader-python' | 'chart-mail' | 'kit-site' | 'kit-copilot' | 'sidecar-auth' | 'passkeys' | 'cowork' | 'agent-chat' | 'cli' | 'fun-lab' | 'sign' | 'template' | 'pixel' | 'graph' | 'map' | 'screens' | 'http-guard' | 'git-adapter' | 'laravel-jobs' | 'laravel-host' | 'connector-forward' | 'inertia-server' | 'language-twins' | 'advisor';
    run_dir_exists: boolean;
    host: { key: string; starter_commit: string; built_at: string } | null;
    timing: Record<string, number | null> | null;
    acceptance: { id: string; type: string; pass: boolean; detail: string }[];
    failures: { check: string; page?: string | null; step?: number | null; width?: number | null; detail: string }[];
    contrast_crosscheck: unknown[];
    used: Used[] | null;
    candidate_withheld?: Record<string, string>;
    candidate_provenance_error?: string | null;
    images?: { label: string; url: string }[];
    screenshots: { page: string; width: number; url: string }[];
    pages: PageChecks[];
    steps: Step[];
    files: (ArtifactFile & { url: string })[];
    unclassified: string[];
    scratch: number;
};

function Rules({ rules, tone }: { rules: Rule[]; tone: 'red' | 'amber' | 'zinc' }) {
    if (rules.length === 0) return <span className="text-zinc-400">none</span>;

    return (
        <ul className="space-y-1">
            {rules.map((r) => (
                <li key={r.id}>
                    <Badge color={tone} variant="soft" size="sm">
                        {r.id}
                    </Badge>{' '}
                    {r.help}
                    {r.nodes.map((n, i) => (
                        <div key={i} className="ml-2 font-mono text-[10px] text-zinc-500" title={n.summary}>
                            {n.target}
                        </div>
                    ))}
                </li>
            ))}
        </ul>
    );
}

export function KitRunEvidence({ laneId, settled }: { laneId: number; settled: boolean }) {
    const [data, setData] = useState<KitArtifacts | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!settled) return;
        let alive = true;
        void getJson<KitArtifacts>(`/lab/lanes/${laneId}/artifacts`).then((answer) => {
            if (!alive) return;
            if (answer.ok) setData(answer.json);
            else setError(`The run's artifacts could not be read (${answer.status}).`);
        });

        return () => {
            alive = false;
        };
    }, [laneId, settled]);

    if (!settled) return <p className="text-xs text-zinc-500">The run&apos;s artifacts appear here once the lane settles.</p>;
    if (error) return <Callout color="red">{error}</Callout>;
    if (!data) return <p className="text-xs text-zinc-500">Reading the run&apos;s artifacts…</p>;

    return <KitRunEvidenceContent laneId={laneId} data={data} />;
}

export function KitRunEvidenceContent({ laneId, data }: { laneId: number; data: KitArtifacts }) {
    const rawUsed: unknown = data.used;
    const used = Array.isArray(rawUsed) ? rawUsed as Used[] : null;
    const usedError = rawUsed !== null && typeof rawUsed === 'object' && !Array.isArray(rawUsed)
        && 'error' in rawUsed && typeof rawUsed.error === 'string' ? rawUsed.error : null;
    const provenanceError = data.candidate_provenance_error ?? usedError;
    const widths = Array.from(new Set(data.screenshots.map((s) => s.width))).sort((a, b) => a - b);
    const pages = Array.from(new Set(data.screenshots.map((s) => s.page)));
    const failedAcceptance = data.acceptance.filter((a) => !a.pass);

    return (
        <div className="space-y-4" data-testid="kit-run-evidence" id={`kit-run-evidence-${laneId}`}>
            {!data.run_dir_exists && <Callout color="amber">This lane&apos;s run directory is gone from disk (a later run of the same lane replaced it, or it was cleaned).</Callout>}
            {Object.entries(data.candidate_withheld ?? {}).length > 0 && (
                <Callout color="amber" data-testid="candidate-withheld">
                    <div className="font-semibold">Candidate evidence withheld</div>
                    <ul className="list-disc pl-5 text-xs">
                        {Object.entries(data.candidate_withheld ?? {}).map(([repo, reason]) => (
                            <li key={repo}><span className="font-mono">{repo}</span>: {reason}</li>
                        ))}
                    </ul>
                </Callout>
            )}
            {provenanceError && <Callout color="amber">{provenanceError}</Callout>}
            {data.host && (
                <p className="text-xs text-zinc-500">
                    Served by golden host <span className="font-mono">{data.host.key}</span>, starter <span className="font-mono">{data.host.starter_commit.slice(0, 12)}</span>,
                    built {data.host.built_at}.
                    {data.timing && <> Timing: {Object.entries(data.timing).map(([k, v]) => `${k} ${v ?? '-'}`).join(', ')}.</>}
                </p>
            )}

            {data.failures.length > 0 && (
                <Callout color="red" data-testid="kit-failures">
                    <div className="font-semibold">{data.failures.length} check(s) failed</div>
                    <ul className="list-disc pl-5 text-xs">
                        {data.failures.map((f, i) => (
                            <li key={i}>
                                [{f.check}] {f.page ?? (f.step !== undefined && f.step !== null ? `step ${f.step}` : '')}
                                {f.width ? ` @${f.width}` : ''} {f.detail}
                            </li>
                        ))}
                    </ul>
                </Callout>
            )}

            {(data.images?.length ?? 0) > 0 && (
                <section aria-label="Chart images" className="grid gap-3 sm:grid-cols-2">
                    {data.images?.map((image) => (
                        <a key={image.url} href={image.url} target="_blank" rel="noreferrer" className="rounded border p-2">
                            <img src={image.url} alt={`${image.label} chart image`} loading="lazy" className="h-auto max-w-full" />
                            <span className="text-xs">{image.label} original PNG</span>
                        </a>
                    ))}
                </section>
            )}

            {data.screenshots.length > 0 && (
                <div data-testid="kit-screenshots">
                    <div className="mb-2 text-xs uppercase tracking-wide text-zinc-500">
                        Screenshots ({pages.length} page(s) at {widths.join(', ')} px)
                    </div>
                    <div className="space-y-3">
                        {pages.map((page) => (
                            <div key={page}>
                                <div className="mb-1 font-mono text-xs">{page}</div>
                                <div className="grid grid-cols-3 gap-2">
                                    {data.screenshots
                                        .filter((s) => s.page === page)
                                        .map((s) => (
                                            <a key={s.width} href={s.url} target="_blank" rel="noreferrer" className="block rounded border p-1" data-screenshot={`${page}-${s.width}`}>
                                                <img src={s.url} alt={`${page} at ${s.width} px`} loading="lazy" className="max-h-48 w-full object-cover object-top" />
                                                <div className="text-center font-mono text-[10px] text-zinc-500">{s.width} px</div>
                                            </a>
                                        ))}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {data.pages.length > 0 && (
                <div data-testid="kit-page-checks">
                    <div className="mb-1 text-xs uppercase tracking-wide text-zinc-500">Axe, contrast and keyboard, per page and width</div>
                    <Table className="overflow-x-auto text-xs">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Page</Table.Cell>
                                <Table.Cell header>SSR / DOM</Table.Cell>
                                <Table.Cell header>Axe serious</Table.Cell>
                                <Table.Cell header>Axe other</Table.Cell>
                                <Table.Cell header>Contrast</Table.Cell>
                                <Table.Cell header>Keyboard</Table.Cell>
                                <Table.Cell header>Console errors</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {data.pages.map((p) => (
                                <Table.Row key={`${p.route}-${p.width}`} data-page-check={`${p.route}@${p.width}`}>
                                    <Table.Cell className="whitespace-nowrap font-mono">
                                        {p.route} @{p.width}
                                    </Table.Cell>
                                    <Table.Cell className="font-mono">
                                        {p.ssr_status ?? '-'} / {p.render_status ?? '-'}
                                        {p.overflow ? ' overflow' : ''}
                                    </Table.Cell>
                                    <Table.Cell>
                                        <Rules rules={p.axe_serious} tone="red" />
                                    </Table.Cell>
                                    <Table.Cell>
                                        <Rules rules={p.axe_other} tone="zinc" />
                                    </Table.Cell>
                                    <Table.Cell>
                                        <Rules rules={p.contrast} tone="amber" />
                                    </Table.Cell>
                                    <Table.Cell className="font-mono">
                                        {p.keyboard ? `${p.keyboard.reached ?? '-'}/${p.keyboard.tabbable ?? '-'}${p.keyboard.trapped ? ' trapped' : ''}${(p.keyboard.focusInvisible?.length ?? 0) > 0 ? ` ${p.keyboard.focusInvisible!.length} no focus` : ''}` : '-'}
                                    </Table.Cell>
                                    <Table.Cell className="font-mono">{p.console_errors}</Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </div>
            )}

            {data.steps.length > 0 && (
                <div data-testid="kit-copilot-steps">
                    <div className="mb-1 text-xs uppercase tracking-wide text-zinc-500">{data.kind === 'pdf-reader-python' ? 'PDF upload checks' : data.kind === 'sidecar-auth' ? 'Sidecar scenarios' : data.kind === 'passkeys' ? 'Passkey scenarios' : data.kind === 'cowork' ? 'Co-work scenarios' : data.kind === 'agent-chat' ? 'Agent chat scenarios' : data.kind === 'cli' ? 'fancy-cli steps' : data.kind === 'fun-lab' ? 'Season steps' : data.kind === 'sign' ? 'Signing steps' : data.kind === 'template' ? 'Quote steps' : data.kind === 'pixel' ? 'Embed steps' : data.kind === 'graph' ? 'View checks' : data.kind === 'map' ? 'Map checks' : data.kind === 'screens' ? 'Screen checks' : data.kind === 'http-guard' ? 'Guard and envelope checks' : data.kind === 'git-adapter' ? 'Adapter checks' : data.kind === 'laravel-jobs' || data.kind === 'laravel-host' ? 'Host and client checks' : data.kind === 'inertia-server' ? 'Inertia protocol checks' : data.kind === 'connector-forward' ? 'Inbox host checks' : data.kind === 'advisor' ? 'Advisor checks' : data.kind === 'language-twins' ? 'Cases, held to one answer in every language' : 'Copilot steps'}</div>
                    <Table className="overflow-x-auto text-xs">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>#</Table.Cell>
                                <Table.Cell header>Call</Table.Cell>
                                <Table.Cell header>By</Table.Cell>
                                <Table.Cell header>Result</Table.Cell>
                                <Table.Cell header>Activity</Table.Cell>
                                <Table.Cell header>ms</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {data.steps.map((s) => (
                                <Table.Row key={s.index} data-step={s.index} data-pass={s.pass ? 'true' : 'false'}>
                                    <Table.Cell className="font-mono">{s.index}</Table.Cell>
                                    <Table.Cell className="font-mono">{s.call}</Table.Cell>
                                    <Table.Cell>{s.by ?? (s.human ? 'human' : 'agent')}</Table.Cell>
                                    <Table.Cell>
                                        <Badge color={s.pass ? 'green' : 'red'} variant="soft" size="sm">
                                            {s.pass ? 'pass' : 'fail'}
                                        </Badge>
                                        {(s.problems?.length ?? 0) > 0 && <div className="text-red-600">{s.problems!.map(asText).join('; ')}</div>}
                                        {asText(s.text) !== '' && <div className="whitespace-pre-wrap text-zinc-500">{asText(s.text)}</div>}
                                    </Table.Cell>
                                    <Table.Cell className="max-w-xs break-words font-mono text-[10px] text-zinc-500">{asText(s.activity) || '-'}</Table.Cell>
                                    <Table.Cell className="font-mono">{s.ms ?? '-'}</Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </div>
            )}

            <Accordion type="multiple">
                {data.acceptance.length > 0 && (
                    <Accordion.Item value="acceptance">
                        <Accordion.Trigger className="py-2 text-xs uppercase tracking-wide text-zinc-500">
                            Acceptance items ({data.acceptance.length - failedAcceptance.length} of {data.acceptance.length} pass)
                        </Accordion.Trigger>
                        <Accordion.Content>
                            <ul className="space-y-1 text-xs" data-testid="kit-acceptance">
                                {data.acceptance.map((a) => (
                                    <li key={a.id}>
                                        <Badge color={a.pass ? 'green' : 'red'} variant="soft" size="sm">
                                            {a.pass ? 'pass' : 'fail'}
                                        </Badge>{' '}
                                        <span className="font-mono">{a.id}</span> {a.detail}
                                    </li>
                                ))}
                            </ul>
                        </Accordion.Content>
                    </Accordion.Item>
                )}
                <Accordion.Item value="used">
                    <Accordion.Trigger className="py-2 text-xs uppercase tracking-wide text-zinc-500">
                        Packages this run used ({used?.length ?? 0})
                    </Accordion.Trigger>
                    <Accordion.Content>
                        {used === null ? (
                            <p className="text-xs text-zinc-500">Not recorded for this lane.</p>
                        ) : (
                            <Table className="text-xs" data-testid="kit-used">
                                <Table.Body>
                                    {used.map((u) => (
                                        <Table.Row key={u.name} data-used={u.repo}>
                                            <Table.Cell className="font-mono">{u.name}</Table.Cell>
                                            <Table.Cell>{u.ecosystem}</Table.Cell>
                                            <Table.Cell className="font-mono">{u.version ?? '-'}</Table.Cell>
                                            <Table.Cell className="font-mono">{u.reference ? u.reference.slice(0, 12) : '(published release)'}</Table.Cell>
                                        </Table.Row>
                                    ))}
                                </Table.Body>
                            </Table>
                        )}
                    </Accordion.Content>
                </Accordion.Item>
                <Accordion.Item value="files">
                    <Accordion.Trigger className="py-2 text-xs uppercase tracking-wide text-zinc-500">Every file in the run directory ({data.files.length})</Accordion.Trigger>
                    <Accordion.Content>
                        <ArtifactFiles files={data.files} unclassified={data.unclassified} scratch={data.scratch} idPrefix={`lane-${laneId}`} />
                    </Accordion.Content>
                </Accordion.Item>
            </Accordion>
        </div>
    );
}
