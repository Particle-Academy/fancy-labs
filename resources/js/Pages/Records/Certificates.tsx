import { Head, Link } from '@inertiajs/react';
import { Badge, Callout, Card, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro, SectionIntro } from '@/components/PageIntro';

/**
 * Release certificates (lab:certify), the lab gate's exemptions (lab:exempt),
 * maintenance exceptions (lab:maintenance-exception),
 * benchmarks (lab:benchmark), the public key (lab:certify-keygen) and the
 * `lab:certify --coverage` table -- read from the local lab-certificates clone
 * and the lab database. Nothing here signs or publishes.
 */

type Certificate = {
    package: string;
    version?: string;
    commit?: string | null;
    ecosystem?: string | null;
    tests?: { id: string; result: string; run_id: number }[];
    benchmarks?: string[];
    known_red?: unknown[];
    paid_runs?: number | null;
    judged?: string;
    judged_ruling?: string | null;
    judged_recorded?: boolean;
    judged_rulings?: string[];
    model_lanes?: string;
    lab_commit?: string | null;
    issued_at?: string | null;
    verifies?: boolean;
    path_matches?: boolean;
    malformed?: boolean;
    path: string;
    url?: string | null;
};
type Exempt = {
    package: string;
    reason: string;
    revoked: boolean;
    standing: boolean;
    refusal: string | null;
    issued_at: string | null;
    lab_commit: string | null;
    verifies: boolean;
    path: string;
    url: string | null;
};
type Maintenance = {
    package: string;
    version: string;
    commit: string | null;
    line: string | null;
    reason: string | null;
    checks: string[];
    issued_at: string | null;
    refusal: string | null;
    path: string;
    url: string | null;
};
type Revocation = {
    package: string;
    version?: string;
    commit?: string | null;
    reason?: string;
    issued_at?: string | null;
    certificate_sha256?: string;
    verifies: boolean;
    path_matches: boolean;
    active_certificate_present?: boolean;
    malformed?: boolean;
    path: string;
    url?: string | null;
};
type Benchmark = { slug: string; title: string; tests: number[]; packages: string[]; description?: string | null; test_titles: Record<number, string> };
type CoverageRow = { package: string; ecosystem: string; tests_using: number; tests_required: number; covered_because: string; benchmarks: string; judged: string; model_lanes: string };
type PythonCorrection = { id: string; test_id: number; revision: number; run_id: number; lane_id: number; package: { repo: string; version: string; reference: string | null }; reason: string; approval: { message_id: string }; evidence_sha256: string };
type CanonicalBinding = { id: string; event_id: string; schema: string; report_sha256: string; used_sha256: string; approval: { message_id: string } };
type CorrectionHealth = { ok: boolean; events: { id: string; package: string; ok: boolean; problem: string | null }[] };
type Props = {
    clone: { exists: boolean; commit: string | null; fetched_at: string | null; remote: string | null };
    public_key: {
        path: string;
        present: boolean;
        fingerprint: string | null;
        keys: { id: string; not_before: string | null; not_after: string | null; unlabelled: boolean; frozen: number | null }[];
    };
    certificates: Certificate[];
    revocations: Revocation[];
    exemptions: Exempt[];
    maintenance_exceptions?: Maintenance[];
    benchmarks: Benchmark[];
    coverage: CoverageRow[];
    python_corrections?: PythonCorrection[];
    python_canonical_bindings?: CanonicalBinding[];
    python_correction_health?: CorrectionHealth;
};

const short = (sha?: string | null) => (sha ? sha.slice(0, 12) : '-');

function External({ url, children }: { url: string | null | undefined; children: React.ReactNode }) {
    return url ? (
        <a href={url} target="_blank" rel="noreferrer noopener" className="text-violet-600 hover:underline">
            {children}
        </a>
    ) : (
        <span>{children}</span>
    );
}

function CanonicalBindingAudit({ binding }: { binding?: CanonicalBinding }) {
    if (!binding) return null;

    return <div className="mt-2 space-y-1 break-all text-xs" data-canonical-binding={binding.id}>
        <div>Canonical binding: <code>{binding.schema}</code></div>
        <div className="font-mono">Report: {binding.report_sha256}</div>
        <div className="font-mono">Used: {binding.used_sha256}</div>
        <div className="font-mono">Approval: {binding.approval.message_id}</div>
    </div>;
}

export default function Certificates({ clone, public_key, certificates, revocations, exemptions, maintenance_exceptions = [], benchmarks, coverage, python_corrections = [], python_canonical_bindings = [], python_correction_health = { ok: true, events: [] } }: Props) {
    const standing = exemptions.filter((e) => e.standing);
    const blocked = coverage.filter((r) => r.tests_required === 0 && !standing.some((e) => e.package === r.package));

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Certificates" value={String(certificates.length)} />
                    <StickyStat label="Standing exemptions" value={String(standing.length)} />
                    <StickyStat label="Benchmarks" value={String(benchmarks.length)} />
                    <StickyStat label="Covered packages" value={String(coverage.length)} />
                    <StickyStat label="Blocked" value={String(blocked.length)} tone={blocked.length > 0 ? 'red' : 'green'} />
                </>
            }
        >
            <Head title="Release certificates" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Release certificates</h1>
            <PageIntro />
            {!python_correction_health.ok && (
                <Callout color="red" className="mb-4" data-testid="python-coverage-health">
                    <p className="font-semibold">Python correction evidence needs attention</p>
                    <p>Each affected package is blocked until its evidence is restored. Unrelated package plans remain available.</p>
                    <ul className="mt-2 list-disc pl-5">{python_correction_health.events.filter((event) => !event.ok).map((event) => (
                        <li key={event.id}><span className="font-mono">{event.id}</span>: {event.problem}</li>
                    ))}</ul>
                    <p className="mt-2">Read-only health check: <code>php artisan lab:certify --coverage-health</code>.</p>
                </Callout>
            )}
            <p className="mb-3 text-sm text-zinc-500">
                What <code>lab:certify</code> and <code>lab:exempt</code> published, read from the local clone of lab-certificates. The release gates read the remote;
                this page reads the clone and does not fetch, so check the clone below before trusting it is current.
            </p>

            <Callout color={clone.exists ? 'zinc' : 'red'} className="mb-4" data-testid="certificates-clone">
                {clone.exists ? (
                    <>
                        Clone at <span className="font-mono">{short(clone.commit)}</span>, last fetched {clone.fetched_at ?? 'never'}.{' '}
                        <code>lab:certify --coverage</code> refreshes it.{' '}
                        {clone.remote && <External url={clone.remote}>Open lab-certificates</External>}
                    </>
                ) : (
                    'No lab-certificates clone on this machine: lab:certify creates it on its first publish.'
                )}{' '}
                Key list <span className="font-mono">{public_key.path}</span>: {public_key.present ? <>signing with <span className="font-mono">{public_key.fingerprint ?? 'no active key'}</span></> : 'missing or invalid'}.
                {public_key.keys.length > 1 && (
                    <ul data-testid="certificate-keys" className="mt-2 list-disc pl-5">
                        {public_key.keys.map((k) => (
                            <li key={k.id} data-key-id={k.id}>
                                <span className="font-mono">{k.id}</span>
                                {k.unlabelled && ' (certificates with no key id)'}
                                {k.not_after ? `: retired ${k.not_after}, verifies its ${k.frozen ?? 0} published record(s) only` : `: active since ${k.not_before ?? 'the start'}`}
                            </li>
                        ))}
                    </ul>
                )}
            </Callout>

            <Card data-testid="certificates-list">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Certificates</h2>
                    {certificates.length === 0 && <p className="text-sm text-zinc-500">None published.</p>}
                    {certificates.length > 0 && (
                        <Table className="overflow-x-auto text-xs">
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Package</Table.Cell>
                                    <Table.Cell header>Version</Table.Cell>
                                    <Table.Cell header>Commit</Table.Cell>
                                    <Table.Cell header>Tests</Table.Cell>
                                    <Table.Cell header>Benchmarks</Table.Cell>
                                    <Table.Cell header>Judged</Table.Cell>
                                    <Table.Cell header>Lab commit</Table.Cell>
                                    <Table.Cell header>Issued</Table.Cell>
                                    <Table.Cell header>Signature</Table.Cell>
                                    <Table.Cell header>JSON</Table.Cell>
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {certificates.map((c) => (
                                    <Table.Row key={c.path} data-certificate={c.path}>
                                        <Table.Cell className="font-mono">{c.package}</Table.Cell>
                                        <Table.Cell className="font-mono">{c.version ?? '-'}</Table.Cell>
                                        <Table.Cell className="font-mono" title={c.commit ?? ''}>
                                            {short(c.commit)}
                                        </Table.Cell>
                                        <Table.Cell>
                                            <div className="flex flex-wrap gap-1">
                                                {(c.tests ?? []).map((t) => (
                                                    <Link key={`${t.id}-${t.run_id}`} href={`/runs/${t.run_id}`} className="font-mono text-violet-600 hover:underline">
                                                        {t.id} ({t.result}, run {t.run_id})
                                                    </Link>
                                                ))}
                                            </div>
                                        </Table.Cell>
                                        <Table.Cell className="font-mono">{(c.benchmarks ?? []).join(', ') || '-'}</Table.Cell>
                                        <Table.Cell data-judged={c.judged ?? 'full'} data-model-lanes={c.model_lanes ?? 'counted'}>
                                            <Badge color={c.judged === 'structural' || c.judged === 'scored' ? 'amber' : 'zinc'} variant="soft" size="sm">
                                                {c.judged ?? 'full'}
                                            </Badge>
                                            {c.model_lanes === 'excluded' && (
                                                <Badge color="amber" variant="soft" size="sm" className="ml-1">
                                                    model lanes excluded
                                                </Badge>
                                            )}
                                            {(c.judged_rulings ?? (c.judged_ruling ? [c.judged_ruling] : [])).map((ruling) => (
                                                <div key={ruling} className="font-mono text-[10px] text-zinc-500">
                                                    {ruling}
                                                </div>
                                            ))}
                                            {c.judged_recorded === false && <div className="text-[10px] text-zinc-500">not recorded (before the policy)</div>}
                                        </Table.Cell>
                                        <Table.Cell className="font-mono">{short(c.lab_commit)}</Table.Cell>
                                        <Table.Cell className="whitespace-nowrap">{c.issued_at ?? '-'}</Table.Cell>
                                        <Table.Cell>
                                            {c.malformed ? (
                                                <Badge color="red" variant="soft" size="sm">malformed</Badge>
                                            ) : c.verifies && c.path_matches ? (
                                                <Badge color="green" variant="soft" size="sm">verifies</Badge>
                                            ) : (
                                                <Badge color="red" variant="soft" size="sm">{c.verifies ? 'path mismatch' : 'does not verify'}</Badge>
                                            )}
                                        </Table.Cell>
                                        <Table.Cell>
                                            <External url={c.url}>{c.path}</External>
                                        </Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    )}
                </div>
            </Card>

            <Card className="mt-4" data-testid="certificate-withdrawals">
                <div className="p-4">
                    <h2 className="mb-1 font-semibold">Certificate withdrawals</h2>
                    <p className="mb-2 text-xs text-zinc-500">Signed withdrawal history. A later certificate requires a fresh evaluation of the current requirements.</p>
                    {revocations.length === 0 && <p className="text-sm text-zinc-500">None recorded.</p>}
                    {revocations.length > 0 && (
                        <Table className="overflow-x-auto text-xs">
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Package / version</Table.Cell>
                                    <Table.Cell header>Commit / file digest</Table.Cell>
                                    <Table.Cell header>Reason</Table.Cell>
                                    <Table.Cell header>Issued</Table.Cell>
                                    <Table.Cell header>Record</Table.Cell>
                                    <Table.Cell header>Current certificate</Table.Cell>
                                    <Table.Cell header>JSON</Table.Cell>
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {revocations.map((r) => (
                                    <Table.Row key={r.path} data-withdrawal={r.path}>
                                        <Table.Cell className="font-mono">{r.package} {r.version ?? '-'}</Table.Cell>
                                        <Table.Cell className="font-mono">
                                            <div title={r.commit ?? ''}>{short(r.commit)}</div>
                                            <div title={r.certificate_sha256}>{short(r.certificate_sha256)}</div>
                                        </Table.Cell>
                                        <Table.Cell>{r.reason ?? '-'}</Table.Cell>
                                        <Table.Cell>{r.issued_at ?? '-'}</Table.Cell>
                                        <Table.Cell>
                                            <Badge color={r.verifies && r.path_matches ? 'green' : 'red'} variant="soft" size="sm">
                                                {r.verifies && r.path_matches ? 'verifies' : 'invalid record'}
                                            </Badge>
                                        </Table.Cell>
                                        <Table.Cell>{r.malformed ? 'unknown' : r.active_certificate_present ? 'Present after withdrawal' : 'Absent'}</Table.Cell>
                                        <Table.Cell><External url={r.url}>{r.path}</External></Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    )}
                </div>
            </Card>

            <Card className="mt-4" data-testid="exemptions-list">
                <div className="p-4">
                    <h2 className="mb-1 font-semibold">Exempt from the lab gate</h2>
                    <p className="mb-2 text-xs text-zinc-500">
                        These release without a certificate. The lab gate only: each stays in every drift watcher. A revoked or unverifiable record is listed and
                        does not count.
                    </p>
                    {exemptions.length === 0 && <p className="text-sm text-zinc-500">None.</p>}
                    {exemptions.length > 0 && (
                        <Table className="overflow-x-auto text-xs">
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Package</Table.Cell>
                                    <Table.Cell header>State</Table.Cell>
                                    <Table.Cell header>Reason</Table.Cell>
                                    <Table.Cell header>Issued</Table.Cell>
                                    <Table.Cell header>Lab commit</Table.Cell>
                                    <Table.Cell header>JSON</Table.Cell>
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {exemptions.map((e) => (
                                    <Table.Row key={e.path} data-exempt={e.package}>
                                        <Table.Cell className="font-mono">{e.package}</Table.Cell>
                                        <Table.Cell>
                                            <Badge color={e.standing ? 'green' : e.revoked ? 'zinc' : 'red'} variant="soft" size="sm">
                                                {e.standing ? 'standing' : e.revoked ? 'revoked' : `not counted: ${e.refusal}`}
                                            </Badge>
                                        </Table.Cell>
                                        <Table.Cell>{e.reason}</Table.Cell>
                                        <Table.Cell className="whitespace-nowrap">{e.issued_at ?? '-'}</Table.Cell>
                                        <Table.Cell className="font-mono">{short(e.lab_commit)}</Table.Cell>
                                        <Table.Cell>
                                            <External url={e.url}>{e.path}</External>
                                        </Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    )}
                </div>
            </Card>

            <Card className="mt-4" data-testid="maintenance-exceptions-list">
                <div className="p-4">
                    <h2 className="mb-1 font-semibold">Maintenance exceptions</h2>
                    <p className="mb-2 text-xs text-zinc-500">
                        Security backports on an old kit line, released on the package's own checks. No lab test ran on these versions. Each covers one version at one
                        commit.
                    </p>
                    {maintenance_exceptions.length === 0 && <p className="text-sm text-zinc-500">None.</p>}
                    {maintenance_exceptions.length > 0 && (
                        <Table className="overflow-x-auto text-xs">
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Package / version</Table.Cell>
                                    <Table.Cell header>Line</Table.Cell>
                                    <Table.Cell header>Commit</Table.Cell>
                                    <Table.Cell header>Reason</Table.Cell>
                                    <Table.Cell header>Package checks</Table.Cell>
                                    <Table.Cell header>Issued</Table.Cell>
                                    <Table.Cell header>Record</Table.Cell>
                                    <Table.Cell header>JSON</Table.Cell>
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {maintenance_exceptions.map((m) => (
                                    <Table.Row key={m.path} data-maintenance-exception={m.path}>
                                        <Table.Cell className="font-mono">{m.package} {m.version}</Table.Cell>
                                        <Table.Cell className="font-mono">{m.line ?? '-'}</Table.Cell>
                                        <Table.Cell className="font-mono"><span title={m.commit ?? ''}>{short(m.commit)}</span></Table.Cell>
                                        <Table.Cell>{m.reason ?? '-'}</Table.Cell>
                                        <Table.Cell>{m.checks.map((check, i) => <div key={i}>{check}</div>)}</Table.Cell>
                                        <Table.Cell className="whitespace-nowrap">{m.issued_at ?? '-'}</Table.Cell>
                                        <Table.Cell>
                                            <Badge color={m.refusal === null ? 'green' : 'red'} variant="soft" size="sm">
                                                {m.refusal === null ? 'verifies' : `not counted: ${m.refusal}`}
                                            </Badge>
                                        </Table.Cell>
                                        <Table.Cell><External url={m.url}>{m.path}</External></Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    )}
                </div>
            </Card>

            <Card className="mt-4" data-testid="python-coverage-corrections">
                <div className="p-4">
                    <h2 className="mb-1 font-semibold">Reviewed Python observations</h2>
                    <p className="mb-3 text-xs text-zinc-500">These records correct individual legacy import observations. Original runs and artifacts are retained. Later package use still counts.</p>
                    {python_corrections.length === 0 ? <p className="text-sm text-zinc-500">No historical Python observations have been corrected.</p> : (
                        <Table><Table.Head><Table.Row><Table.Cell header>Event / package</Table.Cell><Table.Cell header>Test / run</Table.Cell><Table.Cell header>Reason / approval</Table.Cell></Table.Row></Table.Head>
                            <Table.Body>{python_corrections.map((event) => (
                                <Table.Row key={event.id} data-python-correction={event.id}>
                                    <Table.Cell><div className="font-mono">{event.id}</div><div>{event.package.repo} {event.package.version} ({short(event.package.reference)})</div></Table.Cell>
                                    <Table.Cell><Link href={`/tests/${event.test_id}`}>test-{event.test_id}, revision {event.revision}</Link><div><Link href={`/runs/${event.run_id}`}>run {event.run_id}, lane {event.lane_id}</Link></div></Table.Cell>
                                    <Table.Cell><div>{event.reason}</div><div className="mt-1 break-all font-mono text-xs">{event.approval.message_id}</div><div className="mt-1 break-all font-mono text-xs">Evidence: {event.evidence_sha256}</div><CanonicalBindingAudit binding={python_canonical_bindings.find((binding) => binding.event_id === event.id)} /></Table.Cell>
                                </Table.Row>
                            ))}</Table.Body>
                        </Table>
                    )}
                </div>
            </Card>

            <Card className="mt-4" data-testid="coverage-table">
                <div className="p-4">
                    <h2 className="mb-1 font-semibold">Coverage (lab:certify --coverage)</h2>
                    <p className="mb-2 text-xs text-zinc-500">
                        The rows the command prints, from the same class. Every package not listed has no lab suite, and the strict gate blocks its releases.
                        Judged: which verdicts a covering lane must pass. full is structural and semantic; structural is the structural outcome alone, by the
                        owner rulings named. Model lanes: counted means paid model lanes cover the package like any other; excluded means they never count
                        toward it, and only reference and kit lanes judge it.
                    </p>
                    <Table className="overflow-x-auto text-xs">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Package</Table.Cell>
                                <Table.Cell header>Ecosystem</Table.Cell>
                                <Table.Cell header>Tests using it</Table.Cell>
                                <Table.Cell header>Tests required</Table.Cell>
                                <Table.Cell header>Covered because</Table.Cell>
                                <Table.Cell header>Benchmarks</Table.Cell>
                                <Table.Cell header>Judged</Table.Cell>
                                <Table.Cell header>Model lanes</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {coverage.map((r) => (
                                <Table.Row key={r.package} data-coverage={r.package}>
                                    <Table.Cell className="font-mono">{r.package}</Table.Cell>
                                    <Table.Cell>{r.ecosystem}</Table.Cell>
                                    <Table.Cell className="font-mono">{r.tests_using}</Table.Cell>
                                    <Table.Cell className="font-mono">{r.tests_required}</Table.Cell>
                                    <Table.Cell className={r.tests_required === 0 ? 'text-amber-700 dark:text-amber-400' : ''}>{r.covered_because}</Table.Cell>
                                    <Table.Cell className="font-mono">{r.benchmarks}</Table.Cell>
                                    <Table.Cell className="font-mono" data-judged={r.judged}>
                                        {r.judged}
                                    </Table.Cell>
                                    <Table.Cell
                                        className={r.model_lanes === 'excluded' ? 'font-mono text-amber-700 dark:text-amber-400' : 'font-mono'}
                                        data-model-lanes={r.model_lanes}
                                    >
                                        {r.model_lanes}
                                    </Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </div>
            </Card>

            <Card className="mt-4" data-testid="benchmarks-list">
                <div className="p-4">
                    <h2 className="mb-1 font-semibold">Benchmarks (lab:benchmark)</h2>
                    <SectionIntro section="benchmarks" />
                    {benchmarks.length === 0 && <p className="text-sm text-zinc-500">None.</p>}
                    <div className="space-y-3">
                        {benchmarks.map((b) => (
                            <div key={b.slug} data-benchmark={b.slug}>
                                <div className="text-sm">
                                    <span className="font-mono font-semibold">{b.slug}</span> {b.title}
                                </div>
                                {b.description && <p className="text-xs text-zinc-500">{b.description}</p>}
                                <div className="mt-1 text-xs">
                                    Declares: <span className="font-mono">{b.packages.join(', ') || '(none)'}</span>
                                </div>
                                <div className="mt-1 flex flex-wrap gap-2 text-xs">
                                    {b.tests.map((id) => (
                                        <Link key={id} href={`/tests/${id}`} className="text-violet-600 hover:underline">
                                            test-{id} {b.test_titles[id] ?? ''}
                                        </Link>
                                    ))}
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </Card>
        </LabChrome>
    );
}
