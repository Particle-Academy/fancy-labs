import { createInertiaApp } from '@inertiajs/react';
import { setupFancyApp } from '@particle-academy/fancy-inertia';
import { FancyDataRoot } from '@particle-academy/fancy-query';
import { initTheme, Toast } from '@particle-academy/react-fancy';
import type { ReactNode } from 'react';
import { labLayout, type LaidOutPage } from './layouts/LabLayout';
import '@particle-academy/react-fancy/styles.css';
// FlowCanvas renders through React Flow, which needs its own stylesheet. Without
// it the nodes come out as bare text with no boxes, edges or handles -- which is
// exactly how the graph first appeared on flabs: readable words in a void.
import '@particle-academy/fancy-flow/styles.css';

const appName = import.meta.env.VITE_APP_NAME ?? 'Fancy';

// The inline script in app.blade.php has already painted the right theme; this
// is what keeps it right afterwards, by following the OS while the preference is
// "system". The key matches that script -- change both together or a saved
// choice is silently ignored.
initTheme({ storageKey: 'fancy.theme' });

/**
 * App-wide providers mounted above the Inertia outlet — they survive page
 * swaps. FancyDataRoot owns one authoritative query cache; individual live
 * surfaces own their scoped socket connection.
 */
const providers = (outlet: ReactNode): ReactNode => (
    <FancyDataRoot><Toast.Provider position="bottom-right">{outlet}</Toast.Provider></FancyDataRoot>
);

createInertiaApp({
    title: (title) => (title ? `${title} — ${appName}` : appName),
    resolve: (name) => {
        const pages = import.meta.glob<{ default: LaidOutPage }>('./Pages/**/*.tsx');
        const page = pages[`./Pages/${name}.tsx`];
        if (!page) {
            return Promise.reject(new Error(`Inertia page not found: ${name}`));
        }
        // Every page wears the ONE lab layout, assigned rather than defaulted, so
        // no page can ship a menu of its own (EveryPageUsesTheSharedLayoutTest).
        return page().then((module) => {
            module.default.layout = labLayout;

            return module.default;
        });
    },
    // setupFancyApp builds the page-transition + provider tree and auto-detects
    // hydrateRoot vs createRoot. `appRoot: false` keeps the root lean (just our
    // providers); set it to `{}` to mount the full FancyAppRoot (Toast +
    // ScreenSystem + ECharts registration) instead.
    setup: ({ App, props, el }) =>
        setupFancyApp({
            el,
            App,
            props,
            providers,
            appRoot: false,

            // SAY WHEN THE UI HAS BEEN REBUILT.
            //
            // This lab is developed against a tab that stays open for hours
            // while assets are rebuilt underneath it, and a stale bundle is the
            // worst possible failure here: the page looks fine, the change is
            // simply absent, and the honest conclusion from the screen is "that
            // fix did not work". Several verification passes on this site were
            // spent on exactly that ambiguity.
            //
            // It costs no endpoint. Inertia's asset version hashes the Vite
            // manifest, so it changes on every build, and a GET carrying a
            // stale `X-Inertia-Version` comes back 409 — the hook polls with the
            // version the page loaded with and flags on the 409.
            //
            // It is passed HERE and not through `providers`, and that is
            // load-bearing: `providers` receives the subtree CONTAINING `<App>`,
            // so the alert would land outside the Inertia context, `usePage()`
            // would throw, and it would take the whole page down with it.
            appUpdate: {
                title: 'The lab has been rebuilt',
                description:
                    'You are looking at an older bundle. Refresh before judging anything on this page.',
                refreshLabel: 'Reload the lab',
                // 20s, not the default minute. The gap between "assets shipped"
                // and "someone looks and draws a conclusion" is short while
                // work is in flight, and it is the whole window this closes.
                interval: 20_000,
                // Bottom-LEFT: the Overseer trigger owns bottom-right, and an
                // alert that covers it would hide the way to report the problem
                // it is announcing.
                position: 'bottom-left',
            },
        }),
});
