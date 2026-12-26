// The `template-builder-v1` benchmark's browser app: what a consumer builds with
// @particle-academy/fancy-template-ui. One page, the builder, wired the way the
// package's AGENTS.md says a host wires it:
//
//   - fields and a line-items list, with samples;
//   - one host block kind (`acme:totals`), required exactly once;
//   - a fixed picture from `pickImage`;
//   - the EXACT preview: `renderPreview` posts the template to the host, which
//     renders it with fancy-template (PHP) and writes it with fine-print, then
//     serves fine-print's own page images.
//
// The driver (lanes/template-builder/driver.mjs) drives it only through the
// package's `data-ftb-*` handles, react-fancy's own handles and this app's
// `window.__tb` hooks, which report facts and inject staged proposals the way a
// bridge would. Nothing here edits the template behind the builder's back.
//
// `?reopen` mounts a fresh builder on the template the last session saved
// (localStorage `tb-saved`), and counts any onChange it fires while opening.
import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    TemplateBuilder,
    compile,
    defineKind,
    openTemplate,
    type BlockKind,
    type BuilderOp,
    type FieldDef,
    type ListDef,
    type TemplateEnvelope,
} from '@particle-academy/fancy-template-ui';
import type { Proposal } from '@particle-academy/fancy-doc-commons';
import './lab.css';

/** A 1x1 PNG, the fixed picture `pickImage` hands back. */
const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

const fields: FieldDef[] = [
    { label: 'Customer name', token: 'customer.name', sample: 'Ada Lovelace' },
    { label: 'Quote number', token: 'quote.number', sample: 'Q-1001' },
    { label: 'Quote total', token: 'quote.total', sample: '1,250.00' },
];
const lists: ListDef[] = [
    {
        label: 'Line items',
        token: 'lines',
        itemFields: [
            { label: 'Title', token: 'title', sample: 'Engine' },
            { label: 'Description', token: 'body', sample: 'One analytical engine.' },
            { label: 'Amount', token: 'amount', sample: '100.00' },
        ],
    },
];
const totals = defineKind({
    kind: 'acme:totals',
    label: 'Quote totals',
    schema: { type: 'object', properties: { label: { type: 'string', maxLength: 40 } }, required: ['label'] },
    defaults: { label: 'Total' },
    required: 'once',
    render: (props, ctx) => [
        { type: 'paragraph', align: 'right', runs: [{ text: `${props.label}: `, bold: true }, { text: ctx.fieldToken('quote.total'), bold: true }] },
    ],
}) as BlockKind;
const kinds = [totals];
const ctx = { fields, lists, kinds };

/** The record the preview renders: three line items, so "a page each" gives three pages. */
export const DATA = {
    customer: { name: 'Ada Lovelace' },
    quote: { number: 'Q-2042', total: '3,600.00' },
    lines: [
        { title: 'Difference engine', body: 'A calculating machine for polynomial tables.', amount: '1,200.00' },
        { title: 'Analytical engine', body: 'A general-purpose machine with a mill and a store.', amount: '2,000.00' },
        { title: 'Installation', body: 'Delivery, assembly and a week of training.', amount: '400.00' },
    ],
};

type Lab = {
    template: TemplateEnvelope | null;
    changes: number;
    previews: Array<{ count: number; key: string }>;
    pending: Proposal<BuilderOp>[];
    accepted: string[];
    rejected: string[];
    setPending(p: Proposal<BuilderOp>[]): void;
    recompiled(): unknown;
    reopen: boolean;
    data: typeof DATA;
};

declare global {
    interface Window {
        __tb: Lab;
    }
}

async function renderPreview(template: TemplateEnvelope, data: Record<string, unknown>) {
    const res = await fetch('/preview', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ template, data }) });
    const body = await res.json();
    if (!res.ok) throw new Error(`${body.code ?? res.status} ${body.path ?? ''}`.trim());
    window.__tb.previews.push({ count: body.count, key: body.key });
    return { count: body.count as number, url: (page: number, scale: number) => `/pages/${body.key}/${page}.png?scale=${scale}`, aspectRatio: body.aspect as number };
}

function App() {
    const reopen = new URLSearchParams(location.search).has('reopen');
    const saved = reopen ? (JSON.parse(localStorage.getItem('tb-saved') ?? 'null') as TemplateEnvelope | null) : null;
    const [value, setValue] = useState<TemplateEnvelope | undefined>(saved ?? undefined);
    const [pending, setPending] = useState<Proposal<BuilderOp>[]>([]);

    useEffect(() => {
        window.__tb.setPending = (p) => setPending(p);
        window.__tb.recompiled = () => (value ? compile(openTemplate(value, ctx).state, ctx).template.document : null);
        window.__tb.pending = pending;
    }, [value, pending]);

    return (
        <div data-lab-app="" style={{ padding: 16 }}>
            <TemplateBuilder
                value={value}
                onChange={(t) => {
                    window.__tb.changes += 1;
                    window.__tb.template = t;
                    localStorage.setItem('tb-saved', JSON.stringify(t));
                    setValue(t);
                }}
                fields={fields}
                lists={lists}
                kinds={kinds}
                pickImage={async () => ({ dataUrl: PNG, widthPx: 48, heightPx: 48, name: 'seal.png' })}
                renderPreview={renderPreview}
                previewData={DATA}
                pending={pending}
                onAccept={(p) => {
                    window.__tb.accepted.push(p.id);
                    setPending((all) => all.filter((x) => x.id !== p.id));
                }}
                onReject={(p) => {
                    window.__tb.rejected.push(p.id);
                    setPending((all) => all.filter((x) => x.id !== p.id));
                }}
                surfaceId="lab-quote"
            />
        </div>
    );
}

window.__tb = {
    template: null,
    changes: 0,
    previews: [],
    pending: [],
    accepted: [],
    rejected: [],
    setPending: () => {},
    recompiled: () => null,
    reopen: new URLSearchParams(location.search).has('reopen'),
    data: DATA,
};
createRoot(document.getElementById('app')!).render(<App />);
