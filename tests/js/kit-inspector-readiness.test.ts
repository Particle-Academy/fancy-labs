import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pageReadiness } from '../../lanes/node/kit-site/readiness.mjs';
import { diagnosticOptions } from '../../lanes/node/kit-site/diagnostics.mjs';

test('network idle and island readings start together, with their configured bounds', async () => {
    const calls: string[] = [];
    let finishNetwork: (() => void) | undefined;
    const page = {
        waitForLoadState(state: string, options: { timeout: number }) {
            calls.push(state);
            assert.equal(options.timeout, 70);
            return new Promise<void>(resolve => { finishNetwork = resolve; });
        },
        async evaluate() {
            calls.push('islands');
            assert.ok(finishNetwork);
            finishNetwork();
            return [{ type: 'Panel', width: 100, height: 50 }, { type: 'Hidden', width: 0, height: 0 }];
        },
    };
    const receipt = await pageReadiness(page, { expected: ['Panel'], hidden: ['Hidden'], options: diagnosticOptions({ network_idle_timeout_ms: 70, island_timeout_ms: 90, island_sample_ms: 10 }) });
    assert.deepEqual(calls, ['networkidle', 'islands', 'islands']);
    assert.equal(receipt.network_idle.limit_reached, false);
    assert.equal(receipt.islands.readings, 2);
});

test('only a real network idle TimeoutError becomes a recorded timeout', async () => {
    const reader = async () => [];
    const timeout = Object.assign(new Error('timed out'), { name: 'TimeoutError' });
    const result = await pageReadiness({ waitForLoadState: async () => { throw timeout; }, evaluate: reader }, { options: diagnosticOptions() });
    assert.equal(result.network_idle.limit_reached, true);
    assert.equal(result.network_idle.limit_ms, 15000);
    await assert.rejects(pageReadiness({ waitForLoadState: async () => { throw new Error('page closed'); }, evaluate: reader }, { options: diagnosticOptions() }), /page closed/);
});
