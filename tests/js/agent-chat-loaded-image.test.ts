import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { imageLoaded } from '../../lanes/agent-chat/loaded-image.mjs';

/** Playwright's waitForFunction contract: poll the predicate, reject at the timeout. */
const page = {
  async waitForFunction(predicate: (arg: string) => boolean, arg: string, { timeout }: { timeout: number }) {
    const end = Date.now() + timeout;
    while (!predicate(arg)) {
      if (Date.now() >= end) throw new Error(`Timeout ${timeout}ms exceeded.`);
      await new Promise((done) => setTimeout(done, 10));
    }
  },
};

type Img = { complete: boolean; naturalWidth: number };
const host = globalThis as unknown as { document?: unknown };

const show = (img: Img | null) => {
  host.document = { querySelector: (selector: string) => (selector === 'img.control' ? img : null) };
};

afterEach(() => {
  delete host.document;
});

test('waits for a picture that arrives later than the old half-second pause', async () => {
  const img = { complete: false, naturalWidth: 0 };
  show(img);
  setTimeout(() => Object.assign(img, { complete: true, naturalWidth: 1 }), 800);

  assert.equal(await imageLoaded(page, 'img.control', { timeout: 5_000 }), true);
});

test('still fails a picture the browser could not load', async () => {
  show({ complete: true, naturalWidth: 0 });

  assert.equal(await imageLoaded(page, 'img.control', { timeout: 100 }), false);
});

test('still fails a picture that never finishes loading', async () => {
  show({ complete: false, naturalWidth: 0 });

  assert.equal(await imageLoaded(page, 'img.control', { timeout: 100 }), false);
});

test('still fails when the picture is not on the page', async () => {
  show(null);

  assert.equal(await imageLoaded(page, 'img.control', { timeout: 100 }), false);
});
