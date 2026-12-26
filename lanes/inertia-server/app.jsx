import React from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp, router, usePage } from '@inertiajs/react';

window.__lab_nonce = crypto.randomUUID();
window.__lab_router = router;
window.__lab_errors = null;

export function Page({ children }) {
    const page = usePage();
    React.useEffect(() => {
        window.__lab_page = JSON.parse(JSON.stringify({ component: page.component, props: page.props, url: page.url, version: page.version }));
    }, [page]);
    return React.createElement('main', {},
        React.createElement('h1', {}, page.props.title),
        React.createElement('pre', { id: 'observed-props' }, JSON.stringify(page.props)),
        children);
}

/** Every page is `Page`, unless this client brings its own component for it. */
export const start = (components = {}) => createInertiaApp({
    resolve: name => components[name] ?? Page,
    progress: false,
    setup: ({ el, App, props }) => createRoot(el).render(React.createElement(App, props)),
});
