import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createDiagnostics, diagnosticOptions } from '../../lanes/node/kit-site/diagnostics.mjs';

test('Inspector diagnostic limits require positive safe integers', () => {
    const defaults = diagnosticOptions();
    for (const name of ['max_entries', 'max_text_chars', 'summary_entries', 'hydration_timeout_ms', 'validation_timeout_ms', 'network_idle_timeout_ms', 'island_timeout_ms', 'island_sample_ms']) {
        assert.ok(Number.isSafeInteger(defaults[name]) && defaults[name] > 0);
        for (const value of [0, -1, 1.5, NaN, Infinity, Number.MAX_SAFE_INTEGER + 1, '3', null]) {
            assert.throws(() => diagnosticOptions({ [name]: value }), /positive safe integer/);
        }
    }
});

test('collection bounds each channel before converting an omitted value', () => {
    const diagnostics = createDiagnostics({ max_entries: 1, max_text_chars: 5 });
    for (const channel of ['console', 'pageErrors', 'failed', 'offOrigin', 'dialogs']) {
        diagnostics.append(channel, 'abcdefgh');
        assert.doesNotThrow(() => diagnostics.append(channel, { toString() { throw new Error('Must never convert a dropped value'); } }));
        const snapshot = diagnostics.snapshot();
        assert.deepEqual(snapshot[channel], ['abcde']);
        assert.equal(snapshot.dropped[channel], 1);
        assert.equal(snapshot.text_truncated[channel], 3);
    }
    assert.throws(() => diagnostics.append('unknown', 'bad'), /Unknown/);
});

test('text truncation preserves UTF16 pairs and repairs malformed input explicitly', () => {
    const diagnostics = createDiagnostics({ max_text_chars: 3 });
    diagnostics.append('console', 'ab🧪z');
    diagnostics.append('console', '\ud800x');
    const snapshot = diagnostics.snapshot();
    assert.deepEqual(snapshot.console, ['ab', '�x']);
    assert.ok(snapshot.console.every((message) => message.isWellFormed()));
    assert.equal(snapshot.text_truncated.console, 3);
    assert.equal(snapshot.encoding_repaired.console, 1);
    snapshot.console.push('mutation');
    snapshot.dropped.console = 99;
    assert.deepEqual(diagnostics.snapshot().console, ['ab', '�x']);
    assert.equal(diagnostics.snapshot().dropped.console, 0);
});

test('automatic validation console errors require a measured matching POST422 first', () => {
    const diagnostics = createDiagnostics();
    const url = 'http://127.0.0.1:1234/forms/contact';
    const message = 'Failed to load resource: the server responded with a status of 422 (Unprocessable Content)';
    diagnostics.expectValidation(url);
    assert.equal(diagnostics.expectedConsole(url, message), false, 'Arbitrary matching console text is not an observed HTTP response.');
    assert.equal(diagnostics.expectedResponse(url + '-other', 'POST', 422), false);
    assert.equal(diagnostics.expectedResponse(url, 'GET', 422), false);
    assert.equal(diagnostics.expectedResponse(url, 'POST', 500), false);
    assert.equal(diagnostics.expectedConsole(url, message), false);
    assert.equal(diagnostics.expectedResponse(url, 'POST', 422), true);
    assert.equal(diagnostics.expectedConsole(url + '-other', message), false);
    assert.equal(diagnostics.expectedConsole(url, 'An unrelated script error'), false);
    assert.equal(diagnostics.expectedConsole(url, message), true);
    assert.equal(diagnostics.expectedConsole(url, message), false, 'One measured response cannot exempt additional console errors.');
    diagnostics.expectedResponse(url, 'POST', 422);
    diagnostics.clearValidation();
    assert.equal(diagnostics.expectedConsole(url, message), false);
});

test('expected validation remains evidence and cannot hide overflow or other failures', () => {
    const diagnostics = createDiagnostics({ max_entries: 1, summary_entries: 1 });
    diagnostics.append('failed', '422 contact', 'expected empty validation');
    assert.equal(diagnostics.finish({ pass: true, detail: 'healthy' }).pass, true);
    diagnostics.append('failed', '500 another endpoint');
    const failed = diagnostics.finish({ pass: true, detail: 'healthy' });
    assert.equal(failed.pass, false);
    assert.match(failed.detail, /1 unexpected/);
    assert.equal(failed.diagnostics.dropped.failed, 1);
    assert.deepEqual(failed.diagnostics.failed, ['422 contact']);
    assert.deepEqual(failed.diagnostics.expected.failed, [{ index: 0, reason: 'expected empty validation' }]);
    assert.equal(createDiagnostics().finish({ pass: false, detail: 'original refusal' }).pass, false);
});
