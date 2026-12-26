/**
 * Where a link inside a saved site goes (resources/js/site-viewer.tsx).
 *
 * A site-internal href (`/about`, `/pricing#plans`, `/`) becomes that page of
 * the SAVED site under `base`, keeping its query and fragment. Anything else
 * (an in-page `#anchor`, an external or protocol-relative URL, `mailto:`) is
 * not the viewer's to rewrite, and comes back null.
 */
export function savedSiteHref(base: string, href: string): string | null {
    if (!href.startsWith('/') || href.startsWith('//')) return null;
    const cuts = [href.indexOf('?'), href.indexOf('#')].filter((i) => i >= 0);
    const cut = cuts.length ? Math.min(...cuts) : href.length;
    const path = href.slice(0, cut).replace(/\/+$/, '');

    return `${base}${path}${href.slice(cut)}`;
}
