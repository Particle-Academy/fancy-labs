// A small consumer of fancy-map: it owns the state, hands it to <Map>, and keeps
// what the map reports back. lanes/map/driver.mjs drives it through window.__lab,
// which holds only state changes a consumer would make and facts read off the page.
import React, { useEffect, useState } from 'react';
import { createRoot, hydrateRoot } from 'react-dom/client';
import { flushSync } from 'react-dom';
import { Map, useGeolocationTrack } from '@particle-academy/fancy-map';
import { leafletProvider } from '@particle-academy/fancy-map/leaflet';
import 'leaflet/dist/leaflet.css';
import { LABEL, MARKERS, VIEW } from './scene.mjs';

const query = new URLSearchParams(location.search);
const makeProvider = () => leafletProvider({
    tileUrl: `${query.get('tiles')}/{z}/{x}/{y}.svg`, attribution: 'Lab tiles', mapOptions: { inertia: false },
});
const events = [];
const note = (name, value) => events.push([name, value]);
let handle = null;
let current = null;

const callbacks = {
    onReady: (h) => { handle = h; note('ready', null); },
    onError: (error) => note('error', String(error?.message ?? error)),
};

function Tracked({ provider }) {
    const track = useGeolocationTrack({ maximumAge: 0 });
    const [view, setView] = useState(VIEW);
    window.__lab.track = { ...track, view };
    const markers = track.position ? [{ id: 'me', position: track.position, icon: 'I' }] : [];
    return <div className="box" id="map"><Map provider={provider} view={view} markers={markers} follow="me"
        onViewChange={setView} {...callbacks}/></div>;
}

function Consumer() {
    const [state, setState] = useState(() => ({ mounted: query.get('start') !== 'empty', tracked: query.get('start') === 'tracked',
        provider: makeProvider(), view: VIEW, markers: MARKERS, selectedId: null, follow: null, fitTo: undefined }));
    const patch = (next) => setState((s) => ({ ...s, ...next }));
    window.__lab.set = patch;
    useEffect(() => { current = state; });
    if (!state.mounted) return null;
    if (state.tracked) return <Tracked provider={state.provider}/>;
    return <div className="box" id="map">
        <Map provider={state.provider} view={state.view} markers={state.markers} selectedId={state.selectedId}
            follow={state.follow} fitTo={state.fitTo} aria-label={LABEL} {...callbacks}
            onViewChange={(view) => { note('view', view); patch({ view }); }}
            onSelect={(id, marker) => { note('select', { id, marker }); patch({ selectedId: id }); }}
            onMapClick={(position) => note('click', position)}
            onMarkerDragEnd={(id, position) => {
                note('drag', { id, position });
                setState((s) => ({ ...s, markers: s.markers.map((m) => (m.id === id ? { ...m, position } : m)) }));
            }}/>
    </div>;
}

/** Any CSS colour the browser computes, as [r, g, b, a]. */
function rgba(value) {
    const numbers = value.match(/-?[\d.]+(?:e-?\d+)?/g)?.map(Number) ?? [];
    if (value.startsWith('color(srgb')) return [...numbers.slice(0, 3).map((n) => Math.round(n * 255)), numbers[3] ?? 1];
    return value.startsWith('rgb') ? [...numbers.slice(0, 3), numbers[3] ?? 1] : [value];
}

/** The engine's own camera, or null once it has been taken down. */
function camera() {
    try { return handle?.getView() ?? null; } catch { return null; }
}

function pins(root) {
    const box = root.getBoundingClientRect();
    return [...root.querySelectorAll('[data-map-marker-id]')].map((pin) => {
        const rect = pin.getBoundingClientRect();
        const style = getComputedStyle(pin);
        const text = [...pin.querySelectorAll('*')].findLast((el) => el.childElementCount === 0) ?? pin;
        return { id: pin.getAttribute('data-map-marker-id'), text: pin.textContent, title: pin.closest('[title]')?.getAttribute('title') ?? null,
            left: rect.left - box.left, right: rect.right - box.left, top: rect.top - box.top, bottom: rect.bottom - box.top,
            fill: rgba(style.backgroundColor), border: rgba(style.borderTopColor), icon: rgba(getComputedStyle(text).color),
            ring: style.outlineStyle === 'none' || parseFloat(style.outlineWidth) === 0 ? null : rgba(style.outlineColor) };
    });
}

window.__lab = {
    makeProvider,
    look: (selector = '#map') => {
        const root = document.querySelector(selector);
        return { pins: root ? pins(root) : [], maps: document.querySelectorAll('#root [data-fancy-map]').length,
            view: current?.view ?? null, camera: camera(), selected: current?.selectedId ?? null, events: structuredClone(events) };
    },
    handle: () => handle,
    markers: (change) => window.__lab.set({ markers: change(current.markers) }),
    swap: () => window.__lab.set({ provider: makeProvider() }),
    // The engine loads asynchronously; both of these act before it has.
    mountThenLeave: () => { flushSync(() => window.__lab.set({ mounted: true })); flushSync(() => window.__lab.set({ mounted: false })); },
    mountThenSwap: () => { flushSync(() => window.__lab.set({ mounted: true })); flushSync(() => window.__lab.swap()); },
    hydrate: (html) => {
        const container = document.getElementById('server');
        container.hidden = false;
        container.innerHTML = html;
        const placeholder = container.firstElementChild;
        const errors = [];
        hydrateRoot(container, <Map provider={makeProvider()} view={VIEW} markers={MARKERS} aria-label={LABEL}/>,
            { onRecoverableError: (error) => errors.push(String(error?.message ?? error)) });
        window.__lab.hydrated = () => ({ errors, kept: placeholder !== null && container.firstElementChild === placeholder });
    },
};

createRoot(document.getElementById('root')).render(<Consumer/>);
