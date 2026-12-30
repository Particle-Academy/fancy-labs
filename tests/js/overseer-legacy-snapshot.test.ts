import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import test from 'node:test';
import { projectThread, type ChatEvent } from '@particle-academy/fancy-chat-js';

const root = fileURLToPath(new URL('../../', import.meta.url));
const capture = spawnSync('php', ['tests/Support/overseer-legacy-snapshot.php'], { cwd: root, encoding: 'utf8' });
assert.ifError(capture.error);
assert.equal(capture.status, 0, capture.stderr);
const snapshots = JSON.parse(capture.stdout);

for (const type of ['thread.snapshot', 'thread.reset']) {
    for (const shape of ['empty', 'populated']) {
        test(`the Overseer reads ${shape} PHP ${type} data without suggestions as null`, () => {
            const legacy = structuredClone(snapshots[shape]);
            // Kept even after a future PHP update: older saved snapshots remain valid.
            delete legacy.suggestions;
            const event: ChatEvent = { v: 1, seq: 2, threadId: 'example-thread', at: '2026-01-01T00:00:00Z',
                type, actor: { kind: 'system', id: 'example-system' }, data: { snapshot: legacy } };
            const projected = projectThread([event]);
            assert.equal(projected.illegal, 0);
            assert.equal(projected.suggestions, null);
            assert.equal(projected.state.suggestions, null);
            assert.equal(projected.rows.length, shape === 'empty' ? 0 : 1);
            if (shape === 'populated') {
                assert.equal(projected.state.messages[0]?.parts[0]?.text, 'A stored answer.');
            }
        });
    }
}
