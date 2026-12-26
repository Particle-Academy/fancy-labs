/**
 * The judging page's run-history charts, as plain ECharts option objects
 * (owner, 2026-11-15: each judge's reliability per calibration over time,
 * against the pass lines, plus spend per calibration).
 *
 * Pure, so the shape is tested without a browser (tests/js/calibration-chart.test.ts);
 * CalibrationHistoryChart hands these to fancy-echarts.
 */

type Metric = { agreement: number | null; detection: number | null };
export type ChartCalibration = {
    id: number;
    created_at: string;
    state: string;
    thresholds: { agreement: number; repeat_sd: number; detection: number; false_drop: number };
    own_spent_usd: number;
    judge_names: Record<string, string>;
    metrics: Record<string, Record<string, Metric>>;
};

type MarkLine = { silent: boolean; symbol: string; lineStyle: Record<string, unknown>; label: Record<string, unknown>; data: { name: string; yAxis: number }[] };
type LineSeries = { name: string; type: 'line'; data: (number | null)[]; connectNulls: boolean; lineStyle?: Record<string, unknown>; markLine?: MarkLine };

const label = (c: ChartCalibration) => `Calibration ${c.id}`;
const oldestFirst = (cals: ChartCalibration[]) => [...cals].sort((a, b) => a.id - b.id);
const hasMetrics = (c: ChartCalibration) =>
    Object.values(c.metrics ?? {}).some((byC) => Object.values(byC).some((m) => m.agreement !== null || m.detection !== null));

function passLine(name: string, value: number, color: string): MarkLine {
    return { silent: true, symbol: 'none', lineStyle: { type: 'dashed', color }, label: { formatter: name, position: 'insideEndTop' }, data: [{ name, yAxis: value }] };
}

export function reliabilityOption(cals: ChartCalibration[], criteria: Record<string, string>) {
    const measured = oldestFirst(cals).filter(hasMetrics);
    const judges = new Map<string, string>();
    const crits = new Set<string>();
    for (const c of measured) {
        for (const [judge, byC] of Object.entries(c.metrics)) {
            judges.set(judge, c.judge_names[judge] ?? judge);
            Object.keys(byC).forEach((k) => crits.add(k));
        }
    }
    const several = crits.size > 1;
    const latest = measured[measured.length - 1]?.thresholds;
    const series: LineSeries[] = [];
    for (const [judge, name] of [...judges.entries()].sort((a, b) => a[1].localeCompare(b[1]))) {
        for (const crit of crits) {
            const who = several ? `${name}, ${criteria[crit] ?? crit}` : name;
            series.push({ name: `${who}: agreement`, type: 'line', connectNulls: true, data: measured.map((c) => c.metrics[judge]?.[crit]?.agreement ?? null) });
            series.push({ name: `${who}: detection`, type: 'line', connectNulls: true, lineStyle: { type: 'dotted' }, data: measured.map((c) => c.metrics[judge]?.[crit]?.detection ?? null) });
        }
    }
    // The pass lines ride on the first agreement and first detection series.
    if (latest) {
        const firstAgreement = series.find((s) => s.name.endsWith(': agreement'));
        const firstDetection = series.find((s) => s.name.endsWith(': detection'));
        if (firstAgreement) firstAgreement.markLine = passLine('Agreement pass line', latest.agreement, '#16a34a');
        if (firstDetection) firstDetection.markLine = passLine('Detection pass line', latest.detection, '#7c3aed');
    }

    return {
        tooltip: { trigger: 'axis' as const, valueFormatter: (v: unknown) => (typeof v === 'number' ? v.toFixed(2) : '-') },
        legend: { type: 'scroll' as const, bottom: 0 },
        grid: { left: 40, right: 24, top: 24, bottom: 56 },
        xAxis: { type: 'category' as const, data: measured.map(label) },
        yAxis: { type: 'value' as const, min: 0, max: 1, name: 'score (1 = perfect)' },
        series,
    };
}

export function spendOption(cals: ChartCalibration[]) {
    const all = oldestFirst(cals);

    return {
        tooltip: { trigger: 'axis' as const, valueFormatter: (v: unknown) => (typeof v === 'number' ? `$${v.toFixed(2)}` : '-') },
        grid: { left: 48, right: 24, top: 24, bottom: 32 },
        xAxis: { type: 'category' as const, data: all.map(label) },
        yAxis: { type: 'value' as const, name: 'US dollars' },
        series: [{ name: 'Spent', type: 'bar' as const, data: all.map((c) => Math.round(c.own_spent_usd * 100) / 100), itemStyle: { color: '#d97706' } }],
    };
}
