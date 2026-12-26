import { Head } from '@inertiajs/react';
import { Accordion, Badge, Callout, Card, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/**
 * The golden kit host (lab:kit-host) and every installed candidate
 * (lab:install-candidate, for the lab lanes and for the kit site project),
 * read from disk. The page spawns nothing, so it lists every golden it finds
 * rather than computing the current key.
 */

type Golden = {
    key: string;
    building: boolean;
    built_at: string | null;
    starter_commit: string | null;
    starter_version: string | null;
    starter_source: string | null;
    timings_s: Record<string, number>;
    candidates: Record<string, { name?: string; commit?: string }> | unknown[];
    npm: Record<string, string>;
    composer: Record<string, { version: string; reference: string | null } | string>;
    overlay: string[];
    has_build_log: boolean;
    build_log_url: string | null;
    modified_at: string;
};
type LaneCandidate = {
    package: string;
    ecosystem: string | null;
    commit: string | null;
    restores_to: string | null;
    name: string | null;
    kind?: string | null;
    integrity?: string | null;
};
type SiteCandidate = { package: string; name: string | null; commit: string | null; kind: string; integrity: string | null; source: string | null };
type SidecarHostRow = {
    /** sidecar-auth, passkeys, cowork, agent-chat or fun-lab; absent on an older payload. */
    benchmark?: string;
    what?: string;
    key: string;
    building: boolean;
    built_at: string | null;
    starter_commit: string | null;
    candidate: { name?: string; commit?: string; path?: string } | null;
    timings_s: Record<string, number>;
    build_log_url: string | null;
    adapter_build_log_url?: string | null;
};

export default function KitHost({
    root,
    goldens,
    lane_candidates,
    site_candidates,
    sidecar_hosts = [],
}: {
    root: string;
    goldens: Golden[];
    lane_candidates: LaneCandidate[];
    site_candidates: SiteCandidate[];
    sidecar_hosts?: SidecarHostRow[];
}) {
    const built = goldens.filter((g) => !g.building);

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Golden hosts" value={String(built.length)} />
                    <StickyStat label="Unfinished builds" value={String(goldens.length - built.length)} tone={goldens.length > built.length ? 'amber' : 'zinc'} />
                    <StickyStat label="Lane candidates" value={String(lane_candidates.length)} />
                    <StickyStat label="Site candidates" value={String(site_candidates.length)} />
                </>
            }
        >
            <Head title="Kit host and candidates" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Kit host and candidates</h1>
            <PageIntro />
            <p className="mb-4 text-sm text-zinc-500">
                Every golden kit host under <span className="font-mono">{root}</span>, newest first. The next kit lane serves the newest one unless its key has moved
                (the starter commit, its lockfiles, the overlay, the manifest or the candidates changed); <code>lab:kit-host --status</code> computes the key.
            </p>

            <div className="grid gap-4 lg:grid-cols-2">
                <Card data-testid="lane-candidates">
                    <div className="p-4">
                        <h2 className="mb-1 font-semibold">Candidates in the lab lanes</h2>
                        <p className="mb-2 text-xs text-zinc-500">
                            <code>lab:install-candidate &lt;package&gt; &lt;commit&gt;</code>; removed with <code>--restore</code>.
                        </p>
                        {lane_candidates.length === 0 ? (
                            <p className="text-sm text-zinc-500">None installed: every lane runs the published releases.</p>
                        ) : (
                            <Table className="text-xs">
                                <Table.Head>
                                    <Table.Row>
                                        <Table.Cell header>Package</Table.Cell>
                                        <Table.Cell header>Ecosystem</Table.Cell>
                                        <Table.Cell header>Candidate commit</Table.Cell>
                                        <Table.Cell header>Installed as</Table.Cell>
                                        <Table.Cell header>Restores to</Table.Cell>
                                    </Table.Row>
                                </Table.Head>
                                <Table.Body>
                                    {lane_candidates.map((c) => (
                                        <Table.Row key={c.package} data-candidate={c.package}>
                                            <Table.Cell className="font-mono">{c.package}</Table.Cell>
                                            <Table.Cell>{c.ecosystem}</Table.Cell>
                                            <Table.Cell className="font-mono">{c.commit}</Table.Cell>
                                            <Table.Cell className="max-w-48 truncate font-mono" title={c.integrity ?? ''}>
                                                {c.kind ?? 'release swap'}
                                                {c.integrity ? ` ${c.integrity}` : ''}
                                            </Table.Cell>
                                            <Table.Cell className="font-mono">{c.restores_to}</Table.Cell>
                                        </Table.Row>
                                    ))}
                                </Table.Body>
                            </Table>
                        )}
                    </div>
                </Card>
                <Card data-testid="site-candidates">
                    <div className="p-4">
                        <h2 className="mb-1 font-semibold">Candidates in the kit site project</h2>
                        <p className="mb-2 text-xs text-zinc-500">
                            <code>lab:install-candidate &lt;package&gt; &lt;commit&gt; --into=site-project</code>. The starter kit, when installed, is what the host is built from.
                        </p>
                        {site_candidates.length === 0 ? (
                            <p className="text-sm text-zinc-500">None installed: the host is the configured starter checkout with the published kit.</p>
                        ) : (
                            <Table className="text-xs">
                                <Table.Head>
                                    <Table.Row>
                                        <Table.Cell header>Package</Table.Cell>
                                        <Table.Cell header>Commit</Table.Cell>
                                        <Table.Cell header>Kind</Table.Cell>
                                        <Table.Cell header>Tarball integrity</Table.Cell>
                                        <Table.Cell header>Source</Table.Cell>
                                    </Table.Row>
                                </Table.Head>
                                <Table.Body>
                                    {site_candidates.map((c) => (
                                        <Table.Row key={c.package} data-site-candidate={c.package}>
                                            <Table.Cell className="font-mono">{c.package}</Table.Cell>
                                            <Table.Cell className="font-mono">{c.commit}</Table.Cell>
                                            <Table.Cell>{c.kind}</Table.Cell>
                                            <Table.Cell className="max-w-48 truncate font-mono" title={c.integrity ?? ''}>
                                                {c.kind === 'starter' ? '(the host is built from it)' : (c.integrity ?? '(none recorded)')}
                                            </Table.Cell>
                                            <Table.Cell className="font-mono">{c.source ?? 'github'}</Table.Cell>
                                        </Table.Row>
                                    ))}
                                </Table.Body>
                            </Table>
                        )}
                    </div>
                </Card>
            </div>

            <Card data-testid="sidecar-hosts" className="mt-4">
                <div className="p-4">
                    <h2 className="mb-1 font-semibold">Fixture hosts (sidecar-auth, passkeys, cowork, agent-chat, fun-lab)</h2>
                    <p className="mb-2 text-xs text-zinc-500">
                        sidecar-auth: the starter kit with the <span className="font-mono">fancy-service-token</span> candidate and nothing else. passkeys: the
                        starter kit with the <span className="font-mono">fancy-passkeys-php</span> candidate, and the Node fixture project holding the browser app built
                        from <span className="font-mono">fancy-passkeys-ui</span> and the <span className="font-mono">fancy-passkeys-js</span> host. cowork: the
                        starter kit with the <span className="font-mono">fancy-cowork-php</span> candidate and Laravel Reverb, and the browser fixture built from the
                        <span className="font-mono"> agent-integrations</span> and <span className="font-mono">fancy-query</span> candidates in the site project. Each is built
                        by the first lane after its candidates or the starter commit change.
                    </p>
                    {sidecar_hosts.length === 0 ? (
                        <p className="text-sm text-zinc-500">None built.</p>
                    ) : (
                        <Table className="text-xs">
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Benchmark</Table.Cell>
                                    <Table.Cell header>Key</Table.Cell>
                                    <Table.Cell header>Starter commit</Table.Cell>
                                    <Table.Cell header>Candidate commit(s)</Table.Cell>
                                    <Table.Cell header>Built</Table.Cell>
                                    <Table.Cell header>Timings (s)</Table.Cell>
                                    <Table.Cell header>Build log</Table.Cell>
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {sidecar_hosts.map((h) => (
                                    <Table.Row key={h.key + (h.building ? '-building' : '')} data-sidecar-host={h.key} data-benchmark={h.benchmark ?? 'sidecar-auth'}>
                                        <Table.Cell>
                                            {h.benchmark ?? 'sidecar-auth'}
                                            {h.what ? <div className="text-zinc-500">{h.what}</div> : null}
                                        </Table.Cell>
                                        <Table.Cell className="font-mono">
                                            {h.key}{' '}
                                            {h.building && (
                                                <Badge color="amber" variant="soft" size="sm">
                                                    unfinished
                                                </Badge>
                                            )}
                                        </Table.Cell>
                                        <Table.Cell className="font-mono">{h.starter_commit?.slice(0, 12) ?? '-'}</Table.Cell>
                                        <Table.Cell className="font-mono">{h.candidate?.commit ?? '-'}</Table.Cell>
                                        <Table.Cell>{h.built_at ?? '-'}</Table.Cell>
                                        <Table.Cell className="font-mono">
                                            {Object.entries(h.timings_s)
                                                .map(([step, s]) => `${step} ${s}`)
                                                .join(', ') || '-'}
                                        </Table.Cell>
                                        <Table.Cell>
                                            {h.build_log_url ? (
                                                <a className="underline" href={h.build_log_url}>
                                                    build.log
                                                </a>
                                            ) : (
                                                '-'
                                            )}
                                            {h.adapter_build_log_url && (
                                                <a className="ml-2 underline" href={h.adapter_build_log_url}>
                                                    adapter/build.log
                                                </a>
                                            )}
                                        </Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    )}
                </div>
            </Card>

            <div className="mt-4 space-y-4">
                {goldens.length === 0 && <Callout color="zinc">No golden host built yet: <code>lab:kit-host</code>.</Callout>}
                {goldens.map((g, index) => {
                    const total = Object.values(g.timings_s).reduce((a, b) => a + b, 0);
                    const candidates = Array.isArray(g.candidates) ? [] : Object.entries(g.candidates);

                    return (
                        <Card key={`${g.key}-${g.building}`} data-testid={`golden-${g.key}`} data-building={g.building ? 'true' : 'false'}>
                            <div className="space-y-3 p-4">
                                <div className="flex flex-wrap items-center gap-2">
                                    <h2 className="font-mono font-semibold">{g.key}</h2>
                                    {g.building ? (
                                        <Badge color="amber" variant="soft">unfinished build</Badge>
                                    ) : index === goldens.findIndex((x) => !x.building) ? (
                                        <Badge color="green" variant="soft">newest</Badge>
                                    ) : null}
                                    {g.build_log_url && (
                                        <a href={g.build_log_url} target="_blank" rel="noreferrer" className="text-sm text-violet-600 hover:underline" data-action="open-build-log">
                                            Build log
                                        </a>
                                    )}
                                </div>
                                {g.building ? (
                                    <p className="text-sm text-zinc-500">
                                        A build that did not finish (or is running now), last touched {g.modified_at}. A failed build leaves its log here.
                                    </p>
                                ) : (
                                    <div className="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                                        <div>
                                            Starter <span className="font-mono">{g.starter_commit}</span>
                                            {g.starter_version ? ` (${g.starter_version})` : ''}
                                        </div>
                                        <div>Built {g.built_at}</div>
                                        <div className="font-mono text-xs text-zinc-500">{g.starter_source}</div>
                                        <div>
                                            {Object.keys(g.npm).length} npm packages, {Object.keys(g.composer).length} Composer packages, {candidates.length} candidates
                                        </div>
                                    </div>
                                )}
                                {Object.keys(g.timings_s).length > 0 && (
                                    <div className="flex flex-wrap gap-1.5" data-testid={`golden-${g.key}-timings`}>
                                        {Object.entries(g.timings_s).map(([step, s]) => (
                                            <Badge key={step} variant="soft" size="sm">
                                                {step} {s}s
                                            </Badge>
                                        ))}
                                        <Badge color="violet" variant="soft" size="sm">
                                            total {total.toFixed(1)}s
                                        </Badge>
                                    </div>
                                )}
                                {!g.building && (
                                    <Accordion type="multiple">
                                        <Accordion.Item value="versions">
                                            <Accordion.Trigger className="py-1 text-xs uppercase tracking-wide text-zinc-500">Installed versions</Accordion.Trigger>
                                            <Accordion.Content>
                                                <Table className="text-xs">
                                                    <Table.Body>
                                                        {Object.entries(g.npm).map(([name, v]) => (
                                                            <Table.Row key={name}>
                                                                <Table.Cell className="font-mono">{name}</Table.Cell>
                                                                <Table.Cell className="font-mono">{v}</Table.Cell>
                                                                <Table.Cell>npm</Table.Cell>
                                                            </Table.Row>
                                                        ))}
                                                        {Object.entries(g.composer).map(([name, v]) => (
                                                            <Table.Row key={name}>
                                                                <Table.Cell className="font-mono">{name}</Table.Cell>
                                                                <Table.Cell className="font-mono">
                                                                    {typeof v === 'string' ? v : `${v.version}${v.reference ? ` @ ${v.reference.slice(0, 12)}` : ''}`}
                                                                </Table.Cell>
                                                                <Table.Cell>composer</Table.Cell>
                                                            </Table.Row>
                                                        ))}
                                                    </Table.Body>
                                                </Table>
                                            </Accordion.Content>
                                        </Accordion.Item>
                                        {candidates.length > 0 && (
                                            <Accordion.Item value="candidates">
                                                <Accordion.Trigger className="py-1 text-xs uppercase tracking-wide text-zinc-500">Candidates it was built with</Accordion.Trigger>
                                                <Accordion.Content>
                                                    <ul className="text-xs">
                                                        {candidates.map(([repo, c]) => (
                                                            <li key={repo} className="font-mono">
                                                                {repo} {c.commit}
                                                            </li>
                                                        ))}
                                                    </ul>
                                                </Accordion.Content>
                                            </Accordion.Item>
                                        )}
                                    </Accordion>
                                )}
                            </div>
                        </Card>
                    );
                })}
            </div>
        </LabChrome>
    );
}
