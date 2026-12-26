/**
 * The kit site host's island catalogue: every `kit:*` node type a page may use,
 * mapped to a published kit component, with JSON props only.
 *
 * A fancy-cms island node (`island: true`) renders through this registry, in
 * the same `[data-cms]` element the PHP renderer gives it. The registry is the
 * HOST's, deliberately: charlotte composes pages out of these types and never
 * installs or imports anything. Phase 2 moves the catalogue's schema into
 * fancy-cms (`cms_describe`); until then this file is the catalogue.
 *
 * Rules every adapter keeps:
 * - JSON in: arrays of objects and primitives, never React children;
 * - controlled state where the kit component offers it;
 * - a stable handle on the interactive root (`data-kit-island`).
 */
import { useMemo, useState, type ReactNode } from 'react';
import { defaultRegistry, type ElementRegistry, type ElementContext } from '@particle-academy/fancy-cms-ui/react';
import {
    Accordion,
    Button,
    Calendar,
    Carousel,
    CodeBlock,
    Command,
    MediaViewer,
    QrCode,
    Table,
    Tabs,
} from '@particle-academy/react-fancy';
import { EChart, registerAll } from '@particle-academy/fancy-echarts';
import { KitForm, type FormSpec } from './KitForm';
import { Island } from './Island';
import { KitMap } from './KitMap';
import { KitComments, KitReaction, type CommentItem } from './KitReactions';

// fancy-echarts' documented setup: registration is per bundle entry. The
// starter kit mounts with `appRoot: false`, which skips FancyAppRoot's own
// registerAll(), so a host that renders charts must call it (finding K12).
// Called the first time a Chart island renders, never at module load:
// coverage counts a package as loaded when one of its functions RUNS, and a
// call at import time credited fancy-echarts on every page of every site.
let chartsRegistered = false;
function ensureCharts(): void {
    if (!chartsRegistered) {
        registerAll();
        chartsRegistered = true;
    }
}

type Json = string | number | boolean | null | Json[] | { [key: string]: Json };
type Props = Record<string, Json>;

const list = <T,>(value: unknown): T[] => (Array.isArray(value) ? (value as T[]) : []);
const str = (value: unknown, fallback = ''): string => (typeof value === 'string' ? value : value == null ? fallback : String(value));

function props(ctx: ElementContext): Props {
    const out: Props = {};
    for (const [key, value] of Object.entries(ctx.node.props ?? {})) out[key] = ctx.resolve(value as never) as Json;
    return out;
}

function KitTabs({ p }: { p: Props }) {
    const tabs = list<{ value: string; label: string; body?: string[] }>(p.tabs);
    const [active, setActive] = useState(str(p.defaultTab, tabs[0]?.value ?? ''));
    return (
        <Tabs activeTab={active} onTabChange={setActive} variant="pills">
            <Tabs.List>
                {tabs.map((t) => (
                    <Tabs.Tab key={t.value} value={t.value}>{t.label}</Tabs.Tab>
                ))}
            </Tabs.List>
            <Tabs.Panels>
                {tabs.map((t) => (
                    <Tabs.Panel key={t.value} value={t.value}>
                        {list<string>(t.body).map((line, i) => <p key={i}>{line}</p>)}
                    </Tabs.Panel>
                ))}
            </Tabs.Panels>
        </Tabs>
    );
}

function KitAccordion({ p }: { p: Props }) {
    const items = list<{ value: string; question: string; answer: string }>(p.items);
    return (
        <Accordion type="single">
            {items.map((item) => (
                <Accordion.Item key={item.value} value={item.value}>
                    <Accordion.Trigger>{item.question}</Accordion.Trigger>
                    <Accordion.Content><p>{item.answer}</p></Accordion.Content>
                </Accordion.Item>
            ))}
        </Accordion>
    );
}

function KitTable({ p }: { p: Props }) {
    const columns = list<{ key: string; label: string }>(p.columns);
    const rows = list<Record<string, Json>>(p.rows);
    return (
        <Table aria-label={str(p.caption)}>
            <Table.Head>
                <Table.Row>
                    {columns.map((c) => <Table.Column key={c.key} label={c.label} />)}
                </Table.Row>
            </Table.Head>
            <Table.Body>
                {rows.map((row, i) => (
                    <Table.Row key={i}>
                        {columns.map((c, j) => <Table.Cell key={c.key} header={j === 0}>{str(row[c.key])}</Table.Cell>)}
                    </Table.Row>
                ))}
            </Table.Body>
        </Table>
    );
}

function KitCarousel({ p }: { p: Props }) {
    const slides = list<{ name: string; title?: string; text?: string; image?: string; alt?: string }>(p.slides);
    const [index, setIndex] = useState(0);
    return (
        <Carousel activeIndex={index} onIndexChange={setIndex} loop>
            <Carousel.Panels>
                {slides.map((s) => (
                    <Carousel.Slide key={s.name} name={s.name}>
                        {s.image ? <img src={s.image} alt={str(s.alt)} width={640} height={400} style={{ maxWidth: '100%', height: 'auto' }} /> : null}
                        {s.title ? <p><strong>{s.title}</strong></p> : null}
                        {s.text ? <p>{s.text}</p> : null}
                    </Carousel.Slide>
                ))}
            </Carousel.Panels>
            <Carousel.Controls />
        </Carousel>
    );
}

function KitChart({ p }: { p: Props }) {
    ensureCharts();
    const type = str(p.chartType, 'bar');
    const labels = list<string>(p.labels);
    const series = list<{ name: string; data: number[] }>(p.series);
    const option = useMemo(
        () =>
            type === 'pie'
                ? { tooltip: {}, series: [{ type: 'pie', name: series[0]?.name, data: labels.map((l, i) => ({ name: l, value: series[0]?.data[i] ?? 0 })) }] }
                : {
                      tooltip: {},
                      legend: series.length > 1 ? {} : undefined,
                      xAxis: { type: 'category', data: labels },
                      yAxis: { type: 'value' },
                      series: series.map((s) => ({ type, name: s.name, data: s.data })),
                  },
        [type, labels, series],
    );
    return (
        <figure>
            <EChart option={option as never} style={{ width: '100%', height: 280 }} role="img" aria-label={str(p.label)} />
            <figcaption>{str(p.caption)}</figcaption>
        </figure>
    );
}

function KitCalendar({ p }: { p: Props }) {
    const events = list<{ date: string; title: string }>(p.events);
    const first = events[0]?.date ? new Date(`${events[0].date}T12:00:00`) : null;
    const [day, setDay] = useState<Date | null>(first);
    const key = day ? `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}` : '';
    return (
        <div>
            <Calendar value={day} onChange={(v) => setDay(v instanceof Date ? v : null)} visibleMonth={first ?? undefined} />
            <ul aria-live="polite">
                {events.filter((e) => e.date === key).map((e, i) => <li key={i}>{e.title}</li>)}
            </ul>
        </div>
    );
}

function KitCommandPalette({ p }: { p: Props }) {
    const items = list<{ label: string; href: string }>(p.items);
    const [open, setOpen] = useState(false);
    return (
        <>
            <Button onClick={() => setOpen(true)}>{str(p.label, 'Search')}</Button>
            <Command open={open} onClose={() => setOpen(false)}>
                <Command.Input placeholder={str(p.placeholder, 'Search pages')} />
                <Command.List>
                    {items.map((item) => (
                        <Command.Item key={item.href} value={item.label} onSelect={() => window.location.assign(item.href)}>
                            {item.label}
                        </Command.Item>
                    ))}
                </Command.List>
            </Command>
        </>
    );
}

function KitGallery({ p }: { p: Props }) {
    const items = list<{ src: string; alt: string }>(p.items);
    return (
        <div style={{ display: 'grid', gap: 12, gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))' }}>
            {/* An explicit height: react-fancy's image viewer is a pan/zoom canvas
                with no intrinsic size, and collapses to 0 px in an auto-height grid
                (recorded as a react-fancy finding: no plain gallery primitive). */}
            {items.map((item) => <MediaViewer key={item.src} src={item.src} alt={item.alt} kind="image" style={{ height: 220, width: '100%' }} />)}
        </div>
    );
}

const kit = (type: string, render: (p: Props, ctx: ElementContext) => ReactNode) => (ctx: ElementContext) => (
    <Island type={type}>{render(props(ctx), ctx)}</Island>
);

export const KIT_ISLANDS = [
    'kit:Tabs', 'kit:Accordion', 'kit:Table', 'kit:Carousel', 'kit:Chart', 'kit:Map', 'kit:Calendar',
    'kit:CommandPalette', 'kit:Gallery', 'kit:Video', 'kit:Code', 'kit:QR', 'kit:Form',
    'kit:Reactions', 'kit:Comments',
] as const;

const mode = (value: unknown) => (value === 'single' ? 'single' : 'multi');
const counts = (value: unknown): Record<string, number> => (value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, number>) : {});

export const kitRegistry: ElementRegistry = {
    ...defaultRegistry,
    'kit:Tabs': kit('kit:Tabs', (p) => <KitTabs p={p} />),
    'kit:Accordion': kit('kit:Accordion', (p) => <KitAccordion p={p} />),
    'kit:Table': kit('kit:Table', (p) => <KitTable p={p} />),
    'kit:Carousel': kit('kit:Carousel', (p) => <KitCarousel p={p} />),
    'kit:Chart': kit('kit:Chart', (p) => <KitChart p={p} />),
    'kit:Map': kit('kit:Map', (p) => <KitMap p={p as never} />),
    'kit:Calendar': kit('kit:Calendar', (p) => <KitCalendar p={p} />),
    'kit:CommandPalette': kit('kit:CommandPalette', (p) => <KitCommandPalette p={p} />),
    'kit:Gallery': kit('kit:Gallery', (p) => <KitGallery p={p} />),
    'kit:Video': kit('kit:Video', (p) => <MediaViewer src={str(p.src)} kind="video" videoProps={{ controls: true, preload: 'metadata', poster: str(p.poster) || undefined }} />),
    'kit:Code': kit('kit:Code', (p) => <CodeBlock code={str(p.code)} language={str(p.language, 'bash') as never} title={str(p.title) || undefined} copyable />),
    'kit:QR': kit('kit:QR', (p) => <QrCode value={str(p.value)} label={str(p.label)} size={Number(p.size ?? 160)} />),
    'kit:Reactions': kit('kit:Reactions', (p) => <KitReaction id={str(p.content)} title={str(p.title, 'this post')} mode={mode(p.mode)} counts={counts(p.counts)} />),
    'kit:Comments': kit('kit:Comments', (p) => (
        <KitComments mode={mode(p.mode)} items={list<CommentItem>(p.items).map((c) => ({ ...c, counts: counts(c.counts) }))} />
    )),
    'kit:Form': kit('kit:Form', (p, ctx) => {
        const forms = (ctx.data?.forms ?? {}) as Record<string, FormSpec>;
        const spec = forms[str(p.form)];
        return spec ? <KitForm name={str(p.form)} spec={spec} submitLabel={str(p.submitLabel, 'Submit')} data={ctx.data ?? {}} /> : null;
    }),
};
