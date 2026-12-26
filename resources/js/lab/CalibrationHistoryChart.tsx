import { EChart, registerAll } from '@particle-academy/fancy-echarts';
import { Card } from '@particle-academy/react-fancy';
import { useEffect, useState } from 'react';
import { Term } from '@/components/Term';
import { reliabilityOption, spendOption, type ChartCalibration } from './calibrationChart';

/**
 * The judging page's run history (owner, 2026-11-15): each judge's reliability
 * per calibration against the pass lines, and what each calibration spent.
 *
 * Drawn only once mounted in the browser: ECharts needs a canvas, and the
 * server render keeps the same box so the page does not jump.
 */
let registered = false;

export function CalibrationHistoryChart({ calibrations, criteria }: { calibrations: ChartCalibration[]; criteria: Record<string, string> }) {
    const [ready, setReady] = useState(false);
    useEffect(() => {
        if (!registered) {
            registerAll();
            registered = true;
        }
        setReady(true);
    }, []);

    if (calibrations.length === 0) {
        return null;
    }

    return (
        <Card className="mb-4" data-testid="calibration-history">
            <div className="grid gap-4 p-4 lg:grid-cols-3">
                <div className="lg:col-span-2">
                    <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">How reliable each judge was, calibration by calibration</h2>
                    <p className="mb-2 text-xs text-zinc-500">
                        Solid lines are <Term k="agreement">agreement with the reference panel</Term>, dotted lines are{' '}
                        <Term k="detection">how often a judge noticed a planted flaw</Term>. A judge takes over only when both are above their dashed pass
                        lines (and it passes the other checks in the card details).
                    </p>
                    <div className="h-72" data-testid="calibration-history-reliability">
                        {ready && <EChart option={reliabilityOption(calibrations, criteria)} style={{ height: '100%', width: '100%' }} />}
                    </div>
                </div>
                <div>
                    <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">What each calibration spent</h2>
                    <p className="mb-2 text-xs text-zinc-500">Money booked while each one ran, under the owner&rsquo;s approved budget.</p>
                    <div className="h-72" data-testid="calibration-history-spend">
                        {ready && <EChart option={spendOption(calibrations)} style={{ height: '100%', width: '100%' }} />}
                    </div>
                </div>
            </div>
        </Card>
    );
}
