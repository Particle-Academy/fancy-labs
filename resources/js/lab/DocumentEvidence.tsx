import { Badge, Callout } from '@particle-academy/react-fancy';
import { ArtifactViewer } from './ArtifactViewer';
import { DocumentPreview } from './DocumentPreview';

/**
 * What a documents lane produced, and the evidence it was judged on.
 *
 * Folded out of the document lab's run card, which is where this was first
 * written and where it worked: the reviewer's evidence, the document rendered
 * through our own reader, and the file itself. The lab's single-run path is
 * gone; this is the same evidence for a lane.
 *
 * Reads the report `DocRunReport::toArray()` stores on the lane.
 */

type Report = Record<string, unknown>;

/** A report field that should be a string, or null when it is not. */
const text = (report: Report, key: string): string | null => (typeof report[key] === 'string' ? (report[key] as string) : null);

/** Where a lane's document can be downloaded, or null when it wrote none. */
export function artifactUrl(report: Report): string | null {
    const name = text(report, 'artifact');
    const run = text(report, 'artifact_run');

    // Addressed by the lane's ARTIFACT DIRECTORY and the filename, both recorded
    // on the report. The filename alone is not an address: every run writes into
    // a directory of its own.
    return name && run ? `/lab/docs/artifact/${encodeURIComponent(run)}/${encodeURIComponent(name)}` : null;
}

/**
 * What a control is for, so its result is read against the right expectation.
 * The plain reference is SUPPOSED to read as plain; the premium one must not.
 */
const CONTROL_EXPECTATION: Record<string, string> = {
    premium: 'The premium reference must pass and carry presentation. If it does not, the checker is broken, not the builders.',
    plain: 'The plain reference must open cleanly and read as plain. If it reads the same as the premium one, the checker cannot tell them apart.',
};

/**
 * Rendered with the kit's own viewers from what OUR reader recovered — which
 * exercises the reader, and shows the document without downloading anything.
 */
function ReadBack({ report }: { report: Report }) {
    return (
        <DocumentPreview
            kind={text(report, 'kind') ?? ''}
            readBack={(report.read_back as Record<string, unknown> | null | undefined) ?? null}
            readBackError={text(report, 'read_back_error')}
        />
    );
}

type Rubric = {
    judged?: boolean;
    score?: number | null;
    professional?: boolean;
    dimensions?: Record<string, number>;
    gates_hit?: string[];
    defects?: { location: string; dimension: string; severity: string; description: string }[];
    summary?: string;
    not_judged_because?: string | null;
    build_model?: string;
    build_cost?: number | null;
    review_cost?: number | null;
};

const money = (v: number | null | undefined): string => (typeof v === 'number' ? `$${v.toFixed(4)}` : 'unpriced');

/**
 * The professional verdict: the rendered document judged against the rubric,
 * and what the build and the look cost. The bar is a score of 85 with visual
 * design and audience fit each at 80 or more.
 */
function ProfessionalVerdict({ rubric }: { rubric: Rubric }) {
    if (rubric.judged === false) {
        return (
            <Callout color="amber" data-testid="rubric-not-judged">
                <strong>Professional review: not judged.</strong> {rubric.not_judged_because}
            </Callout>
        );
    }
    const gates = rubric.gates_hit ?? [];
    const defects = rubric.defects ?? [];

    return (
        <div className="space-y-2" data-testid="rubric">
            <div className="flex flex-wrap items-center gap-2">
                <span className="text-xs uppercase tracking-wide text-zinc-500">Professional review</span>
                <Badge color={rubric.professional ? 'green' : 'red'} variant="soft">
                    {typeof rubric.score === 'number' ? rubric.score.toFixed(1) : '?'} / 100 · {rubric.professional ? 'meets the bar' : 'below the bar'}
                </Badge>
                {gates.map((g) => (
                    <Badge key={g} color="red" variant="solid">
                        gate: {g}
                    </Badge>
                ))}
                <span className="text-xs text-zinc-500">
                    build {money(rubric.build_cost)} ({rubric.build_model}) · review {money(rubric.review_cost)}
                </span>
            </div>
            {rubric.dimensions && (
                <div className="flex flex-wrap gap-1.5">
                    {Object.entries(rubric.dimensions).map(([k, v]) => (
                        <Badge key={k} color={v >= 80 ? 'zinc' : 'amber'} variant="soft">
                            {k.replace('_', ' ')} {v}
                        </Badge>
                    ))}
                </div>
            )}
            {rubric.summary && <p className="text-sm text-zinc-700 dark:text-zinc-300">{rubric.summary}</p>}
            {defects.length > 0 && (
                <ul className="list-disc space-y-0.5 pl-5 text-sm text-zinc-700 dark:text-zinc-300">
                    {defects.map((d, i) => (
                        <li key={i}>
                            <span className={d.severity === 'minor' ? 'text-zinc-500' : 'font-medium text-red-700 dark:text-red-400'}>[{d.severity}]</span>{' '}
                            {d.location}: {d.description}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

export function DocumentEvidence({ report, control, laneId }: { report: Report; control: string | null; laneId: number }) {
    const rubric = report.rubric && typeof report.rubric === 'object' ? (report.rubric as Rubric) : null;
    const observations = Array.isArray(report.observations) ? (report.observations as unknown[]).map(String) : [];
    const readAsPlain = report.read_as_plain === true;
    const download = artifactUrl(report);
    const hasReadBack = report.read_back !== undefined || report.read_back_error !== undefined;

    return (
        <div className="space-y-3" data-testid="document-evidence">
            {control !== null ? (
                <div className="space-y-1" data-testid={`control-${control}`}>
                    <Badge color={readAsPlain ? 'amber' : 'blue'} variant="soft">
                        {readAsPlain ? 'reads as plain' : 'carries presentation'}
                    </Badge>
                    {CONTROL_EXPECTATION[control] && <p className="text-xs text-zinc-500">{CONTROL_EXPECTATION[control]}</p>}
                </div>
            ) : (
                readAsPlain && (
                    <Callout color="red">
                        <strong>The document carries no presentation at all.</strong> It opened, and nothing in it was styled.
                    </Callout>
                )
            )}

            {rubric && <ProfessionalVerdict rubric={rubric} />}

            {observations.length > 0 && (
                <div>
                    {/* The same evidence the reviewer was given, not a summary. A
                        person checking a red verdict cannot judge it from less
                        than the judge saw. */}
                    <div className="text-xs uppercase tracking-wide text-zinc-500">What was found in the file</div>
                    <ul className="mt-1 list-disc space-y-0.5 pl-5 text-sm text-zinc-700 dark:text-zinc-300">
                        {observations.map((observation, i) => (
                            <li key={i}>{observation}</li>
                        ))}
                    </ul>
                </div>
            )}

            {download ? (
                // A verdict is an opinion; the file is evidence. Opened here, in
                // the kit's own viewers, rather than handed over to open elsewhere.
                <div>
                    <div className="mb-1 text-xs uppercase tracking-wide text-zinc-500">What this lane produced</div>
                    <ArtifactViewer
                        url={download}
                        filename={text(report, 'artifact') ?? 'document'}
                        idPrefix={`lane-${laneId}`}
                        readBack={hasReadBack ? <ReadBack report={report} /> : undefined}
                    />
                </div>
            ) : (
                hasReadBack && <ReadBack report={report} />
            )}
        </div>
    );
}
