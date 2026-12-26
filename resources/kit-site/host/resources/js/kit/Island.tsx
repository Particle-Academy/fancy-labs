import { useEffect, useRef, type ReactNode } from 'react';

export function Island({ type, children }: { type: string; children: ReactNode }) {
    const root = useRef<HTMLDivElement>(null);
    useEffect(() => {
        const element = root.current;
        if (!element) return;
        element.setAttribute('data-kit-island-ready', type);
        return () => {
            if (element.getAttribute('data-kit-island-ready') === type) element.removeAttribute('data-kit-island-ready');
        };
    }, [type]);

    return <div ref={root} data-kit-island={type}>{children}</div>;
}
