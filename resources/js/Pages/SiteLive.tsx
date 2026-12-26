import { Head, Link } from '@inertiajs/react';
import { LabChrome } from '@/lab/LabChrome';
import { SiteLiveEditor } from '@/lab/SiteLiveEditor';
import type { SiteLiveSnapshot } from '@/lab/siteLive';
import { PageIntro } from '@/components/PageIntro';

export default function SiteLive({ laneId, initial, socketUrl }: { laneId: number; initial: SiteLiveSnapshot; socketUrl: string | null }) {
    return <>
        <Head title={`Website lane #${laneId}`} />
        <LabChrome>
            <Link href={`/runs/${initial.lane.run_id}?lane=${laneId}`} className="text-sm text-zinc-500 hover:underline">← Back to the run</Link>
            <h1 className="my-3 text-2xl font-semibold">Build together · lane #{laneId}</h1>
            <PageIntro />
            <SiteLiveEditor key={laneId} laneId={laneId} initial={initial} socketUrl={socketUrl} />
        </LabChrome>
    </>;
}
