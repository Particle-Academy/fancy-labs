import { parserLimits } from './terminal-parser-fixture.mjs';
import assert from 'node:assert/strict';
import path from 'node:path';
import test from 'node:test';

const target = new URL('../../lanes/terminal/job.mjs', import.meta.url);
const valid = () => ({ schema: 'terminal-job-v1', focus: 'pty', tag: 'private-unit383',
    run_dir: path.resolve('private-unit383'), project_dir: path.resolve('private-project383'),
    selected: { pty: { name: '@particle-academy/fancy-pty', commit: 'a'.repeat(40) } },
    limits: { timeout_ms: 20000, poll_ms: 10, max_bytes: 65536, max_resize_probes: 10,
        max_command_bytes: 128, max_requests: 20, max_coverage_files: 64,
        max_coverage_bytes: 16777216, max_functions: 200000, max_startup_files: 64, parser: parserLimits() } });

test('a finite job fixes its package focus and requires every native bound', async () => {
    const { validateJob } = await import(target);
    assert.doesNotThrow(() => validateJob(valid()));
    for (const mutate of [
        j => { j.focus = 'unknown'; }, j => { j.tag = '../default-host'; },
        j => { delete j.selected.pty; }, j => { j.selected.extra = {}; },
        j => { j.project_dir = 'relative'; }, j => { j.run_dir = j.project_dir; },
        j => { j.limits.timeout_ms = Infinity; }, j => { j.limits.poll_ms = 0; },
        j => { delete j.limits.max_coverage_bytes; }, j => { j.limits.max_requests = 2; },
        j => { delete j.limits.parser; }, j => { j.limits.parser.sizes = [2048, 4096, 9000]; },
        j => { j.limits.parser.rounds = 0; }, j => { j.limits.parser.growth_max = Infinity; },
        j => { j.limits.parser.calibration_us = j.limits.parser.safety_cpu_us; },
    ]) {
        const job = valid(); mutate(job);
        assert.throws(() => validateJob(job));
    }
});

test('host and PTY selections are independent and never inferred from installed peers', async () => {
    const { validateJob } = await import(target);
    const job = valid(); job.focus = 'host';
    assert.throws(() => validateJob(job));
    job.selected = { host: { name: '@particle-academy/fancy-term-host', commit: 'b'.repeat(40) } };
    assert.doesNotThrow(() => validateJob(job));
    job.focus = 'both';
    assert.throws(() => validateJob(job));
});
