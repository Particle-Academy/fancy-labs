import { Badge, Tooltip } from '@particle-academy/react-fancy';
import { CodeNames } from '@/components/Term';

/**
 * A scoring point's automatic checks, read against what was done to the site
 * (App\Lab\Judging\GateReadings): a planted flaw that its check caught is the
 * EXPECTED result and reads green; only a surprise is flagged. The note says
 * why, one hover away.
 */
export type GateReadingData = { tone: string; label: string; note: string; caught: boolean | null; inherited: string[]; unexpected: string[] };

type BadgeColor = 'green' | 'amber' | 'red' | 'zinc';
const color = (t: string): BadgeColor => (['green', 'amber', 'red', 'zinc'].includes(t) ? (t as BadgeColor) : 'zinc');

export function GateReading({ reading, gateNames }: { reading: GateReadingData; gateNames: Record<string, string> }) {
    return (
        <Tooltip content={<span className="block max-w-xs text-xs">{reading.note}</span>}>
            <span tabIndex={0} className="inline-flex cursor-help flex-wrap items-center gap-1" data-reading={reading.tone}>
                <Badge color={color(reading.tone)} variant="soft" size="sm">
                    {reading.label}
                </Badge>
                {reading.inherited.length > 0 && (
                    <span className="text-zinc-500">
                        (<CodeNames codes={reading.inherited} names={gateNames} /> fail on the clean site too)
                    </span>
                )}
            </span>
        </Tooltip>
    );
}

/** The one-line note that goes above a table of scoring points. */
export const GATE_NOTE =
    'Most of these sites have a flaw planted on purpose, so a failed automatic check can be exactly the expected result: green means the checks behaved as expected, and only a surprise is flagged.';
