import { emitDocCss, FontResolutionException, type FontAsset, type FontAssetResolver, type PageDoc } from '@particle-academy/fancy-cms-ui';

export type RequiredSiteFont = { family: string; weight: number; style: string };

/** Validate through the published emitter before the Editor enters its React render. */
export function prepareSiteFonts(doc: PageDoc, assets: Record<string, FontAsset>) {
    const resolver: FontAssetResolver = (ref) => assets[`${ref.source}:${ref.family}`];
    const required = new Map<string, RequiredSiteFont>();
    try {
        emitDocCss(doc, { fontResolver: (ref) => {
            const asset = resolver(ref);
            if (asset) for (const weight of ref.weights) for (const style of ref.styles) {
                const face = { family: `cms-font-${asset.manifestSha256}`, weight, style };
                required.set(JSON.stringify(face), face);
            }
            return asset;
        } });
        return { resolver, required: [...required.values()], error: false };
    } catch (error) {
        if (!(error instanceof FontResolutionException)) throw error;
        return { resolver, required: [], error: true };
    }
}

export async function checkSiteFontLoads(required: RequiredSiteFont[], fonts: { load: (font: string) => PromiseLike<ArrayLike<{ status: string }>> }): Promise<boolean> {
    try {
        const loaded = await Promise.all(required.map((face) => fonts.load(`${face.style} ${face.weight} 16px "${face.family}"`)));
        return loaded.every((faces) => Array.from(faces).some((face) => face.status === 'loaded'));
    } catch { return false; }
}
