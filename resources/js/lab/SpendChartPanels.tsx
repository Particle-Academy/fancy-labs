import { EChart, registerAll } from '@particle-academy/fancy-echarts';
import { useEffect, useState } from 'react';
import { burnOption, spendOverTimeOption, type BurnBudget, type SpendSeries } from './spendCharts';

/**
 * The Spend page's two charts. Drawn only once mounted in the browser: ECharts
 * needs a canvas, and the server render keeps the same box so the page does
 * not jump. Light or dark follows the page's own `dark` class.
 */
let registered = false;

function useChartMode(): { ready: boolean; mode: 'light' | 'dark' } {
    const [state, setState] = useState<{ ready: boolean; mode: 'light' | 'dark' }>({ ready: false, mode: 'light' });
    useEffect(() => {
        if (!registered) {
            registerAll();
            registered = true;
        }
        setState({ ready: true, mode: document.documentElement.classList.contains('dark') ? 'dark' : 'light' });
    }, []);

    return state;
}

export function SpendOverTimeChart({ series, by }: { series: SpendSeries; by: 'kind' | 'model' }) {
    const { ready, mode } = useChartMode();

    return (
        <div className="h-72" data-testid={`spend-chart-${by}`}>
            {ready && <EChart option={spendOverTimeOption(series, by, mode)} style={{ height: '100%', width: '100%' }} />}
        </div>
    );
}

export function BurnChart({ budgets }: { budgets: BurnBudget[] }) {
    const { ready, mode } = useChartMode();
    const rows = budgets.filter((b) => b.archived_at === null).length;

    return (
        <div style={{ height: Math.max(140, 60 + rows * 36) }} data-testid="spend-chart-burn">
            {ready && <EChart option={burnOption(budgets, mode)} style={{ height: '100%', width: '100%' }} />}
        </div>
    );
}
