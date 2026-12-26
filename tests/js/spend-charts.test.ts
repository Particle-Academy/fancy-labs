import assert from 'node:assert/strict';
import test from 'node:test';
import { MAX_SLOTS, burnOption, rankSeries, spendOverTimeOption, type SpendSeries } from '../../resources/js/lab/spendCharts.ts';

const series: SpendSeries = {
    days: ['2026-11-14', '2026-11-15'],
    by_kind: { charlotte: [1, 2], critic: [0.01, 0], judging: [0, 5], unused: [0, 0] },
    by_model: { 'claude-opus-5-5': [1, 1], 'claude-haiku-5-5': [0.01, 0] },
};

test('series are ranked by total spend, biggest first, and empty ones are dropped', () => {
    assert.deepEqual(rankSeries(series.by_kind, 2).map((s) => s.name), ['judging', 'charlotte', 'critic']);
});

test('past seven series the rest fold into one Other, never an eighth hue', () => {
    const many: Record<string, number[]> = {};
    for (let i = 0; i < 10; i++) many[`k${i}`] = [10 - i];
    const ranked = rankSeries(many, 1);
    assert.equal(ranked.length, MAX_SLOTS + 1);
    assert.equal(ranked[MAX_SLOTS].name, 'Other (3)');
    assert.deepEqual(ranked[MAX_SLOTS].data, [3 + 2 + 1]);
    const option = spendOverTimeOption({ days: ['2026-11-15'], by_kind: many, by_model: {} }, 'kind');
    const colors = option.series.map((s) => s.itemStyle.color);
    assert.equal(new Set(colors.slice(0, MAX_SLOTS)).size, MAX_SLOTS);
});

test('the spend chart is one stacked USD axis over the days, colour following rank', () => {
    const o = spendOverTimeOption(series, 'kind');
    assert.deepEqual(o.xAxis.data, ['11-14', '11-15']);
    assert.ok(o.series.every((s) => s.stack === 'spend' && s.type === 'bar'));
    assert.equal(o.series[0].name, 'judging');
    assert.equal(o.series[0].itemStyle.color, '#2a78d6');
    assert.equal(spendOverTimeOption(series, 'kind', 'dark').series[0].itemStyle.color, '#3987e5');
});

test('the burn chart shows spent, reserved and what is left, for active budgets only', () => {
    const o = burnOption([
        { id: 1, name: 'Charlotte quality', cap_usd: 10, spent_usd: 6, pending_usd: 1, archived_at: null, period_label: 'this month' },
        { id: 2, name: 'old', cap_usd: 5, spent_usd: 9, pending_usd: 0, archived_at: '2026-11-01', period_label: 'in total' },
        { id: 3, name: 'over', cap_usd: 1, spent_usd: 1.5, pending_usd: 0, archived_at: null, period_label: 'today' },
    ]);
    assert.deepEqual(o.yAxis.data, ['Charlotte quality (this month)', 'over (today)']);
    assert.deepEqual(o.series.map((s) => s.data), [[6, 1.5], [1, 0], [3, 0]]);
});
