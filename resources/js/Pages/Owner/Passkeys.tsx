import { Head, router } from '@inertiajs/react';
import { Badge, Callout, Card, Table } from '@particle-academy/react-fancy';
import { PasskeyManager, registerPasskey, type PasskeyManagerState, type PasskeySummary } from '@particle-academy/fancy-passkeys-ui';
import '@particle-academy/fancy-passkeys-ui/styles.css';
import { useEffect, useState } from 'react';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { ownerTransport } from '@/lab/stepUp';
import { PageIntro } from '@/components/PageIntro';

type TrailRow = {
    seq: number;
    at: string;
    actor: string;
    type: string;
    action: string | null;
    ref: string | null;
    address: string | null;
    credential_id: string | null;
    user_verified: boolean | null;
    break_glass: boolean;
    ok: boolean;
    problems: string[];
};

type Props = {
    owner: string | null;
    passkeys: PasskeySummary[];
    break_glass_open: boolean;
    gated: string[];
    rp_id: string;
    trail: TrailRow[];
};

const transport = ownerTransport();

/**
 * The owner's passkeys and the step-up trail (App\Http\Controllers\OwnerPasskeysController).
 *
 * Every Change Council owner action needs a fresh passkey assertion bound to
 * that action. This page enrols and revokes the passkeys that make them, and
 * lists every step-up in the council audit log, each re-verified from the log
 * alone (the same check `php artisan lab:step-up-verify` runs).
 */
export default function OwnerPasskeys({ owner, passkeys, break_glass_open, gated, rp_id, trail }: Props) {
    const [manager, setManager] = useState<PasskeyManagerState>({ passkeys, pendingRevoke: null, renamingId: null, draftName: '', status: 'idle', error: null });
    // The server's list is the truth: every enrol and revoke reloads the props.
    useEffect(() => setManager((m) => ({ ...m, passkeys })), [passkeys]);
    const verified = trail.filter((t) => t.ok).length;

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Passkeys" value={String(passkeys.length)} tone={passkeys.length > 0 ? 'green' : 'red'} />
                    <StickyStat label="Step-ups in the log" value={`${verified} of ${trail.length} verify`} tone={verified === trail.length ? 'green' : 'red'} />
                    <StickyStat label="Relying party" value={rp_id} />
                </>
            }
        >
            <Head title="Owner passkeys" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Owner passkeys</h1>
            <PageIntro />
            <p className="mb-4 text-sm text-zinc-500">
                The lab has no sign-in: every request acts as the owner ({owner ?? 'none configured'}). So a council owner action needs a fresh passkey
                confirmation, made by you at your device and bound to that one action. Gated: <span className="font-mono">{gated.join(', ') || 'nothing'}</span>.
            </p>

            {break_glass_open && (
                <Callout color="amber" className="mb-4" data-testid="break-glass-open">
                    No passkey is enrolled, so no owner action can be confirmed. The first enrolment needs no confirmation (there is nothing to confirm with):
                    it is the one break-glass, and it is recorded in the council audit log. Every later enrolment, and every revoke, needs a passkey you
                    already have.
                </Callout>
            )}

            <Card className="mb-4" data-testid="owner-passkeys">
                <div className="p-4">
                    <PasskeyManager
                        surfaceId="owner-passkeys"
                        value={manager}
                        onChange={setManager}
                        emptyLabel="No passkeys enrolled."
                        onEnroll={async () => {
                            await registerPasskey(transport, { name: `Owner passkey ${passkeys.length + 1}` });
                            router.reload();
                        }}
                        onRevoke={async ({ id }) => {
                            await transport.post(`/${encodeURIComponent(id)}/revoke`);
                            router.reload();
                        }}
                    />
                </div>
            </Card>

            <Card data-testid="step-up-trail">
                <div className="p-4">
                    <h2 className="mb-1 font-semibold">Step-up trail</h2>
                    <p className="mb-2 text-xs text-zinc-500">
                        Every step-up, enrolment and revoke in the council audit log, newest first. Each signature is re-checked here from the log alone: the
                        signed challenge must be sha256 of the recorded action, and the signature must verify with the recorded public key.
                    </p>
                    {trail.length === 0 ? (
                        <p className="text-sm text-zinc-500">None yet.</p>
                    ) : (
                        <Table className="text-xs">
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Seq</Table.Cell>
                                    <Table.Cell header>At</Table.Cell>
                                    <Table.Cell header>Event</Table.Cell>
                                    <Table.Cell header>Action</Table.Cell>
                                    <Table.Cell header>Passkey</Table.Cell>
                                    <Table.Cell header>Verified offline</Table.Cell>
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {trail.map((t) => (
                                    <Table.Row key={t.seq} data-trail-seq={t.seq} data-trail-ok={t.ok ? 'true' : 'false'}>
                                        <Table.Cell className="font-mono">{t.seq}</Table.Cell>
                                        <Table.Cell className="font-mono">{t.at}</Table.Cell>
                                        <Table.Cell className="font-mono">{t.type}</Table.Cell>
                                        <Table.Cell className="font-mono">{[t.action, t.ref, t.address].filter(Boolean).join(' ') || '-'}</Table.Cell>
                                        <Table.Cell className="font-mono">{t.credential_id?.slice(0, 12) ?? '-'}</Table.Cell>
                                        <Table.Cell>
                                            {t.break_glass ? (
                                                <Badge color="amber" variant="soft" size="sm">
                                                    break-glass (no assertion)
                                                </Badge>
                                            ) : (
                                                <Badge color={t.ok ? 'green' : 'red'} variant="soft" size="sm">
                                                    {t.ok ? (t.user_verified ? 'signature OK, user verified' : 'signature OK') : t.problems.join('; ')}
                                                </Badge>
                                            )}
                                        </Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    )}
                </div>
            </Card>
        </LabChrome>
    );
}
