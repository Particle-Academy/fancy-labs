// The `cli` benchmark's scratch app: a Vite + React project that got its
// components from `fancy-cli add` and nowhere else. Every import below points
// at a file the CANDIDATE CLI vendored into this project; if any one is
// missing, misplaced or broken, `vite build` fails and the build step fails.
//
// The driver (lanes/cli/driver.mjs) copies this file in only AFTER the adds,
// so nothing here can stand in for something the CLI did not write. Each
// component is rendered once, so none of them is tree-shaken out of the bundle
// the build step reads back.
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { SkipLink } from './components/fancy/skip-link';
import { Select } from './components/fancy/select';
import { Button } from './components/fancy/button';
import { ChannelGuide } from './components/fancy/channel-guide';
import { uiEffectRunnableKind } from './components/fancy/flow-nodes/ui-effect/js/kind';

const channels = [
    { id: 'lab-one', name: 'Lab One', kind: 'playlist' as const, tracks: [] },
];

function App() {
    return (
        <main data-lab-cli-app="" data-lab-node-kind={typeof uiEffectRunnableKind}>
            <SkipLink href="#content" />
            <Select data-lab-select="" options={[{ value: 'a', label: 'A' }]} value="a" onChange={() => undefined} />
            <Button data-lab-button="">Vendored</Button>
            <ChannelGuide data-lab-channel-guide="" channels={channels as never} />
        </main>
    );
}

createRoot(document.getElementById('app')!).render(
    <StrictMode>
        <App />
    </StrictMode>,
);
