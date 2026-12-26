import { usePage } from '@inertiajs/react';

/**
 * "What this page is": the page's one plain paragraph, drawn under its title.
 *
 * The words are the server's (App\Lab\Navigation\PageGuide, by route), so every
 * page has one and EveryPageExplainsItselfTest fails a page that does not.
 */
export type PageGuideProp = { intro: string | null; placement: 'page' | 'layout'; sections: Record<string, string> };

export function usePageGuide(): PageGuideProp {
    return usePage<{ pageGuide?: PageGuideProp }>().props.pageGuide ?? { intro: null, placement: 'page', sections: {} };
}

export function PageIntro({ className = 'mb-4' }: { className?: string }) {
    const { intro } = usePageGuide();
    if (!intro) {
        return null;
    }

    return (
        <p className={`max-w-3xl text-sm text-zinc-600 dark:text-zinc-300 ${className}`} data-testid="page-intro">
            <span className="font-medium text-zinc-800 dark:text-zinc-100">What this page is: </span>
            {intro}
        </p>
    );
}

/** A named section's own paragraph (the Benchmarks section on Certificates). */
export function SectionIntro({ section, className = 'mb-2' }: { section: string; className?: string }) {
    const text = usePageGuide().sections?.[section];

    return text ? (
        <p className={`max-w-3xl text-sm text-zinc-600 dark:text-zinc-300 ${className}`} data-testid={`section-intro-${section}`}>
            {text}
        </p>
    ) : null;
}
