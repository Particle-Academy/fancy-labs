import { FileViewer } from '@particle-academy/fancy-code';
import { Badge, Button, Callout, PdfViewer, Tabs, TreeNav } from '@particle-academy/react-fancy';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { mainPart, partTree, type Part } from './artifactParts';
import { getJson, getText, refusalOf } from './http';

/**
 * The file an agent wrote, opened three ways with the kit's own viewers.
 *
 *  - **Rendered**: the PDF LibreOffice makes of it -- exactly what the rubric
 *    reviewer is shown, in react-fancy's `PdfViewer`.
 *  - **Read back**: what OUR reader recovered, in fancy-sheets / fancy-slides
 *    (passed in, so the lane panel keeps owning that view).
 *  - **Package**: every part inside the file, in `TreeNav` + fancy-code's
 *    `FileViewer` -- the XML a writer actually produced, and its media.
 *
 * Everything shown here was written by a model, so the server decides what a
 * part may be shown as (text, a raster image, or a download only) and serves it
 * inert; this component never asks for more than it was told it may show.
 */

type Props = {
    /** `/lab/docs/artifact/{run}/{name}` -- the document's own URL. */
    url: string;
    filename: string;
    /** Prefix for stable element ids, e.g. the lane id. */
    idPrefix: string;
    /** The read-back preview, rendered by the caller. */
    readBack?: ReactNode;
};

type View = 'rendered' | 'read-back' | 'package';

const kb = (bytes: number) => (bytes < 1024 ? `${bytes} B` : `${(bytes / 1024).toFixed(1)} KB`);

function PackageView({ url, idPrefix }: { url: string; idPrefix: string }) {
    const [parts, setParts] = useState<Part[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [selected, setSelected] = useState<string | null>(null);
    const [text, setText] = useState<{ name: string; value: string } | { name: string; error: string } | null>(null);

    useEffect(() => {
        let live = true;
        getJson<{ parts: Part[] }>(`${url}/parts`).then((answer) => {
            if (!live) return;
            if (answer.ok) {
                setParts(answer.json.parts);
                // Open on the part that says what the document IS.
                setSelected(mainPart(answer.json.parts));
            } else {
                setError(refusalOf(answer, 'The parts of this file could not be listed.'));
            }
        });

        return () => {
            live = false;
        };
    }, [url]);

    const part = parts?.find((p) => p.name === selected) ?? null;
    const partUrl = part ? `${url}/part?path=${encodeURIComponent(part.name)}` : null;

    useEffect(() => {
        if (!part || part.view !== 'text' || !partUrl) return;
        let live = true;
        getText(partUrl).then((answer) => {
            if (live) setText(answer.ok ? { name: part.name, value: answer.text } : { name: part.name, error: answer.error ?? 'This part could not be read.' });
        });

        return () => {
            live = false;
        };
    }, [part, partUrl]);

    const tree = useMemo(() => (parts ? partTree(parts) : []), [parts]);

    if (error) return <Callout color="red">{error}</Callout>;
    if (!parts) return <p className="text-sm text-zinc-500">Reading the package...</p>;

    return (
        <div className="grid h-[32rem] grid-cols-[16rem_1fr] overflow-hidden rounded border" data-testid="artifact-package">
            <div className="overflow-auto border-r p-1">
                <TreeNav
                    nodes={tree}
                    selectedId={selected ?? undefined}
                    defaultExpandAll
                    onSelect={(id, node) => node.type === 'file' && setSelected(id)}
                />
            </div>
            <div className="flex min-w-0 flex-col" data-part={part?.name ?? ''} id={`${idPrefix}-part`}>
                {part && (
                    <div className="flex items-center gap-2 border-b px-3 py-1.5 text-xs text-zinc-500">
                        <span className="truncate font-mono">{part.name}</span>
                        <span>{kb(part.size)}</span>
                    </div>
                )}
                <div className="min-h-0 flex-1 overflow-auto">
                    {part?.view === 'text' &&
                        (text === null || text.name !== part.name ? (
                            <p className="p-3 text-sm text-zinc-500">Loading...</p>
                        ) : 'error' in text ? (
                            <Callout color="red">{text.error}</Callout>
                        ) : (
                            <FileViewer filename={part.name.split('/').pop() ?? part.name} value={text.value} wordWrap maxHeight={440} />
                        ))}
                    {part?.view === 'image' && partUrl && <FileViewer filename={part.name} src={partUrl} style={{ height: 440 }} />}
                    {part?.view === 'download' && partUrl && (
                        <div className="space-y-2 p-4 text-sm">
                            {/* SVG, EMF, fonts, binaries: not shown inline, because the
                                only safe way to show what cannot be inspected is not to. */}
                            <p>This part is not shown in the browser.</p>
                            <Button href={partUrl} size="sm" variant="ghost" id={`${idPrefix}-download-part`}>
                                Download {part.name.split('/').pop()}
                            </Button>
                        </div>
                    )}
                    {part?.view === 'too-large' && <p className="p-4 text-sm">This part is {kb(part.size)} uncompressed, more than the viewer opens.</p>}
                </div>
            </div>
        </div>
    );
}

export function ArtifactViewer({ url, filename, idPrefix, readBack }: Props) {
    // Opens on OUR viewers. The LibreOffice render is the reviewer's-eye view,
    // asked for by clicking it, never started just by opening a lane.
    const [view, setView] = useState<View>(readBack !== undefined ? 'read-back' : 'package');

    return (
        <div className="space-y-2" data-testid="artifact-viewer" id={`${idPrefix}-artifact-viewer`}>
            <div className="flex items-center gap-2">
                <Badge variant="soft">{filename}</Badge>
                <Button href={url} size="sm" variant="ghost" data-action="download-artifact" id={`${idPrefix}-download-artifact`}>
                    Download
                </Button>
            </div>
            <Tabs activeTab={view} onTabChange={(tab) => setView(tab as View)} variant="underline">
                <Tabs.List>
                    {readBack !== undefined && (
                        <Tabs.Tab value="read-back" id={`${idPrefix}-tab-read-back`}>
                            Read back
                        </Tabs.Tab>
                    )}
                    <Tabs.Tab value="package" id={`${idPrefix}-tab-package`}>
                        Package
                    </Tabs.Tab>
                    <Tabs.Tab value="rendered" id={`${idPrefix}-tab-rendered`}>
                        Reviewer&rsquo;s render (LibreOffice)
                    </Tabs.Tab>
                </Tabs.List>
                <Tabs.Panels className="pt-3">
                    <Tabs.Panel value="rendered">
                        {/* Mounted only while open: the first view renders the file
                            through LibreOffice, which takes a few seconds. */}
                        {view === 'rendered' && (
                            <div className="space-y-1">
                                <p className="text-xs text-zinc-500">What the reviewer sees: the file rendered by LibreOffice. Brand fonts not installed here appear as substitutes.</p>
                                <PdfViewer src={`${url}/rendered`} title={`${filename} rendered`} style={{ height: 560 }} frame />
                            </div>
                        )}
                    </Tabs.Panel>
                    {readBack !== undefined && <Tabs.Panel value="read-back">{readBack}</Tabs.Panel>}
                    <Tabs.Panel value="package">{view === 'package' && <PackageView url={url} idPrefix={idPrefix} />}</Tabs.Panel>
                </Tabs.Panels>
            </Tabs>
        </div>
    );
}
