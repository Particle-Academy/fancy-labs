// Renders the consumer's map on the server, from the fixture project it is
// copied into: node ssr.mjs esm|commonjs. Reports whether the map engine was
// loaded, which the package says never happens on a server.
import { createRequire, registerHooks } from 'node:module';

const loaded = [];
registerHooks({ resolve(specifier, context, next) {
    const found = next(specifier, context);
    loaded.push(found.url);
    return found;
} });

try {
    const React = await import('react');
    const { renderToString } = await import('react-dom/server');
    const { LABEL, MARKERS, VIEW } = await import('./app/scene.mjs');
    const load = process.argv[2] === 'commonjs' ? createRequire(import.meta.url) : (name) => import(name);
    const { Map, useGeolocationTrack } = await load('@particle-academy/fancy-map');
    const { leafletProvider } = await load('@particle-academy/fancy-map/leaflet');
    let track;
    const Tracked = () => { track = useGeolocationTrack(); return null; };
    renderToString(React.createElement(Tracked));
    const html = renderToString(React.createElement(Map, { provider: leafletProvider(), view: VIEW, markers: MARKERS, 'aria-label': LABEL }));
    process.stdout.write(JSON.stringify({ html, track, window: typeof window, engine_loaded: loaded.some((url) => /[/]node_modules[/]leaflet[/]/.test(url)), error: null }));
} catch (error) {
    process.stdout.write(JSON.stringify({ error: String(error?.stack ?? error) }));
    process.exitCode = 1;
}
