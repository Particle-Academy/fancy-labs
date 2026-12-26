/**
 * Every page of a kit site: the shared header and footer regions and the page
 * body, each a fancy-cms PageDoc rendered with CmsPage and the kit island
 * registry. Nothing on a page is written here: the documents are the site.
 *
 * Cookie consent is fancy-compliance's: the PHP package shares the snapshot
 * (`fancyCompliance`) and the UI package decides it. The analytics beacon sits
 * behind ConsentGate, so "nothing is measured before Accept" is something a
 * browser check can observe on the wire.
 */
import { cloneElement, useCallback, useEffect, type ReactElement, type ReactNode } from 'react';
import { Head } from '@inertiajs/react';
import * as cmsRoot from '@particle-academy/fancy-cms-ui';
import * as cmsReact from '@particle-academy/fancy-cms-ui/react';
import { CmsPage, defaultIslands, registerIslands } from '@particle-academy/fancy-cms-ui/react';
import { kitIslands } from '@particle-academy/fancy-cms-ui/kit';
import { ConsentBanner, ConsentGate, ConsentPreferences, ConsentPreferencesTrigger, ConsentProvider, useConsentController, type ConsentSnapshot } from '@particle-academy/fancy-compliance-ui';
import { kitRegistry } from '@/kit/islands';
import type { FormSpec } from '@/kit/KitForm';

type Doc = Parameters<typeof CmsPage>[0]['doc'];

interface SiteProps {
    site: { name: string; header: Doc | null; footer: Doc | null; consent: boolean };
    page: { route: string; title: string; description: string | null; doc: Doc; data?: Record<string, unknown>; inputs?: Record<string, unknown> };
    forms: Record<string, FormSpec>;
    fancyCaptcha?: unknown;
    fancyCompliance?: ConsentSnapshot;
    errors?: Record<string, string>;
}

type Values = Record<string, unknown>;

/**
 * Every kit component as an island, from fancy-cms-ui's generated catalogue
 * (`<package>:<Component>` types; IslandCatalogue::kit() lists the same on the
 * server). The older `kit:*` types stay in kitRegistry, so the approved briefs
 * written against them do not move.
 */
const islands = registerIslands(defaultIslands, kitIslands);
const newer = cmsReact as unknown as { cmsHeadStyle?: (doc: Doc) => ReactElement };
const newerRoot = cmsRoot as unknown as { inputsToQuery?: (doc: Doc, values: Values, data?: Values) => string };

/**
 * A document's stylesheet, for the head (K20: a <style> inside the app's <div>
 * is invalid HTML). fancy-cms-ui's own head element where the installed release
 * has it, else the same element built from emitDocCss.
 */
function headStyle(doc: Doc, key: string): ReactElement {
    // A direct element: Inertia's <Head> writes each child as a tag, so no Fragment.
    if (newer.cmsHeadStyle) return cloneElement(newer.cmsHeadStyle(doc), { key });
    const id = typeof (doc as { id?: unknown }).id === 'string' ? (doc as { id: string }).id : '';
    return <style key={key} data-cms-styles={id}>{cmsRoot.emitDocCss(doc as never)}</style>;
}

/**
 * The page's data context for new input values: the host's own endpoint, the
 * same merge the server render did (SiteData::context). The URL follows, so a
 * reload or a shared link shows the same view.
 */
function useLoadData(route: string, doc: Doc) {
    return useCallback(
        async (values: Values, request?: { signal?: AbortSignal }) => {
            const query = newerRoot.inputsToQuery ? newerRoot.inputsToQuery(doc, values) : '';
            const r = await fetch(`/__data${route === '/' ? '/' : route}${query ? `?${query}` : ''}`, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: request?.signal });
            if (!r.ok) throw new Error(`data request answered ${r.status}`);
            window.history.replaceState(window.history.state, '', `${route}${query ? `?${query}` : ''}`);
            return (await r.json()) as Values;
        },
        [route, doc],
    );
}

function Beacon({ route }: { route: string }) {
    useEffect(() => {
        void fetch(`/beacon?route=${encodeURIComponent(route)}`, { credentials: 'same-origin' });
    }, [route]);
    return null;
}

function WithConsent({ snapshot, children }: { snapshot: ConsentSnapshot; children: ReactNode }) {
    const controller = useConsentController(snapshot);
    return (
        <ConsentProvider value={controller.value} onDecide={controller.onDecide} onWithdraw={controller.onWithdraw}>
            {children}
            <ConsentBanner />
            <ConsentPreferences />
        </ConsentProvider>
    );
}

/**
 * The Human+ copilot mounting, only when the lab names a relay for this page
 * (the `human-plus-copilot` benchmark). A dynamic import: no other run loads it.
 */
function useCopilot() {
    useEffect(() => {
        const config = window.__KIT_COPILOT__;
        if (!config) return;
        void import('@/kit/copilot').then((m) => m.startCopilot(config)).catch((e: unknown) => {
            document.documentElement.setAttribute('data-kit-copilot', 'load-failed');
            console.error('[kit] copilot did not load', e);
        });
    }, []);
}

export default function Site({ site, page, forms, fancyCaptcha, fancyCompliance, errors }: SiteProps) {
    useCopilot();
    const data = { forms, captcha: fancyCaptcha, errors: errors ?? {} };
    const loadData = useLoadData(page.route, page.doc);
    // A page with a host data context: its inputs drive it. Spread loosely so a
    // host built from a fancy-cms-ui release without page inputs still typechecks.
    const pageData = page.data ? { ...data, ...page.data } : data;
    const inputProps: object = page.data ? { defaultInputs: page.inputs ?? {}, loadData: async (values: Values, request?: { signal?: AbortSignal }) => ({ ...data, ...(await loadData(values, request)) }) } : {};
    const body = (
        <>
            {site.header ? <CmsPage doc={site.header} registry={kitRegistry} islands={islands} data={data} includeStyles={false} /> : null}
            <main>
                <CmsPage doc={page.doc} registry={kitRegistry} islands={islands} data={pageData} includeStyles={false} {...inputProps} />
            </main>
            {site.footer ? <CmsPage doc={site.footer} registry={kitRegistry} islands={islands} data={data} includeStyles={false} /> : null}
        </>
    );

    return (
        <>
            <Head title={page.title}>
                {page.description ? <meta name="description" content={page.description} /> : null}
                {site.header ? headStyle(site.header, 'cms-header') : null}
                {headStyle(page.doc, 'cms-page')}
                {site.footer ? headStyle(site.footer, 'cms-footer') : null}
            </Head>
            {site.consent && fancyCompliance ? (
                <WithConsent snapshot={fancyCompliance}>
                    {body}
                    {/* A div, not a footer: the site's footer region is the page's one contentinfo landmark. */}
                    <div data-kit-consent-footer="">
                        <ConsentPreferencesTrigger>Cookie preferences</ConsentPreferencesTrigger>
                    </div>
                    <ConsentGate category="analytics">
                        <Beacon route={page.route} />
                    </ConsentGate>
                </WithConsent>
            ) : (
                body
            )}
        </>
    );
}
