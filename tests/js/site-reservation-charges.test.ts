import assert from 'node:assert/strict';
import test from 'node:test';
import { siteReservationChargeLines } from '../../resources/js/lab/siteReservationChargeText.ts';

test('provider errors are labelled as reservation charges, separately from missing usage', () => {
    assert.deepEqual(siteReservationChargeLines({ provider_error_usd: 0.2, unknown_usage_usd: 0.03 }), [
        'Charged at reservation (provider error): $0.200000',
        'Charged at reservation (usage unavailable): $0.030000',
    ]);
});

test('no charge is invented for older responses, pending-only calls or invalid amounts', () => {
    for (const value of [undefined, { provider_error_usd: 0, unknown_usage_usd: 0 }, { provider_error_usd: NaN, unknown_usage_usd: -1 }]) {
        assert.deepEqual(siteReservationChargeLines(value), []);
    }
});

test('a maximum charge after early reading stop has its own reason', () => {
    assert.deepEqual(siteReservationChargeLines({ provider_error_usd: 0, unknown_usage_usd: 0, reading_stopped_usd: 0.04 }), [
        'Charged at reservation (reading stopped): $0.040000',
    ]);
});
