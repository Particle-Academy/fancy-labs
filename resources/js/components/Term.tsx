import { Tooltip } from '@particle-academy/react-fancy';
import type { ReactNode } from 'react';
import { codeDefinition, GLOSSARY, type GlossaryKey } from '@/lab/glossary';

/**
 * A word with its plain definition one hover (or focus) away. The visible text
 * is the short label; the tooltip carries the definition and the technical name.
 */
export function Term({ k, children }: { k: GlossaryKey; children: ReactNode }) {
    return (
        <Tooltip content={<span className="block max-w-xs text-xs">{GLOSSARY[k]}</span>}>
            <span tabIndex={0} className="cursor-help underline decoration-zinc-400 decoration-dotted underline-offset-2" data-term={k}>
                {children}
            </span>
        </Tooltip>
    );
}

/** A criterion or gate code (C6, G9) shown as its plain name, the code in the tooltip. */
export function CodeName({ code, names }: { code: string; names: Record<string, string> }) {
    return (
        <Tooltip content={<span className="block max-w-xs text-xs">{codeDefinition(code, names[code])}</span>}>
            <span tabIndex={0} className="cursor-help underline decoration-zinc-400 decoration-dotted underline-offset-2" data-code={code}>
                {names[code] ?? code}
            </span>
        </Tooltip>
    );
}

/** A list of codes as plain names: "HTML validity and SEO basics". */
export function CodeNames({ codes, names }: { codes: string[]; names: Record<string, string> }) {
    return (
        <>
            {codes.map((c, i) => (
                <span key={c}>
                    {i > 0 && (i === codes.length - 1 ? ' and ' : ', ')}
                    <CodeName code={c} names={names} />
                </span>
            ))}
        </>
    );
}
