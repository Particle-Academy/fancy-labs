import type { ReactNode } from 'react';
import { OverseerFlyout } from './OverseerFlyout';

/**
 * The chrome every lab page wears inside the one lab layout: a stats row, the
 * content column, and the Overseer.
 *
 * ## Why this exists rather than three copies
 *
 * Each lab page hand-rolled the same two-row sticky header, and the Overseer
 * needs to be on ALL of them — the moment you want a sharper trial is the
 * moment you are reading a verdict, so a flyout you can only reach from one
 * page is a flyout you reach by first leaving the thing you were reacting to.
 *
 * Pasting `<OverseerFlyout />` into each page would work today and quietly fail
 * the next time someone adds a lab: the new page would look right, the trigger
 * would simply not be there, and nothing would report it. Mounting it here
 * makes "every lab has the Overseer" true by construction instead of by three
 * people remembering.
 *
 * @param stats    the lab's own headline numbers — each lab measures different
 *                 things, so this is a slot rather than a shape
 * @param aside    optional right-aligned chip in the stats row (the flow lab puts
 *                 its tool-path badge there)
 * @param band     optional full-width strip under the stats (the flow lab's
 *                 coverage bar), so the numbers and their bar stick together
 */
export function LabChrome({
    stats,
    aside,
    band,
    children,
}: {
    stats?: ReactNode;
    aside?: ReactNode;
    band?: ReactNode;
    children: ReactNode;
}) {
    return (
        <>
            {/* The page's own headline numbers. The MENU is not here: it is
                LabLayout's, drawn once around every page, so no page can draw a
                different one (owner, 2026-11-13). */}
            {(stats || band || aside) && (
                <div className="border-b border-zinc-200 dark:border-zinc-800" data-testid="lab-page-stats">
                    <div className="mx-auto max-w-7xl px-6 py-3">
                        <div className="flex flex-wrap items-center gap-x-6 gap-y-2">
                            {stats}
                            {aside && <div className="ml-auto">{aside}</div>}
                        </div>
                        {band && <div className="mt-2">{band}</div>}
                    </div>
                </div>
            )}

            {/* `pb-28` reserves the space the Overseer trigger floats in.
                Without it the trigger sits ON TOP of whatever ends up at the
                bottom of the page — which was not theoretical: it covered the
                Delete button on the last trial card, so the control was visible
                enough to look present and not clickable. A floating element
                that overlaps content is a floating element the page has not
                been told about. */}
            <div className="mx-auto max-w-7xl px-6 pb-28 pt-6">{children}</div>

            {/* Reachable from every lab, because that is the point of it. */}
            <OverseerFlyout />
        </>
    );
}

/**
 * One headline number. Shared so the labs' stat rows cannot drift apart — the
 * flow lab kept a private copy that had already diverged (its own label size,
 * its own dark-mode colours).
 */
export function StickyStat({
    label,
    value,
    tone = 'zinc',
    title,
}: {
    label: string;
    value: string;
    tone?: 'zinc' | 'green' | 'red' | 'amber';
    title?: string;
}) {
    const color =
        tone === 'green'
            ? 'text-green-600 dark:text-green-400'
            : tone === 'red'
              ? 'text-red-600 dark:text-red-400'
              : tone === 'amber'
                ? 'text-amber-600 dark:text-amber-400'
                : 'text-zinc-900 dark:text-zinc-100';

    return (
        <div className="flex items-baseline gap-1.5" title={title} data-stat={label}>
            <span className={`text-sm font-semibold tabular-nums ${color}`}>{value}</span>
            <span className="text-xs uppercase tracking-wide text-zinc-500">{label}</span>
        </div>
    );
}
