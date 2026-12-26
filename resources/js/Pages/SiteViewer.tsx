import { useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Badge, Button, Card } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/**
 * One saved site, framed by the lab. The frame holds the site exactly as a
 * visitor gets it (`view_url`: PageRenderer's first byte, then fancy-cms-ui),
 * with nothing of the lab inside it, so the lab's own styles cannot touch the
 * site. Links between the site's pages navigate inside the frame; the page list
 * here jumps to any of them, and the widths match the lab's captures.
 */

type Props = {
    config: {
        run_id: number;
        lane_id: number;
        test_id: number;
        name: string;
        builder: string;
        model: string | null;
        state: 'finished' | 'draft';
        revision: string | null;
        backfilled: boolean;
        saved_at: string;
        view_url: string;
        run_url: string;
        image_set: string | null;
        pages: { id: string; route: string; title: string }[];
        regions: string[];
    };
};

const WIDTHS = [
    { key: 'full', label: 'Full width', px: null },
    { key: '1280', label: '1280', px: 1280 },
    { key: '768', label: '768', px: 768 },
    { key: '375', label: '375', px: 375 },
] as const;

export default function SiteViewer({ config }: Props) {
    const [route, setRoute] = useState(config.pages[0]?.route ?? '/');
    const [width, setWidth] = useState<(typeof WIDTHS)[number]['key']>('full');
    const src = `${config.view_url}${route === '/' ? '' : route}`;
    const px = WIDTHS.find((w) => w.key === width)?.px ?? null;

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Lane" value={String(config.lane_id)} />
                    <StickyStat label="Pages" value={String(config.pages.length)} />
                    <StickyStat label="State" value={config.state === 'finished' ? 'finished' : 'last draft'} tone={config.state === 'finished' ? 'green' : 'amber'} />
                    {config.revision && <StickyStat label="Revision" value={config.revision.slice(0, 12)} />}
                </>
            }
        >
            <Head title={`Saved site: ${config.name}`} />
            <div className="mb-3 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <Link href="/sites/saved" className="text-xs text-zinc-500 hover:underline">
                        ← Saved sites
                    </Link>
                    <h1 className="mt-1 flex flex-wrap items-center gap-2 text-xl font-semibold text-zinc-900 dark:text-zinc-100">
                        {config.name}
                        <Badge color={config.state === 'finished' ? 'green' : 'amber'} variant="soft">
                            {config.state === 'finished' ? 'finished page' : 'last draft, never finished'}
                        </Badge>
                        {config.backfilled && <Badge color="zinc" variant="outline">backfilled</Badge>}
                    </h1>
                    <PageIntro className="mb-1 mt-1" />
                    <div className="text-xs text-zinc-500">
                        Built by {config.builder === 'model' ? config.model : `the ${config.builder}`} ·{' '}
                        <Link href={config.run_url} className="text-violet-600 hover:underline" data-action="back-to-run">
                            run #{config.run_id}, lane {config.lane_id}
                        </Link>{' '}
                        · saved {config.saved_at}
                        {config.regions.length > 0 && ` · ${config.regions.join(', ')}`}
                    </div>
                </div>
                <a href={src} target="_blank" rel="noopener" className="text-sm text-violet-600 hover:underline" data-action="open-site-window">
                    Open in its own window →
                </a>
            </div>

            <Card className="mb-3">
                <div className="flex flex-wrap items-center gap-2 p-3">
                    <span className="text-xs uppercase tracking-wide text-zinc-500">Pages</span>
                    {config.pages.map((page) => (
                        <Button key={page.route} size="xs" variant="ghost" active={route === page.route} onClick={() => setRoute(page.route)} data-action="site-page" data-route={page.route} id={`site-page-${page.id}`}>
                            {page.title} <span className="font-mono text-[10px] text-zinc-400">{page.route}</span>
                        </Button>
                    ))}
                    <span className="ml-auto text-xs uppercase tracking-wide text-zinc-500">Width</span>
                    {WIDTHS.map((w) => (
                        <Button key={w.key} size="xs" variant="ghost" active={width === w.key} onClick={() => setWidth(w.key)} data-action="site-width" data-width={w.key} id={`site-width-${w.key}`}>
                            {w.label}
                        </Button>
                    ))}
                </div>
            </Card>

            <div className="overflow-x-auto rounded border border-zinc-200 bg-zinc-100 dark:border-zinc-800 dark:bg-zinc-900">
                <iframe
                    key={src}
                    src={src}
                    title={`${config.name}, as a visitor sees it`}
                    className="mx-auto block h-[80vh] border-0 bg-white"
                    style={{ width: px === null ? '100%' : `${px}px` }}
                    data-testid="saved-site-frame"
                    data-lane-id={config.lane_id}
                />
            </div>
        </LabChrome>
    );
}
