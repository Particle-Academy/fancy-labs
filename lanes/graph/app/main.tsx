// The `graph` benchmark's browser app: what a consumer builds with
// @particle-academy/fancy-graph, its 2D view from the package root and its 3D
// view from the ./three entry on fancy-3d-three, wired as the package's README
// wires them: a built-in preset, a theme, controlled selection and focus.
//
// The driver (lanes/graph/driver.mjs) drives it through the view's own handle
// and its data-fancy-graph* handles. `window.__lab` mounts a view and exposes
// the handle; it never reaches past the public API.
import { createRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { GRAPH_PRESETS_2D, GraphView, type GraphData, type GraphViewHandle } from '@particle-academy/fancy-graph';
import { GRAPH_PRESETS_3D, GraphView3D, prepareCosmos, type GraphScene3DHandle, type CosmosLenses } from '@particle-academy/fancy-graph/three';
import data from './data.json';

type Options = { theme: 'light' | 'dark'; neighborhood?: boolean; focused?: string | null; selected?: string | null; search?: string; cosmos?: CosmosLenses };
type Handle = GraphViewHandle | GraphScene3DHandle;

const lab = {
    data: data as GraphData,
    selections: [] as { id: string | null; source: string }[],
    handle: null as Handle | null,
    presets: () => ({ '2d': Object.keys(GRAPH_PRESETS_2D), '3d': Object.keys(GRAPH_PRESETS_3D) }),
    prepared: () => prepareCosmos(data as GraphData),
    mount: (_kind: '2d' | '3d', _preset: string, _options: Options): Promise<void> => Promise.resolve(),
    frames: (n: number) => new Promise<void>((resolve) => {
        const step = () => (n-- <= 0 ? resolve() : requestAnimationFrame(step));
        requestAnimationFrame(step);
    }),
};
(window as unknown as { __lab: typeof lab }).__lab = lab;

const root = createRoot(document.getElementById('app')!);

function View({ kind, preset, options, handleRef }: { kind: '2d' | '3d'; preset: string; options: Options; handleRef: React.RefObject<Handle | null> }) {
    const [selected, setSelected] = useState<string | null>(options.selected ?? null);
    const [focused, setFocused] = useState<string | null>(options.focused ?? null);
    const common = {
        data: lab.data,
        theme: options.theme,
        selected,
        onSelectedChange: (id: string | null, meta: { source: string }) => {
            lab.selections.push({ id, source: meta.source });
            setSelected(id);
        },
        focused,
        onFocusedChange: (id: string | null) => setFocused(id),
        neighborhood: !!options.neighborhood,
        search: options.search,
        reducedMotion: true,
        style: { width: '100%', height: '100%' },
        'aria-label': `graph ${kind} ${preset}`,
    };
    return kind === '2d' ? (
        <GraphView ref={handleRef as React.RefObject<GraphViewHandle>} preset={preset as keyof typeof GRAPH_PRESETS_2D} {...common} />
    ) : (
        <GraphView3D ref={handleRef as React.RefObject<GraphScene3DHandle>} preset={preset as keyof typeof GRAPH_PRESETS_3D} cosmos={options.cosmos} flyOnSelect={false} {...common} />
    );
}

lab.mount = async (kind, preset, options) => {
    const ref = createRef<Handle>();
    lab.selections = [];
    root.render(<View key={`${kind}:${preset}:${JSON.stringify(options)}`} kind={kind} preset={preset} options={options} handleRef={ref} />);
    await lab.frames(kind === '3d' ? 40 : 15);
    lab.handle = ref.current;
};

document.title = 'graph lab ready';
