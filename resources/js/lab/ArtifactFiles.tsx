import { Callout, Table } from '@particle-academy/react-fancy';

/**
 * Every file a run or a scoring point wrote, grouped by type, each a link the
 * lab serves read-only. Files nothing classifies are named, not hidden: a new
 * kind of artifact shows up here as a gap until CliSurfaces registers it.
 */

export type ArtifactFile = { path: string; type: string; label: string; bytes: number; url?: string };

const size = (bytes: number) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : bytes >= 1024 ? `${(bytes / 1024).toFixed(1)} KB` : `${bytes} B`);

export function ArtifactFiles({ files, unclassified, scratch, idPrefix }: { files: ArtifactFile[]; unclassified: string[]; scratch: number; idPrefix: string }) {
    return (
        <div className="space-y-2" data-testid="artifact-files" id={`${idPrefix}-files`}>
            {files.length === 0 && <p className="text-sm text-zinc-500">No files on disk.</p>}
            {files.length > 0 && (
                <Table className="overflow-x-auto text-xs">
                    <Table.Head>
                        <Table.Row>
                            <Table.Cell header>Type</Table.Cell>
                            <Table.Cell header>File</Table.Cell>
                            <Table.Cell header>Size</Table.Cell>
                        </Table.Row>
                    </Table.Head>
                    <Table.Body>
                        {files.map((f) => (
                            <Table.Row key={f.path} data-artifact={f.path} data-artifact-type={f.type}>
                                <Table.Cell className="whitespace-nowrap">{f.label}</Table.Cell>
                                <Table.Cell>
                                    {f.url ? (
                                        <a href={f.url} target="_blank" rel="noreferrer" className="font-mono text-violet-600 hover:underline">
                                            {f.path}
                                        </a>
                                    ) : (
                                        <span className="font-mono">{f.path}</span>
                                    )}
                                </Table.Cell>
                                <Table.Cell className="whitespace-nowrap font-mono">{size(f.bytes)}</Table.Cell>
                            </Table.Row>
                        ))}
                    </Table.Body>
                </Table>
            )}
            {unclassified.length > 0 && (
                <Callout color="amber" data-testid="artifact-unclassified">
                    {unclassified.length} file(s) of a kind the lab does not know yet, so not served: <span className="font-mono">{unclassified.join(', ')}</span>.
                    Register the type in CliSurfaces.
                </Callout>
            )}
            {scratch > 0 && <p className="text-xs text-zinc-500">Not listed: {scratch} file(s) of the served app&apos;s framework scratch (cache, sessions, compiled views).</p>}
        </div>
    );
}
