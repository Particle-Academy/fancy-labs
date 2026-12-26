import assert from 'node:assert/strict';
import test from 'node:test';
import { reliabilityOption, spendOption, type ChartCalibration } from '../../resources/js/lab/calibrationChart.ts';

const thresholds = { agreement: 0.8, repeat_sd: 0.5, detection: 0.9, false_drop: 0.1 };
const m = (agreement: number | null, detection: number | null) => ({ agreement, detection });

const cals: ChartCalibration[] = [
    // Newest first, as the page receives them.
    { id: 8, created_at: '2026-11-12 20:00:00', state: 'finished', thresholds, own_spent_usd: 2.5, judge_names: { 'haiku-5-5': 'Haiku 5.5', 'opus-5-5': 'Opus 5.5' },
        metrics: { 'haiku-5-5': { C6: m(0.7, 0.875) }, 'opus-5-5': { C6: m(0.9, 0.5) } } },
    { id: 6, created_at: '2026-11-12 18:00:00', state: 'stopped', thresholds, own_spent_usd: 0.83, judge_names: { 'haiku-5-5': 'Haiku 5.5' }, metrics: {} },
    { id: 5, created_at: '2026-11-12 16:00:00', state: 'finished', thresholds, own_spent_usd: 3.54, judge_names: { 'haiku-5-5': 'Haiku 5.5', 'opus-5-5': 'Opus 5.5' },
        metrics: { 'haiku-5-5': { C6: m(0.79, 0.25) }, 'opus-5-5': { C6: m(0.58, 0.75) } } },
];

test('the reliability chart runs oldest to newest over the calibrations that measured something', () => {
    const o = reliabilityOption(cals, { C6: 'Content and copy' });
    assert.deepEqual(o.xAxis.data, ['Calibration 5', 'Calibration 8']);
});

test('each judge has an agreement line and a detection line, in plain names', () => {
    const o = reliabilityOption(cals, { C6: 'Content and copy' });
    const names = o.series.map((s) => s.name);
    assert.deepEqual(names, ['Haiku 5.5: agreement', 'Haiku 5.5: detection', 'Opus 5.5: agreement', 'Opus 5.5: detection']);
    assert.deepEqual(o.series[0].data, [0.79, 0.7]);
    assert.deepEqual(o.series[3].data, [0.75, 0.5]);
});

test('the pass lines are drawn at the thresholds a judge has to clear', () => {
    const o = reliabilityOption(cals, { C6: 'Content and copy' });
    const lines = o.series.flatMap((s) => (s.markLine?.data ?? []).map((d) => [d.name, d.yAxis]));
    assert.deepEqual(lines, [
        ['Agreement pass line', 0.8],
        ['Detection pass line', 0.9],
    ]);
});

test('a second criterion is named in each line', () => {
    const two: ChartCalibration[] = [{ ...cals[0], metrics: { 'haiku-5-5': { C6: m(0.7, 0.8), C3: m(0.5, 0.6) } } }];
    const names = reliabilityOption(two, { C6: 'Content and copy', C3: 'Layout' }).series.map((s) => s.name);
    assert.deepEqual(names, ['Haiku 5.5, Content and copy: agreement', 'Haiku 5.5, Content and copy: detection', 'Haiku 5.5, Layout: agreement', 'Haiku 5.5, Layout: detection']);
});

test('spend is drawn for every calibration, including the stopped ones', () => {
    const o = spendOption(cals);
    assert.deepEqual(o.xAxis.data, ['Calibration 5', 'Calibration 6', 'Calibration 8']);
    assert.deepEqual(o.series[0].data, [3.54, 0.83, 2.5]);
});
