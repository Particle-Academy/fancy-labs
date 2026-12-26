import { Badge } from '@particle-academy/react-fancy';
import type { TestSpec } from './types';

const LABEL: Record<string, string> = {
    draft: 'draft',
    awaiting_approval: 'awaiting approval',
    approved: 'approved',
    superseded: 'superseded',
};

const AUTHOR: Record<string, string> = {
    builtin: 'built in',
    operator: 'by a person',
    overseer: 'by the Overseer',
};

export function statusLabel(status: string): string {
    return LABEL[status] ?? status.replace(/_/g, ' ');
}

export function authorLabel(author: string): string {
    return AUTHOR[author] ?? `by ${author}`;
}

/**
 * Where a test stands in the gate, and who wrote it.
 *
 * The author is shown because it changes how a draft is read: one the Overseer
 * wrote is an agent's proposal, one a person typed is a person's, and one flabs
 * ships with is the lab's own baseline.
 */
export function TestStatus({ test }: { test: Pick<TestSpec, 'id' | 'status' | 'revision' | 'author'> }) {
    const color =
        test.status === 'approved' ? 'green' : test.status === 'awaiting_approval' ? 'blue' : test.status === 'superseded' ? 'zinc' : 'amber';

    return (
        <span className="flex shrink-0 items-center gap-1.5" data-testid={`test-status-${test.id}`} data-status={test.status}>
            <Badge color="zinc" variant="outline" className="text-[10px]">
                {authorLabel(test.author)} · rev {test.revision}
            </Badge>
            <Badge color={color} variant="soft" className="text-[10px] uppercase">
                {statusLabel(test.status)}
            </Badge>
        </span>
    );
}
