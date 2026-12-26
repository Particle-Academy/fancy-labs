import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Button, Callout, Modal, Text } from '@particle-academy/react-fancy';
import { deleteJson, getJson, refusalOf } from '@/lab/http';

/**
 * "Delete run" in the run room: the twin of `lab:run-delete`, through the same
 * App\Lab\Lanes\RunDeletion. The confirmation first reads what the delete
 * would remove (every row count, every file and directory, what is kept because
 * another run shares it), or why it is refused, in the server's words: a run
 * still running, or one a lab certificate cites as evidence. Nothing is removed
 * until the person confirms, and the delete is audited (Records > Run deletions).
 */

type Plan = {
    refusals: string[];
    rows: Record<string, number>;
    paths: { path: string; kind: string; files: number; bytes: number }[];
    shared: { path: string; why: string }[];
    spend_usd: number;
};

const size = (bytes: number) => (bytes < 1024 ? `${bytes} B` : bytes < 1048576 ? `${(bytes / 1024).toFixed(1)} KB` : `${(bytes / 1048576).toFixed(1)} MB`);

export function RunDelete({ runId, testUrl }: { runId: number; testUrl: string }) {
    const [open, setOpen] = useState(false);
    const [plan, setPlan] = useState<Plan | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [refusals, setRefusals] = useState<string[]>([]);
    const [busy, setBusy] = useState(false);

    const start = async () => {
        setOpen(true);
        setPlan(null);
        setError(null);
        setRefusals([]);
        const answer = await getJson<Plan>(`/lab/runs/${runId}/deletion`);
        if (!answer.ok) {
            setError(refusalOf(answer, 'What this delete would remove could not be read.'));

            return;
        }
        setPlan(answer.json);
        setRefusals(answer.json.refusals);
    };

    const confirm = async () => {
        setBusy(true);
        setError(null);
        const answer = await deleteJson<{ redirect: string; refusals?: string[] }>(`/lab/runs/${runId}`);
        setBusy(false);
        if (!answer.ok) {
            if (Array.isArray(answer.json.refusals)) setRefusals(answer.json.refusals);
            else setError(refusalOf(answer, 'The run could not be deleted.'));

            return;
        }
        setOpen(false);
        router.visit(answer.json.redirect || testUrl);
    };

    const rows = plan ? Object.entries(plan.rows).filter(([, n]) => n > 0) : [];
    const files = plan ? plan.paths.reduce((n, p) => n + p.files, 0) : 0;
    const bytes = plan ? plan.paths.reduce((n, p) => n + p.bytes, 0) : 0;

    return (
        <>
            <Button color="red" variant="ghost" onClick={() => void start()} data-action="delete-run" id={`delete-run-${runId}`} title="Delete this run, its rows and every file it wrote. Asks first.">
                Delete run
            </Button>
            <Modal open={open} onClose={() => setOpen(false)} size="lg">
                <Modal.Header>Delete run #{runId}?</Modal.Header>
                <Modal.Body className="space-y-3" data-testid="run-delete-plan">
                    {!plan && !error && <Text size="sm">Reading what this delete would remove…</Text>}
                    {refusals.length > 0 && (
                        <Callout color="red" data-testid="run-delete-refused">
                            <div className="font-semibold">This run cannot be deleted.</div>
                            <ul className="mt-1 list-disc pl-5 text-sm">
                                {refusals.map((why) => (
                                    <li key={why}>{why}</li>
                                ))}
                            </ul>
                        </Callout>
                    )}
                    {plan && refusals.length === 0 && (
                        <>
                            <Text size="sm">
                                This removes {rows.reduce((n, [, c]) => n + c, 0)} database rows and {files} files ({size(bytes)}). It cannot be undone; an
                                audit line is kept.
                            </Text>
                            <ul className="max-h-64 overflow-auto rounded border p-2 font-mono text-xs" data-testid="run-delete-paths">
                                {rows.map(([table, n]) => (
                                    <li key={table}>
                                        {n} × {table}
                                    </li>
                                ))}
                                {plan.paths.map((p) => (
                                    <li key={p.path} title={p.kind}>
                                        {p.path} ({p.files} files)
                                    </li>
                                ))}
                            </ul>
                            {plan.shared.length > 0 && (
                                <Callout color="amber">
                                    Kept, because another run still points at it:
                                    {plan.shared.map((s) => (
                                        <div key={s.path} className="font-mono text-xs">
                                            {s.path}: {s.why}
                                        </div>
                                    ))}
                                </Callout>
                            )}
                            {plan.spend_usd > 0 && <Text size="sm">The ${plan.spend_usd.toFixed(4)} this run spent is recorded in the audit line.</Text>}
                        </>
                    )}
                    {error && <Callout color="red">{error}</Callout>}
                </Modal.Body>
                <Modal.Footer>
                    <div className="flex justify-end gap-2">
                        <Button variant="ghost" onClick={() => setOpen(false)} data-action="delete-run-cancel" id={`delete-run-cancel-${runId}`}>
                            Keep the run
                        </Button>
                        <Button
                            color="red"
                            disabled={!plan || refusals.length > 0 || busy}
                            loading={busy}
                            onClick={() => void confirm()}
                            data-action="delete-run-confirm"
                            id={`delete-run-confirm-${runId}`}
                        >
                            Delete run #{runId} and its files
                        </Button>
                    </div>
                </Modal.Footer>
            </Modal>
        </>
    );
}
