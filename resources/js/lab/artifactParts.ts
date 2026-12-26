/**
 * The parts of an Office package, as the artifact viewer lists them.
 *
 * Pure, so the shape of the tree is tested without a browser. The server
 * decides each part's `view`; nothing here widens it.
 */

export type PartView = 'text' | 'image' | 'download' | 'too-large';

export type Part = { name: string; size: number; view: PartView };

/** The node shape react-fancy's TreeNav takes, restated so this stays pure. */
export type PartNode = { id: string; label: string; type: 'file' | 'folder'; ext?: string; children?: PartNode[] };

/** Part names -> a folder tree, folders first, each level sorted by name. */
export function partTree(parts: Part[]): PartNode[] {
    type Folder = { children: Map<string, Folder>; files: PartNode[] };
    const root: Folder = { children: new Map(), files: [] };

    for (const part of parts) {
        const segments = part.name.split('/').filter((s) => s !== '');
        if (segments.length === 0) continue;
        let folder = root;
        for (const segment of segments.slice(0, -1)) {
            if (!folder.children.has(segment)) folder.children.set(segment, { children: new Map(), files: [] });
            folder = folder.children.get(segment)!;
        }
        const label = segments[segments.length - 1];
        const ext = label.includes('.') ? label.split('.').pop() : undefined;
        folder.files.push({ id: part.name, label, type: 'file', ...(ext ? { ext } : {}) });
    }

    const toNodes = (folder: Folder, path: string): PartNode[] => [
        ...[...folder.children.entries()]
            .sort(([a], [b]) => a.localeCompare(b))
            .map(([name, child]) => ({ id: `dir:${path}${name}`, label: name, type: 'folder' as const, children: toNodes(child, `${path}${name}/`) })),
        ...folder.files.sort((a, b) => a.label.localeCompare(b.label)),
    ];

    return toNodes(root, '');
}

/** The part that says what the document IS, to open on. */
export function mainPart(parts: Part[]): string | null {
    const main = parts.find((p) => ['xl/workbook.xml', 'ppt/presentation.xml', 'word/document.xml'].includes(p.name));

    return main?.name ?? parts[0]?.name ?? null;
}
