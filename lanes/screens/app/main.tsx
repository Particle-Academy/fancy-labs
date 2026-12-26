import React, { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { create } from 'zustand';
import { Screen, ScreenSwitcher, useScreenSystem, useScreens, useRegisterStore,
    registerSchemaComponents, renderSchema, toDocTree, fromDocTree, addressableIds } from '@particle-academy/fancy-screens';

const alpha = create(() => ({ name: 'Ada' }));
const beta = create(() => ({ name: 'Bob' }));
const selections = [];
const closes = [];
let renders = 0;
const schema = { id: 'card', type: 'Box', children: [{ id: 'title', type: 'Text', children: ['Welcome'] }, ' visitor'] };
const screenSchema = { ...schema, props: { 'data-schema-prop': 'kept', title: 'schema hint' } };
const doc = toDocTree(schema);
registerSchemaComponents({ Box: ({ children, ...props }) => <article {...props}>{children}</article>, Text: ({ children }) => <span>{children}</span> });

function StoreBody({ id, store }) {
    useRegisterStore('user', store);
    const name = store((state) => state.name);
    return <Screen.Body><input aria-label={`${id} name`} value={name} onChange={(event) => store.setState({ name: event.target.value })}/></Screen.Body>;
}

function SharedRegistration({ store }) {
    useRegisterStore('user', store);
    return <span data-shared-registration="beta"/>;
}

function Consumer() {
    renders++;
    const [title, setTitle] = useState('Alpha');
    const [open, setOpen] = useState(true);
    const [attach, setAttach] = useState(false);
    const [shared, setShared] = useState(false);
    const [showSchema, setShowSchema] = useState(false);
    const [active, setActive] = useState('alpha');
    const system = useScreenSystem();
    const screens = useScreens();
    useEffect(() => {
        window.__lab = {
            renders: () => renders,
            snapshot: () => ({ registry: [...system.registry.values()].map(({ id, title, lifecycle }) => ({ id, title, lifecycle })).sort((a, b) => a.id.localeCompare(b.id)),
                stores: Object.fromEntries([...system.stores].map(([key, store]) => [key, store.getState()])),
                values: Object.fromEntries(screens.map(({ id, storeValues }) => [id, storeValues])),
                ids: [...system.registry.keys()].sort(), keys: [...system.stores.keys()].sort(),
                selected: active, selections: [...selections], closes: [...closes],
                registration: { first: attach, second: shared },
                names: { alpha: alpha.getState().name, beta: beta.getState().name } }),
            mutate: () => system.stores.get('alpha.user').setState({ name: 'Grace' }),
            rename: () => setTitle('Renamed'),
            presence: () => system.updateScreen('alpha', { agentActivity: { agentId: 'lab-agent', action: 'edit', agentColor: '#123456', timestamp: 1 } }),
            clearPresence: () => system.updateScreen('alpha', { agentActivity: undefined }),
            schema: () => setShowSchema(true),
            attach: () => { setShowSchema(false); setAttach(true); },
            detach: () => setAttach(false),
            share: () => setShared(true),
            unshare: () => setShared(false),
            reopen: () => setOpen(true),
            document: () => ({ root: Object.values(doc.nodes).find((node) => node.parent === null)?.id,
                ids: addressableIds(doc).sort(), roundtrip: fromDocTree(doc) }),
        };
        document.title = 'screens lab ready';
    });
    return <>
        <Screen id="alpha" title={title}><StoreBody id="alpha" store={alpha}/></Screen>
        {open && <Screen id="beta" title="Beta" schema={showSchema ? screenSchema : undefined}>
            {showSchema && !attach && !shared ? null : <>
                {attach ? <StoreBody id="beta" store={beta}/> : 'Beta surface'}
                {shared && <SharedRegistration store={beta}/>}
            </>}
        </Screen>}
        <Screen id="document" title="Document" doc={doc}/>
        <section id="literal">{renderSchema({ type: 'Text', children: ['<img src=x onerror=alert(1)>'] })}</section>
        <section id="unknown">{renderSchema({ type: 'NotRegistered' })}</section>
        <section id="controlled-switcher"><ScreenSwitcher activeId={active} onSelect={(id) => { selections.push(id); setActive(id); }} onClose={(id) => { closes.push(id); if (id === 'beta') setOpen(false); }}/></section>
        <section id="uncontrolled-switcher"><ScreenSwitcher/></section>
        <section id="thumbnail-switcher"><ScreenSwitcher mode="thumbnails" showHeader={false}
            renderThumbnail={(screen) => <span data-lab-thumbnail={screen.id}>{screen.title}</span>}/></section>
    </>;
}

createRoot(document.getElementById('root')).render(<Screen.System><Consumer/></Screen.System>);
