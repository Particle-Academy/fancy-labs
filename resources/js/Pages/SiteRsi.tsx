import { Head, Link } from '@inertiajs/react';
import { useFancyMutation, useFancyQuery } from '@particle-academy/fancy-query';
import { getJson, postJson, refusalOf } from '@/lab/http';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { rsiTerminal, SiteRsiLedger, type SiteRsiSession } from '@/lab/SiteRsiLedger';
import { PageIntro } from '@/components/PageIntro';

export default function SiteRsi({ session: initial }: { session: SiteRsiSession }) {
    const key = ['sites', 'rsi', initial.id] as const;
    const query = useFancyQuery(key, async () => {
        const answer = await getJson<{ session: SiteRsiSession }>(`/lab/sites/rsi/${initial.id}`);
        if (!answer.ok) throw new Error(refusalOf(answer, 'This session could not be read.'));
        return answer.json.session;
    }, {
        initialData: initial, staleTime: 5000, refetchIntervalInBackground: false,
        refetchInterval: ({ state }) => rsiTerminal(state.data?.state ?? initial.state) ? false
            : ['active', 'proposing'].includes(state.data?.state ?? initial.state) ? 10000 : 30000,
    });
    const stop = useFancyMutation({
        mutationFn: async () => {
            const answer = await postJson(`/lab/sites/rsi/${initial.id}/stop`);
            if (!answer.ok) throw new Error(refusalOf(answer, 'The session could not be stopped.'));
        }, invalidates: [key],
    });
    const session = query.data ?? initial;
    return <>
        <Head title="flabs — website improvement passes" />
        <LabChrome stats={<><StickyStat label="passes" value={String(session.passes.length)} />
            <Link href="/sites" className="text-xs text-violet-600">All website tests</Link></>}>
            <PageIntro />
            <SiteRsiLedger session={session} onRefresh={() => void query.refetch()} onStop={() => stop.mutate()}
                stopping={stop.isPending} error={stop.error?.message ?? query.error?.message ?? null} />
        </LabChrome>
    </>;
}
