import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { measureParser, judgeParser } from '../../lanes/terminal/parser-growth.mjs';
import { runParser } from '../../lanes/terminal/parser-process.mjs';
import { parserLimits, parserReceipt } from './terminal-parser-fixture.mjs';

test('CPU samples distinguish linear work from quadratic work without wall-clock timing', () => {
    for (const quadratic of [false, true]) {
        let ticks = 0;
        const limits = { ...parserLimits(), sizes: [2, 4, 8], rounds: 3, calibration_us: 10, max_iterations: 8, warmup_calls: 1 };
        const open = ({ argv }) => {
            const size = argv[0].startsWith('x.cmd') ? (argv[0].length - 6) / 2 : 1;
            ticks += quadratic ? size * size : size;
            throw new Error('The helper does not exist.');
        };
        const report = measureParser(open, 'missing-helper', limits, () => ({ user: ticks, system: 0 }));
        report.no_spawn = parserReceipt().no_spawn;
        const judged = judgeParser(report, limits);
        assert.equal(judged.measured, true);
        assert.equal(judged.growth, !quadratic);
        assert.deepEqual(judged.ratios, quadratic ? [4, 4] : [2, 2]);
    }
});

test('the CPU safety stop yields no completed growth measurement', () => {
    let ticks = 0;
    const limits = { ...parserLimits(), sizes: [2, 4, 8], calibration_us: 1, safety_cpu_us: 15, max_iterations: 1, warmup_calls: 1 };
    assert.throws(() => measureParser(() => { ticks += 10; throw new Error('helper missing'); }, 'missing-helper', limits,
        () => ({ user: ticks, system: 0 })), error => error.code === 'PARSER_SAFETY_STOP');
    assert.equal(judgeParser({ status: 'safety_stop' }, limits).measured, false);
});

test('raw sample and denied-canary mutations refuse independently', () => {
    for (const mutate of [
        r => { r.no_spawn.child_allowed = true; }, r => { r.no_spawn.canary_denied = false; },
        r => { r.series[1].samples[0].calls = 1; }, r => { r.series[0].samples = []; },
        r => { r.series[0].samples[0].user_us = Infinity; }, r => { r.limits.growth_max = 1000; },
        r => { r.calibration = []; }, r => { r.calibration.at(-1).user_us = 49999; },
    ]) {
        const report = parserReceipt(); mutate(report);
        const judged = judgeParser(report, parserLimits());
        assert.ok(!judged.measured || !judged.noSpawn || !judged.growth);
    }
});

async function isolated(body, check) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'flabs-parser-permission-'));
    const project = path.join(root, 'project'); const run = path.join(root, 'run');
    fs.mkdirSync(project); fs.mkdirSync(run); fs.mkdirSync(path.join(run, 'coverage'));
    const entry = path.join(project, 'api.mjs'); fs.writeFileSync(entry, body);
    const tracked = [];
    try {
        await check(() => runParser(entry, { ...parserLimits(), sizes: [2, 4, 8], rounds: 1,
            calibration_us: 1, max_iterations: 1, warmup_calls: 1, timeout_ms: 10000 },
        { project, run, env: { ...process.env, NODE_OPTIONS: '', NODE_V8_COVERAGE: path.join(run, 'coverage') },
            track: pid => tracked.push(pid), maxBytes: 65536 }), tracked);
    } finally {
        for (const pid of tracked) {
            let alive = false; try { process.kill(pid, 0); alive = true; } catch { /* exited */ }
            if (alive) process.kill(pid, 'SIGKILL');
        }
        assert.ok(fs.realpathSync(root).startsWith(fs.realpathSync(os.tmpdir()) + path.sep));
        fs.rmSync(root, { recursive: true, force: true });
    }
}

test('a real permission child proves its spawn canary is denied before candidate import', async () => {
    await isolated('export function open() { throw new Error("helper does not exist"); }', async (run, tracked) => {
        const report = await run();
        assert.deepEqual(report.no_spawn, parserReceipt().no_spawn);
        assert.equal(tracked.length, 1);
    });
});

test('a candidate attempting to start a process is denied and cannot return a pass', async () => {
    await isolated('import cp from "node:child_process"; export function open() { cp.spawn(process.execPath, ["--version"]); }', async run => {
        await assert.rejects(run, /ERR_ACCESS_DENIED|restricted/);
    });
});
