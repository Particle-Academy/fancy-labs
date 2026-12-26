import { Head, Link } from '@inertiajs/react';
import { Badge, Card, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/**
 * Every lab:*, judging:* and council:* command and the page that shows what it
 * did, straight from App\Lab\Records\CliSurfaces -- the same registry the drift
 * test checks. A command with nothing to show says why.
 */

type Command = { command: string; pages?: string[]; shows?: string; none?: string };
type Artifacts = { where: string; root: string; page: string; types: { type: string; label: string; globs: string[] }[] };

/** A route pattern is a link only when it has no placeholder; otherwise it is named. */
function PageRef({ uri }: { uri: string }) {
    const path = `/${uri}`;

    return uri.includes('{') ? (
        <span className="font-mono text-zinc-600 dark:text-zinc-400">{path}</span>
    ) : (
        <Link href={path} className="font-mono text-violet-600 hover:underline" data-action="open-surface">
            {path}
        </Link>
    );
}

export default function RecordsIndex({ commands, artifacts }: { commands: Command[]; artifacts: Artifacts[] }) {
    const withPage = commands.filter((c) => c.pages);

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Commands" value={String(commands.length)} />
                    <StickyStat label="With a page" value={`${withPage.length} of ${commands.length}`} tone="green" />
                    <StickyStat label="Nothing to show" value={String(commands.length - withPage.length)} />
                </>
            }
        >
            <Head title="Records" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">What the CLI did, and where to read it</h1>
            <PageIntro />
            <p className="mb-4 text-sm text-zinc-500">
                Every <code>lab:*</code>, <code>judging:*</code> command, and the page that shows its effect. Retired council CLIs are labelled as historical maintenance only. A test fails when a new command
                or a new kind of run artifact has no entry here.
            </p>

            <Card data-testid="records-commands">
                <div className="p-4">
                    <Table className="overflow-x-auto text-xs">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Command</Table.Cell>
                                <Table.Cell header>Pages</Table.Cell>
                                <Table.Cell header>What the page shows</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {commands.map((c) => (
                                <Table.Row key={c.command} data-command={c.command}>
                                    <Table.Cell className="whitespace-nowrap font-mono">{c.command}</Table.Cell>
                                    <Table.Cell>
                                        {c.pages ? (
                                            <div className="flex flex-col gap-0.5">
                                                {c.pages.map((p) => (
                                                    <PageRef key={p} uri={p} />
                                                ))}
                                            </div>
                                        ) : (
                                            <Badge color="zinc" variant="soft" size="sm">
                                                nothing to show
                                            </Badge>
                                        )}
                                    </Table.Cell>
                                    <Table.Cell className="text-zinc-600 dark:text-zinc-400">{c.shows ?? c.none}</Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </div>
            </Card>

            <h2 className="mb-2 mt-6 font-semibold text-zinc-900 dark:text-zinc-100">Run artifacts</h2>
            <div className="grid gap-4 lg:grid-cols-3">
                {artifacts.map((a) => (
                    <Card key={a.where} data-testid={`records-artifacts-${a.where}`}>
                        <div className="space-y-2 p-4">
                            <div className="font-semibold">{a.where}</div>
                            <div className="font-mono text-[11px] text-zinc-500">{a.root}</div>
                            <div className="text-xs">
                                Shown on <PageRef uri={a.page} />
                            </div>
                            <ul className="space-y-1 text-xs">
                                {a.types.map((t) => (
                                    <li key={t.type}>
                                        <span className="font-medium">{t.label}</span>{' '}
                                        <span className="font-mono text-zinc-500">{t.globs.join(', ')}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </Card>
                ))}
            </div>
        </LabChrome>
    );
}
