import { createFancyServer } from '@particle-academy/fancy-inertia/server';
import { Toast } from '@particle-academy/react-fancy';
import type { ComponentType, ReactNode } from 'react';

/**
 * The starter kit's SSR entry (repos/fancy-starter-kit/resources/js/ssr.tsx),
 * with ONE change: the port comes from KIT_SITE_SSR_PORT. The starter passes no
 * port, so its SSR server always takes 13714, and two lab lanes could never
 * serve at once. (Recorded as a finding against the starter kit.) The host the
 * server binds is pinned to loopback by the lab's preload, ssr-loopback.mjs.
 */
// The SSR entry runs under node; the starter's tsconfig types only the browser.
declare const process: { env: Record<string, string | undefined> };

const providers = (outlet: ReactNode): ReactNode => (
    <Toast.Provider position="bottom-right">{outlet}</Toast.Provider>
);

createFancyServer({
    resolve: (name) => {
        const pages = import.meta.glob<{ default: ComponentType }>('./Pages/**/*.tsx', {
            eager: true,
        });
        return pages[`./Pages/${name}.tsx`];
    },
    providers,
    appRoot: false,
    port: Number(process.env.KIT_SITE_SSR_PORT ?? 13714),
});
