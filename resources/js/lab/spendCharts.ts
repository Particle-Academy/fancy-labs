/**
 * The Spend page's charts, as plain ECharts option objects, so their shape is
 * tested without a browser (tests/js/spend-charts.test.ts); SpendCharts hands
 * them to fancy-echarts.
 *
 * Colour: the dataviz reference categorical palette, assigned in a FIXED order
 * to series sorted by total spend, so the biggest spender is always slot 1.
 * Seven slots at most; the rest fold into "Other" (neutral gray), never a
 * generated eighth hue. Light and dark are separate validated steps, not a flip.
 */

export type SpendSeries = { days: string[]; by_kind: Record<string, number[]>; by_model: Record<string, number[]> };
export type BurnBudget = { id: number; name: string; cap_usd: number; spent_usd: number; pending_usd: number; archived_at: string | null; period_label: string };

const LIGHT = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6'];
const DARK = ['#3987e5', '#d95926', '#199e70', '#c98500', '#d55181', '#0ca30c', '#9085e9'];
const OTHER = { light: '#b5b4ad', dark: '#6b6a64' };
const SURFACE = { light: '#fcfcfb', dark: '#1a1a19' };
const INK = { light: { primary: '#0b0b0b', secondary: '#52514e', grid: '#e7e6e2' }, dark: { primary: '#f0efec', secondary: '#c3c2b7', grid: '#383835' } };

export const MAX_SLOTS = LIGHT.length;

type Mode = 'light' | 'dark';

const usd = (v: number) => `$${v.toFixed(v < 1 ? 4 : 2)}`;
const sum = (xs: number[]) => xs.reduce((a, b) => a + b, 0);

/** Series sorted by total spend, biggest first; past seven, one "Other". */
export function rankSeries(by: Record<string, number[]>, length: number): { name: string; data: number[]; other: boolean }[] {
    const ranked = Object.entries(by)
        .map(([name, data]) => ({ name, data, total: sum(data) }))
        .filter((s) => s.total > 0)
        .sort((a, b) => b.total - a.total || a.name.localeCompare(b.name));
    const kept = ranked.slice(0, MAX_SLOTS).map((s) => ({ name: s.name, data: s.data, other: false }));
    const rest = ranked.slice(MAX_SLOTS);
    if (rest.length > 0) {
        const data = Array.from({ length }, (_, i) => Math.round(sum(rest.map((s) => s.data[i] ?? 0)) * 10000) / 10000);
        kept.push({ name: `Other (${rest.length})`, data, other: true });
    }

    return kept;
}

function axisStyle(mode: Mode) {
    const ink = INK[mode];

    return {
        axisLine: { lineStyle: { color: ink.grid } },
        axisTick: { show: false },
        axisLabel: { color: ink.secondary },
        splitLine: { lineStyle: { color: ink.grid } },
    };
}

/** Stacked daily bars: what was spent each day, by kind or by model. */
export function spendOverTimeOption(series: SpendSeries, by: 'kind' | 'model', mode: Mode = 'light') {
    const palette = mode === 'dark' ? DARK : LIGHT;
    const ranked = rankSeries(by === 'kind' ? series.by_kind : series.by_model, series.days.length);
    let slot = 0;

    return {
        backgroundColor: 'transparent',
        textStyle: { color: INK[mode].primary },
        tooltip: { trigger: 'axis' as const, axisPointer: { type: 'shadow' as const }, valueFormatter: (v: unknown) => usd(Number(v)) },
        legend: { type: 'scroll' as const, top: 0, textStyle: { color: INK[mode].secondary } },
        grid: { left: 56, right: 16, top: 36, bottom: 28 },
        xAxis: { type: 'category' as const, data: series.days.map((d) => d.slice(5)), ...axisStyle(mode), splitLine: { show: false } },
        yAxis: { type: 'value' as const, name: 'USD', nameTextStyle: { color: INK[mode].secondary }, ...axisStyle(mode), axisLabel: { color: INK[mode].secondary, formatter: (v: number) => `$${v}` } },
        series: ranked.map((s) => ({
            name: s.name,
            type: 'bar' as const,
            stack: 'spend',
            barMaxWidth: 18,
            data: s.data,
            itemStyle: { color: s.other ? OTHER[mode] : palette[slot++], borderColor: SURFACE[mode], borderWidth: 1 },
            emphasis: { focus: 'series' as const },
        })),
    };
}

/** One bar per active budget, in USD: spent, reserved, and what is left of the cap. */
export function burnOption(budgets: BurnBudget[], mode: Mode = 'light') {
    const palette = mode === 'dark' ? DARK : LIGHT;
    const active = budgets.filter((b) => b.archived_at === null);
    const names = active.map((b) => `${b.name} (${b.period_label})`);
    const bar = (name: string, color: string, data: number[]) => ({
        name,
        type: 'bar' as const,
        stack: 'burn',
        barMaxWidth: 22,
        data,
        itemStyle: { color, borderColor: SURFACE[mode], borderWidth: 1 },
    });

    return {
        backgroundColor: 'transparent',
        textStyle: { color: INK[mode].primary },
        tooltip: { trigger: 'axis' as const, axisPointer: { type: 'shadow' as const }, valueFormatter: (v: unknown) => usd(Number(v)) },
        legend: { top: 0, textStyle: { color: INK[mode].secondary } },
        grid: { left: 8, right: 24, top: 36, bottom: 24, containLabel: true },
        xAxis: { type: 'value' as const, name: 'USD', ...axisStyle(mode), axisLabel: { color: INK[mode].secondary, formatter: (v: number) => `$${v}` } },
        yAxis: { type: 'category' as const, data: names, inverse: true, ...axisStyle(mode), splitLine: { show: false } },
        series: [
            bar('Spent', palette[0], active.map((b) => round(b.spent_usd))),
            bar('Reserved', palette[1], active.map((b) => round(b.pending_usd))),
            bar('Left of the cap', OTHER[mode], active.map((b) => round(Math.max(0, b.cap_usd - b.spent_usd - b.pending_usd)))),
        ],
    };
}

const round = (v: number) => Math.round(v * 10000) / 10000;
