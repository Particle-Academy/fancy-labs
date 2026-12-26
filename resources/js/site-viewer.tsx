/**
 * A saved site, on the client (App\Http\Controllers\SiteConfigController::view).
 *
 * The server sent PageRenderer's HTML and stylesheet; fancy-cms-ui's CmsPage
 * takes the same documents from the embedded configuration and renders them
 * here, so whatever is interactive on the page works as it does for a visitor.
 * The stylesheets stay the server's (`includeStyles={false}`): fancy-cms emits
 * the same CSS on both sides.
 *
 * A link to another route of the site navigates to that page of the SAVED
 * site, so a visitor's click through the site's navigation lands where it
 * would on the real one. In-page anchors and external links are left alone.
 */
import { createRoot } from 'react-dom/client';
import type { PageDoc } from '@particle-academy/fancy-cms-ui';
import { CmsPage } from '@particle-academy/fancy-cms-ui/react';
import { savedSiteHref } from '@/lab/savedSite';
import { prepareSiteFonts } from '@/lab/siteFonts';

type Payload = {
    base: string;
    route: string;
    routes: { route: string; title: string }[];
    page: PageDoc;
    header: PageDoc | null;
    footer: PageDoc | null;
    images: Record<string, never>;
    fonts: Parameters<typeof prepareSiteFonts>[1];
    icons: Record<string, never>;
};

function mount(): void {
    const data = document.getElementById('saved-site-data');
    const root = document.getElementById('saved-site');
    if (!data || !root) return;
    const site = JSON.parse(data.textContent ?? '{}') as Payload;
    const imageResolver = (handle: string) => site.images[handle];
    const docs = [site.header, site.page, site.footer].filter((d): d is PageDoc => d !== null);
    const fonts = prepareSiteFonts(site.page, site.fonts);
    const render = (doc: PageDoc) => (
        <CmsPage doc={doc} icons={site.icons} imageResolver={imageResolver} fontResolver={fonts.resolver} includeStyles={false} />
    );

    root.addEventListener(
        'click',
        (event) => {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const anchor = (event.target as Element | null)?.closest?.('a[href]');
            const href = anchor?.getAttribute('href');
            const target = href ? savedSiteHref(site.base, href) : null;
            if (!target) return;
            event.preventDefault();
            window.location.assign(target);
        },
        true,
    );

    createRoot(root).render(
        docs.length > 1 ? (
            <>
                {site.header && render(site.header)}
                <main>{render(site.page)}</main>
                {site.footer && render(site.footer)}
            </>
        ) : (
            render(site.page)
        ),
    );
    document.documentElement.setAttribute('data-saved-site-mounted', site.route);
}

mount();
