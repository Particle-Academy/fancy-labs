import { Link, usePage } from '@inertiajs/react';
import { Button, Navbar } from '@particle-academy/react-fancy';
import type { ComponentType, ReactNode } from 'react';
import { NeedsYouBanner } from '@/components/NeedsYouBanner';
import { PageIntro, usePageGuide } from '@/components/PageIntro';

/**
 * The lab's ONE header, wrapped around every page by app.tsx and ssr.tsx.
 *
 * The owner, 2026-11-13: "please unify the flabs menu. it's different on every
 * page." Each page used to draw its own: the labs a switcher with the current
 * lab passed in, Websites and Records a strip of their own, the Change Council
 * pages a third menu with a back-link, and Owner passkeys a fifth tab under
 * Records that nobody found. Now the menu is data, App\Lab\Navigation\LabMenu,
 * shared to every page as `labMenu`, and this draws exactly that. A page never
 * draws navigation (EveryPageUsesTheSharedLayoutTest), so it cannot draw a
 * different one.
 *
 * The owner-only passkey item is left out by the server
 * when nobody is the owner; that is display only, the routes refuse on their own.
 */
/** A page component as the entries see it: one that carries a layout. */
export type LaidOutPage = ComponentType & { layout?: (page: ReactNode) => ReactNode };

/**
 * The layout as a RENDER FUNCTION, which is the form fancy-inertia's app tree
 * calls (`Page.layout(child)`). Assigning the component itself made it call
 * LabLayout as a plain function, outside the Inertia context: usePage threw and
 * every page went blank.
 */
export const labLayout = (page: ReactNode): ReactNode => <LabLayout>{page}</LabLayout>;

export type LabMenuEntry ={ key: string; label: string; href: string; active: boolean };
export type LabMenuProps = { labMenu?: { items: LabMenuEntry[]; sections: LabMenuEntry[] } };

export function LabLayout({ children }: { children?: ReactNode }) {
    const menu = usePage<LabMenuProps & object>().props.labMenu ?? { items: [], sections: [] };
    const guide = usePageGuide();

    return (
        <>
            <header className="sticky top-0 z-30" data-testid="lab-header">
                <Navbar className="px-6 py-2">
                    <div className="flex items-center gap-6">
                        <Navbar.Brand>
                            <Link href="/" className="text-lg font-bold text-zinc-900 dark:text-zinc-100" data-testid="lab-brand">
                                flabs
                            </Link>
                        </Navbar.Brand>
                        <Navbar.Items>
                            <div className="flex items-center gap-1" data-testid="lab-menu" aria-label="flabs">
                                {menu.items.map((item) => (
                                    <Navbar.Item
                                        key={item.key}
                                        as={Link}
                                        href={item.href}
                                        active={item.active}
                                        aria-current={item.active ? 'page' : undefined}
                                        data-testid={`lab-nav-${item.key}`}
                                    >
                                        {item.label}
                                    </Navbar.Item>
                                ))}
                            </div>
                        </Navbar.Items>
                    </div>
                    <Navbar.Toggle />
                </Navbar>
                {/* The current section's own pages, always in the same place:
                    directly beneath the menu, never inside a page's body. */}
                {menu.sections.length > 0 && (
                    <div className="border-b border-zinc-200 bg-white/90 px-6 py-1.5 backdrop-blur dark:border-zinc-800 dark:bg-zinc-950/90">
                        <div className="flex flex-wrap items-center gap-1" data-testid="lab-sections" role="group" aria-label="Section pages">
                            {menu.sections.map((s) => (
                                <Button
                                    key={s.key}
                                    as={Link}
                                    href={s.href}
                                    size="sm"
                                    color={s.active ? 'violet' : 'zinc'}
                                    variant={s.active ? 'default' : 'ghost'}
                                    aria-current={s.active ? 'page' : undefined}
                                    data-testid={`lab-section-${s.key}`}
                                    id={`lab-section-${s.key}`}
                                >
                                    {s.label}
                                </Button>
                            ))}
                        </div>
                    </div>
                )}
            </header>
            {/* "Needs you?" on every page, from real state (OwnerAttention). */}
            <NeedsYouBanner />
            {/* A page may place its introduction in the shared layout. */}
            {guide.placement === 'layout' && (
                <div className="mx-auto max-w-7xl px-6 pt-3">
                    <PageIntro className="" />
                </div>
            )}
            {children}
        </>
    );
}
