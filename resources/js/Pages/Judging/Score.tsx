import { Head, Link } from '@inertiajs/react';
import { Badge, Callout, Card, CodeView } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/**
 * One judge call's transcript: the prompt (re-rendered from the stored inputs
 * and checked against the recorded hash, because only the hash is stored), the
 * images it attached, and what came back -- score, rationale, cited evidence,
 * item verdicts, and the raw answer when it was rejected.
 */

type Score = {
    id: number;
    pass_id: number;
    point_id: number;
    target_round: number;
    unit: string;
    criterion: string;
    rubric: string;
    judge: string;
    model: string;
    model_returned: string | null;
    provider: string;
    family: string;
    template: string;
    prompt_hash: string;
    repeat: number;
    score: number | null;
    rationale: string | null;
    evidence: unknown;
    items: unknown;
    raw_answer: unknown;
    error: string | null;
    input_tokens: number | null;
    output_tokens: number | null;
    cache_read_tokens: number | null;
    cache_write_tokens: number | null;
    cost_usd: number | null;
    latency_ms: number | null;
    temperature: number | null;
    max_tokens: number | null;
    harness_version: string | null;
    input_artifact_hashes: Record<string, string>;
    started_at: string | null;
    finished_at: string | null;
    prompt: { system: string | null; prompt: string | null; images: string[]; hash: string | null; matches: boolean; problem: string | null };
};

const json = (v: unknown) => JSON.stringify(v, null, 2);

export default function JudgingScore({ score: s }: { score: Score }) {
    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Score" value={s.error ? 'rejected' : String(s.score ?? '-')} tone={s.error ? 'red' : 'zinc'} />
                    <StickyStat label="Tokens in / out" value={`${s.input_tokens ?? '-'} / ${s.output_tokens ?? '-'}`} />
                    <StickyStat label="Cost" value={s.cost_usd === null ? '-' : `$${s.cost_usd.toFixed(5)}`} tone="amber" />
                    <StickyStat label="Latency" value={s.latency_ms === null ? '-' : `${s.latency_ms} ms`} />
                </>
            }
        >
            <Head title={`Score ${s.id}`} />
            <div className="mb-1 flex flex-wrap items-baseline gap-3">
                <h1 className="text-xl font-semibold text-zinc-900 dark:text-zinc-100">Score {s.id}</h1>
                <Link href={`/judging/points/${s.point_id}`} className="text-sm text-violet-600 hover:underline" id="score-back-to-point">
                    Point {s.point_id}, pass {s.pass_id}
                </Link>
            </div>
            <PageIntro className="mb-2" />
            <p className="mb-4 text-sm text-zinc-500">
                <span className="font-mono">{s.criterion}</span> on <span className="font-mono">{s.unit}</span>, rubric {s.rubric}, target round {s.target_round}, repeat{' '}
                {s.repeat}. Judge <span className="font-mono">{s.judge}</span> ({s.provider} {s.model}
                {s.model_returned && s.model_returned !== s.model ? `, answered as ${s.model_returned}` : ''}, family {s.family}), temperature {s.temperature ?? 'default'},
                max tokens {s.max_tokens ?? '-'}, harness {s.harness_version ?? '-'}. {s.started_at} to {s.finished_at}.
            </p>

            <div className="grid gap-4 lg:grid-cols-2">
                <Card data-testid="score-prompt">
                    <div className="space-y-2 p-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="font-semibold">What was asked</h2>
                            <Badge color={s.prompt.matches ? 'green' : 'red'} variant="soft" size="sm" data-prompt-matches={s.prompt.matches ? 'true' : 'false'}>
                                {s.prompt.matches ? 'hash matches the recorded call' : 'hash does not match'}
                            </Badge>
                            <span className="font-mono text-[11px] text-zinc-500">
                                {s.template} {s.prompt_hash.slice(0, 16)}
                            </span>
                        </div>
                        {s.prompt.problem && <Callout color="amber">{s.prompt.problem}</Callout>}
                        {s.prompt.system !== null && (
                            <>
                                <div className="text-xs uppercase tracking-wide text-zinc-500">System</div>
                                <CodeView value={s.prompt.system} readOnly language="plaintext" minHeight={60} maxHeight={240} />
                            </>
                        )}
                        {s.prompt.prompt !== null && (
                            <>
                                <div className="text-xs uppercase tracking-wide text-zinc-500">Prompt</div>
                                <CodeView value={s.prompt.prompt} readOnly language="plaintext" minHeight={120} maxHeight={640} />
                            </>
                        )}
                        <div className="text-xs text-zinc-500">
                            Images attached: <span className="font-mono">{s.prompt.images.join(', ') || 'none'}</span>
                        </div>
                    </div>
                </Card>
                <Card data-testid="score-answer">
                    <div className="space-y-2 p-4">
                        <h2 className="font-semibold">What came back</h2>
                        {s.error && <Callout color="red">{s.error}</Callout>}
                        {s.rationale && (
                            <>
                                <div className="text-xs uppercase tracking-wide text-zinc-500">Rationale</div>
                                <p className="whitespace-pre-wrap text-sm">{s.rationale}</p>
                            </>
                        )}
                        <div className="text-xs uppercase tracking-wide text-zinc-500">Evidence cited</div>
                        <CodeView value={json(s.evidence)} readOnly language="plaintext" minHeight={40} maxHeight={240} />
                        <div className="text-xs uppercase tracking-wide text-zinc-500">Item verdicts</div>
                        <CodeView value={json(s.items)} readOnly language="plaintext" minHeight={40} maxHeight={240} />
                        {s.raw_answer !== null && (
                            <>
                                <div className="text-xs uppercase tracking-wide text-zinc-500">Raw answer (kept because it was rejected)</div>
                                <CodeView value={json(s.raw_answer)} readOnly language="plaintext" minHeight={40} maxHeight={320} />
                            </>
                        )}
                        <div className="text-xs text-zinc-500">
                            Cache read {s.cache_read_tokens ?? '-'}, cache write {s.cache_write_tokens ?? '-'} tokens.
                        </div>
                        <div className="text-xs uppercase tracking-wide text-zinc-500">Input artifact hashes</div>
                        <CodeView value={json(s.input_artifact_hashes)} readOnly language="plaintext" minHeight={40} maxHeight={200} />
                    </div>
                </Card>
            </div>
        </LabChrome>
    );
}
