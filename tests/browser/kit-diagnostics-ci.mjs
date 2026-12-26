// Run both actual-browser regression fixtures with the SDK's existing browser.
import assert from 'node:assert/strict';
import { existsSync, mkdirSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, isAbsolute, join, resolve } from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const project = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const playwright = process.argv[2] ?? join(project, 'vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs');
assert.ok(isAbsolute(playwright) && existsSync(playwright), 'The existing pinned Playwright module is required.');
const timeout = Number(process.env.FLABS_TEST_KIT_BROWSER_TIMEOUT_MS ?? 180000);
assert.ok(Number.isSafeInteger(timeout) && timeout > 0 && timeout <= 2147483647, 'Configure a positive FLABS_TEST_KIT_BROWSER_TIMEOUT_MS within the native timer range.');
const output = process.argv[3] ?? mkdtempSync(join(tmpdir(), 'flabs-kit-diagnostics-'));
assert.ok(isAbsolute(output));
if (process.argv[3]) { assert.equal(existsSync(output), false); mkdirSync(output); }
for (const name of ['kit-inspector-diagnostics', 'kit-island-ready']) {
    const child = spawnSync(process.execPath, [join(project, 'tests/browser', name + '.mjs'), playwright, join(output, name)],
        { cwd: project, env: process.env, stdio: 'inherit', windowsHide: true, timeout });
    if (child.error) throw child.error;
    assert.equal(child.status, 0, `${name} failed with ${child.status ?? child.signal}; evidence: ${output}`);
}
console.log(JSON.stringify({ inspector_checks: 15, actual_react_checks: 5, output, paid_calls: 0, live_operations: 0 }));
