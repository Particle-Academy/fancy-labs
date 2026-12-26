import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { readFileSync } from 'node:fs';
import { recordExchanges } from '../../lanes/node/exchanges.mjs';

const slow = (path, ms) => ({ path, json: () => new Promise((r) => setTimeout(() => r({ ok: true }), ms)) });
const describe = async (response) => (response.path.startsWith('/lab/') ? { path: response.path, body: await response.json() } : null);

test('a reply the page already acted on is recorded once settled', async () => {
  const page = new EventEmitter();
  const { exchanges, settled } = recordExchanges(page, describe);
  page.emit('response', slow('/lab/send', 60));
  page.emit('response', slow('/assets/app.js', 0));
  assert.deepEqual(exchanges, [], 'the body is still being read');
  await settled();
  assert.deepEqual(exchanges, [{ path: '/lab/send', body: { ok: true } }]);
});

test('settled covers replies that arrived after an earlier settle', async () => {
  const page = new EventEmitter();
  const { exchanges, settled } = recordExchanges(page, describe);
  page.emit('response', slow('/lab/one', 5));
  await settled();
  page.emit('response', slow('/lab/two', 20));
  await settled();
  assert.deepEqual(exchanges.map((x) => x.path), ['/lab/one', '/lab/two']);
});

// Every read of a recorded reply has to wait first, or the race is back.
for (const lane of ['sign', 'passkeys']) {
  test(`the ${lane} driver waits before each read of its replies`, () => {
    const lines = readFileSync(new URL(`../../lanes/${lane}/driver.mjs`, import.meta.url), 'utf8').split(/\r?\n/);
    const reads = lines.map((line, i) => [line, i]).filter(([line]) => /\w\.exchanges\.(?:filter|find|some|map)\(/.test(line));
    assert.ok(reads.length > 0);
    for (const [line, i] of reads) {
      const before = lines.slice(Math.max(0, i - 6), i + 1).join('\n');
      assert.match(before, /await \w+\.settled\(\)/, `line ${i + 1} reads without waiting: ${line.trim()}`);
    }
  });
}
