import { createFancyServer } from '@particle-academy/fancy-inertia/server';
import { FancyDataRoot } from '@particle-academy/fancy-query';
import { Toast } from '@particle-academy/react-fancy';
import type { ReactNode } from 'react';
import { labLayout, type LaidOutPage } from './layouts/LabLayout';

/**
 * Server-side rendering entry. It renders each page inside the SAME Fancy
 * provider tree as the client entry (resources/js/app.tsx) so the markup
 * hydrates cleanly — keep this `providers` tree identical to app.tsx's.
 *
 * Build it with `npm run build` (which runs `vite build --ssr`), then run the
 * SSR daemon with `php artisan inertia:start-ssr`. SSR is OFF by default — set
 * `INERTIA_SSR_ENABLED=true` in `.env` to use it.
 */
const providers = (outlet: ReactNode): ReactNode => (
    <FancyDataRoot><Toast.Provider position="bottom-right">{outlet}</Toast.Provider></FancyDataRoot>
);

createFancyServer({
    resolve: (name) => {
        const pages = import.meta.glob<{ default: LaidOutPage }>('./Pages/**/*.tsx', {
            eager: true,
        });
        const module = pages[`./Pages/${name}.tsx`];
        // The ONE lab layout, exactly as app.tsx assigns it, or SSR and the
        // client would render different menus and fail to hydrate.
        if (module) {
            module.default.layout = labLayout;
        }

        return module;
    },
    providers,
    appRoot: false,
});
