import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Button, Callout, Card, Textarea } from '@particle-academy/react-fancy';
import { postJson, refusalOf } from './http';
import type { LabName } from './types';

/**
 * Describe a test in a sentence; get back a draft to review.
 *
 * ## Why this cannot just be a prompt box
 *
 * A test is a brief PLUS two expectations written BEFORE the run — one for the
 * shape of what is built, one for what it must do. That order is the
 * instrument. Expectations inferred from a result are not expectations; they
 * describe whatever happened and pass by construction.
 *
 * So the sentence becomes a DRAFT, written by a person, in the same store and
 * through the same gate as every other test, and the page it opens on is where
 * the expectations are read before anything can run.
 */
export function TestComposer({ lab }: { lab: LabName }) {
    const user = usePage<{ auth: { user: { id: number } | null } }>().props.auth?.user;
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const draft = async () => {
        if (!text.trim()) return;

        setBusy(true);
        setError(null);
        const answer = await postJson<{ ok?: boolean; url?: string }>('/lab/tests/draft', { lab, description: text });

        if (answer.ok && answer.json.ok && typeof answer.json.url === 'string') {
            // A drafted test is reviewed on its own page before it can run.
            router.visit(answer.json.url);

            return;
        }

        setError(refusalOf(answer, 'Drafting failed.'));
        setBusy(false);
    };

    if (!user) return null;

    if (!open) {
        return (
            <Button variant="ghost" onClick={() => setOpen(true)} className="mb-3" data-action="open-composer" id="open-composer">
                + Describe something worth testing…
            </Button>
        );
    }

    return (
        <Card className="mb-3" data-testid="test-composer">
            <div className="p-3">
                <Textarea
                    id="composer-input"
                    label="What should be tested?"
                    description="Say what should be tested, not how to build it. The draft comes back with a brief and two expectations — read those before trusting any verdict from it."
                    value={text}
                    onValueChange={setText}
                    rows={3}
                    autoFocus
                    placeholder={
                        lab === 'documents'
                            ? 'e.g. a quarterly board deck with a revenue chart and a one-slide summary'
                            : 'e.g. a flow that retries a failing API call three times, then tells someone'
                    }
                    disabled={busy}
                />
                <div className="mt-2 flex flex-wrap items-center gap-2">
                    <Button onClick={() => void draft()} disabled={busy || !text.trim()} data-action="draft-test" id="draft-test">
                        {busy ? 'Drafting…' : 'Draft it'}
                    </Button>
                    <Button variant="ghost" onClick={() => setOpen(false)} disabled={busy} data-action="cancel-composer" id="cancel-composer">
                        Cancel
                    </Button>
                </div>
                {error && (
                    <Callout color="red" className="mt-2" data-testid="composer-error">
                        {error}
                    </Callout>
                )}
            </div>
        </Card>
    );
}
