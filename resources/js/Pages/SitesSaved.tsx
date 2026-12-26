import { Head, Link } from '@inertiajs/react';
import { Badge, Callout, Card, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/**
 * Every site a website lane left, saved as fancy-cms configuration
 * (App\Lab\Sites\SiteConfigs): the finished page, or the last draft of a build
 * that never finished. Each opens in the site viewer, rendered as a visitor
 * sees it. `lab:site-config-backfill` recovered the ones that ran before lanes
 * saved their own; they are marked.
 */

export type SavedSite = {
    id: number;
    run_id: number;
    lane_id: number;
    test_id: number;
    test_title: string | null;
    builder: string;
    model: string | null;
    state: 'finished' | 'draft';
    revision: string | null;
    page_count: number;
    backfilled: boolean;
    saved_at: string;
    url: string;
    view_url: string;
    run_url: string;
};

export default function SitesSaved({ sites }: { sites: SavedSite[] }) {
    const finished = sites.filter((s) => s.state === 'finished').length;

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Saved sites" value={String(sites.length)} />
                    <StickyStat label="Finished" value={String(finished)} tone="green" />
                    <StickyStat label="Last drafts" value={String(sites.length - finished)} tone={sites.length - finished > 0 ? 'amber' : 'zinc'} />
                    <StickyStat label="Backfilled" value={String(sites.filter((s) => s.backfilled).length)} />
                </>
            }
        >
            <Head title="Saved sites" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Saved sites</h1>
            <PageIntro />
            <p className="mb-4 text-sm text-zinc-500">
                The site each website lane built, kept as its fancy-cms configuration: every page, its styles, and the images and fonts it renders
                with. Open one to see it as a visitor would. Deleting a run deletes its saved site.
            </p>

            {sites.length === 0 ? (
                <Callout color="zinc">No website lane has saved a site yet.</Callout>
            ) : (
                <Card>
                    <Table className="overflow-x-auto" data-testid="saved-sites">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Lane</Table.Cell>
                                <Table.Cell header>Test</Table.Cell>
                                <Table.Cell header>Builder</Table.Cell>
                                <Table.Cell header>State</Table.Cell>
                                <Table.Cell header>Pages</Table.Cell>
                                <Table.Cell header>Saved</Table.Cell>
                                <Table.Cell header>Run</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {sites.map((site) => (
                                <Table.Row key={site.id} data-lane-id={site.lane_id} data-state={site.state}>
                                    <Table.Cell>
                                        <Link href={site.url} className="font-medium text-violet-600 hover:underline" data-action="open-saved-site" id={`saved-site-${site.lane_id}`}>
                                            Lane {site.lane_id}
                                        </Link>
                                    </Table.Cell>
                                    <Table.Cell>{site.test_title ?? `Test #${site.test_id}`}</Table.Cell>
                                    <Table.Cell className="text-xs">{site.builder === 'model' ? site.model : site.builder}</Table.Cell>
                                    <Table.Cell>
                                        <Badge color={site.state === 'finished' ? 'green' : 'amber'} variant="soft">
                                            {site.state === 'finished' ? 'finished' : 'last draft'}
                                        </Badge>
                                        {site.backfilled && (
                                            <Badge color="zinc" variant="outline" className="ml-1" title="Recovered from the lane's stored page by lab:site-config-backfill">
                                                backfilled
                                            </Badge>
                                        )}
                                    </Table.Cell>
                                    <Table.Cell>{site.page_count}</Table.Cell>
                                    <Table.Cell className="whitespace-nowrap text-xs text-zinc-500">{site.saved_at}</Table.Cell>
                                    <Table.Cell>
                                        <Link href={site.run_url} className="text-xs text-violet-600 hover:underline">
                                            Run #{site.run_id}
                                        </Link>
                                    </Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </Card>
            )}
        </LabChrome>
    );
}
