import { Badge, Callout } from '@particle-academy/react-fancy';
import type { LaneReport } from './types';

const money = (value: number | null | undefined) =>
    typeof value === 'number' && Number.isFinite(value) ? `$${value.toFixed(4)}` : 'unpriced';

/** The same verdict, defects and full captures the site reviewer received. */
export function SiteEvidence({ report, laneId, control }: { report: LaneReport; laneId: number; control: string | null }) {
    const review = report.site;
    const captures = report.captures ?? [];

    return (
        <div className="space-y-4" data-testid="site-evidence" id={`site-evidence-${laneId}`}>
            {control && (
                <p className="text-xs text-zinc-500">
                    {control === 'premium'
                        ? "The premium control sets Charlotte's target: its running average by the same judge is what a professional builder page must match."
                        : control === 'plain'
                          ? 'The plain control carries the facts with no design. Its visual score must fall below the premium control.'
                          : 'This control contains one deliberate defect. The reviewer must identify it.'}
                </p>
            )}
            {!review || !review.judged ? (
                <Callout color="amber" data-testid="site-not-judged">
                    <strong>Professional review: not judged.</strong> {review?.not_judged_because ?? 'No site review is available.'}
                </Callout>
            ) : (
                <div className="space-y-2" data-testid="site-verdict">
                    <div className="flex flex-wrap items-center gap-2">
                        {review.reference_target ? (
                            <Badge
                                color={review.reference_target.meets === true ? 'green' : review.reference_target.meets === false ? 'red' : 'amber'}
                                variant="soft"
                                data-testid="site-target-verdict"
                            >
                                {typeof review.score === 'number' ? review.score.toFixed(1) : '?'} / 100 ·{' '}
                                {review.reference_target.meets === true
                                    ? 'professional: matches the premium reference'
                                    : review.reference_target.meets === false
                                      ? 'below the premium reference'
                                      : 'not compared: no target yet'}
                            </Badge>
                        ) : (
                            <Badge color={review.professional ? 'green' : 'red'} variant="soft">
                                {typeof review.score === 'number' ? review.score.toFixed(1) : '?'} / 100 ·{' '}
                                {review.professional ? 'meets the bar' : 'below the bar'}
                            </Badge>
                        )}
                        {review.gates_hit.map((gate) => (
                            <Badge key={gate} color="red" variant="solid">gate: {gate.replaceAll('_', ' ')}</Badge>
                        ))}
                    </div>
                    <div className="flex flex-wrap gap-1.5">
                        {Object.entries(review.dimensions).map(([dimension, score]) => (
                            <Badge key={dimension} color={score >= 80 ? 'zinc' : 'amber'} variant="soft">
                                {dimension.replaceAll('_', ' ')} {score}
                            </Badge>
                        ))}
                    </div>
                    {review.reference_target && (
                        <p className="text-xs text-zinc-500" data-testid="site-target">
                            {review.reference_target.label}
                            {review.reference_target.measured
                                ? ` · ${review.reference_target.samples} judgment${review.reference_target.samples === 1 ? '' : 's'} of ${review.reference_target.reference} by ${review.reference_target.review_model}, from run ${[...new Set(review.reference_target.source.map((s) => s.run))].join(', ')}`
                                : ` · ${review.reference_target.why_unmeasured ?? ''}`}
                            {review.reference_target.read_now ? ' · compared with today\'s target' : ''}
                            {' · '}
                            {review.professional ? 'also meets' : 'below'} the fixed 85 / 80 / 80 anchor bar
                        </p>
                    )}
                    <p className="text-sm text-zinc-700 dark:text-zinc-300">{review.summary}</p>
                    {review.defects.length > 0 && (
                        <ul className="list-disc space-y-1 pl-5 text-sm">
                            {review.defects.map((defect, index) => (
                                <li key={index}>
                                    <span className={defect.severity === 'minor' ? 'text-zinc-500' : 'font-medium text-red-700 dark:text-red-400'}>
                                        [{defect.severity}]
                                    </span>{' '}
                                    {defect.location}: {defect.description}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
            {review && (
                <div className="space-y-1 text-xs text-zinc-500" data-testid="site-cost">
                    <p>Build {money(review.build_cost)}{review.build_model ? ` (${review.build_model})` : ' (control)'} · review {money(review.review_cost)} ({review.review_model})</p>
                    <p>Session {money(review.session_cost)} · cap {typeof review.session_limit === 'number' ? money(review.session_limit) : 'unavailable'} · outstanding reservations {money(review.pending_cost)}</p>
                </div>
            )}
            {(report.checks?.length ?? 0) > 0 && (
                <div>
                    <p className="mb-1 text-xs uppercase tracking-wide text-zinc-500">Page checks</p>
                    <ul className="list-disc space-y-1 pl-5 text-sm">
                        {report.checks!.map((check, index) => (
                            <li key={index} className={check.severity === 'error' ? 'text-red-700 dark:text-red-400' : 'text-zinc-500'}>
                                {check.message}{check.node ? ` (${check.node})` : ''}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            <div>
                <p className="mb-2 text-xs uppercase tracking-wide text-zinc-500">Page captures</p>
                {captures.length === 0 && <p className="text-sm text-zinc-500">No captured images are available.</p>}
                <div className="grid gap-3 md:grid-cols-3">
                    {captures.filter((capture) => [375, 768, 1280].includes(capture.width)).map((capture) => {
                        // Construct a host path from bounded handles; a stored report cannot supply an external URL.
                        const url = `/lab/sites/${laneId}/captures/${capture.width}`;
                        const measured = review?.measured?.[capture.width];
                        return (
                            <figure key={capture.width} className="min-w-0 space-y-2 rounded border p-2">
                                <figcaption className="text-xs text-zinc-500">
                                    <a href={url} target="_blank" rel="noreferrer" className="font-medium text-teal-700 underline dark:text-teal-300">
                                        Open {capture.width} px capture
                                    </a>
                                    {measured && <p>Content {measured.scrollWidth} px · full height {capture.height} px</p>}
                                </figcaption>
                                <div className="max-h-96 overflow-auto rounded bg-zinc-100 dark:bg-zinc-900">
                                    <img src={url} alt={`Complete page at ${capture.width} CSS pixels`} width={capture.captured_width} height={capture.height} loading="lazy" className="h-auto w-full" />
                                </div>
                            </figure>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}
