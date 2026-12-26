import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, mkdirSync, mkdtempSync, writeFileSync, rmSync, symlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

describe('private screens static fixture', () => {
    it('serves only built files on loopback and closes the listening port', async () => {
        const module = resolve(import.meta.dirname, '../../lanes/screens/static-server.mjs');
        assert.equal(existsSync(module), true, 'The bounded screens static server is missing.');
        const helpers = await import(/* @vite-ignore */ pathToFileURL(module).href);
        const parent = mkdtempSync(join(tmpdir(), 'screens-static-'));
        const root = join(parent, 'dist');
        const outside = join(parent, 'outside');
        mkdirSync(root);
        mkdirSync(outside);
        writeFileSync(join(parent, 'private.txt'), 'outside fixture, must never be served');
        writeFileSync(join(outside, 'private.txt'), 'linked outside fixture, must never be served');
        symlinkSync(outside, join(root, 'linked'), 'junction');
        writeFileSync(join(root, 'index.html'), '<title>owned fixture</title>');
        const server = await helpers.serveBuilt(root);
        try {
            assert.match(server.origin, /^http:\/\/127\.0\.0\.1:\d+$/);
            assert.match(await (await fetch(server.origin)).text(), /owned fixture/);
            assert.equal((await fetch(server.origin + '/%2e%2e%2fprivate.txt')).status, 404);
            assert.equal((await fetch(server.origin + '/linked/private.txt')).status, 404);
            assert.equal((await fetch(server.origin + '/%ZZ')).status, 400);
        } finally {
            await server.close();
            assert.equal(resolve(parent).startsWith(resolve(tmpdir()) + '\\screens-static-') || resolve(parent).startsWith(resolve(tmpdir()) + '/screens-static-'), true);
            rmSync(parent, { recursive: true, force: true });
        }
        await assert.rejects(fetch(server.origin));
    });
});
