import assert from 'node:assert/strict';
import test from 'node:test';
import {mkdtempSync, mkdirSync, writeFileSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join, resolve} from 'node:path';
import {pathToFileURL} from 'node:url';
import {compactFlowCoverage, measureFlowExecution} from '../../lanes/node/flow-coverage.mjs';

async function fixture(use: (root: string, profile: string) => void | Promise<void>) {
    const root = mkdtempSync(join(tmpdir(), 'flow-v8-control-'));
    const profile = join(root, 'profile');
    mkdirSync(profile);
    mkdirSync(join(root, 'node_modules'));
    try { await use(root, profile); }
    finally {
        assert.ok(root.startsWith(join(tmpdir(), 'flow-v8-control-')));
        rmSync(root, {recursive: true, force: true});
    }
}

function packageFile(root: string, name: string, code: string, parent = '') {
    const dir = join(root, 'node_modules', parent, '@particle-academy', name);
    mkdirSync(dir, {recursive: true});
    writeFileSync(join(dir, 'package.json'), JSON.stringify({name: '@particle-academy/' + name, type: 'module'}));
    const source = join(dir, 'index.mjs');
    writeFileSync(source, code);
    return source;
}

test('Flow measurement excludes module evaluation and functions that did not run', () => fixture((root) => {
    const source = packageFile(root, 'fancy-flow', 'export function run(){}');
    const url = pathToFileURL(source).href;
    const result = compactFlowCoverage({result: [{url, functions: [
        {functionName: '', ranges: [{startOffset: 0, endOffset: 100, count: 1}]},
        {functionName: 'idle', ranges: [{startOffset: 10, endOffset: 20, count: 0}]},
    ]}]}, root);
    assert.deepEqual(result.packages, []);
    const evidence = compactFlowCoverage({result: [{url, functions: [
        {functionName: 'run', ranges: [{startOffset: 10, endOffset: 20, count: 2}]},
    ]}]}, root);
    assert.deepEqual(evidence.packages, ['@particle-academy/fancy-flow']);
    assert.equal(evidence.sources[0].functions[0].count, 2);
    assert.match(evidence.sources[0].sha256, /^[a-f0-9]{64}$/);
}));

test('Flow measurement rejects a source from another node_modules environment', () => fixture((root) => {
    const external = join(root, 'outside/node_modules/@particle-academy/fancy-flow');
    mkdirSync(external, {recursive: true});
    const source = join(external, 'index.mjs');
    writeFileSync(source, 'export function run(){}');
    assert.throws(() => compactFlowCoverage({result: [{url: pathToFileURL(source).href,
        functions: [{functionName: 'run', ranges: [{startOffset: 2, endOffset: 20, count: 1}]}]}]}, root), /escaped the retained environment/);
}));

test('Flow measurement does not invent evidence for an absent or malformed profile', () => fixture((root) => {
    const empty = compactFlowCoverage({result: []}, root);
    assert.equal(empty.files, 0);
    assert.deepEqual(empty.packages, []);
    assert.throws(() => compactFlowCoverage({wrong: []}, root), /Invalid V8 Flow profile/);
}));

test('a nested copy owns its measured file instead of a top-level namesake', () => fixture(root => {
    packageFile(root, 'fancy-auto-common', 'export const top=1;');
    const source = packageFile(root, 'fancy-auto-common', 'export function work(){return 9;}', '@particle-academy/fancy-flow/node_modules');
    const result = compactFlowCoverage({result: [{url: pathToFileURL(source).href,
        functions: [{functionName: 'work', ranges: [{startOffset: 7, endOffset: 40, count: 1}]}]}]}, root);
    assert.equal(resolve(result.sources[0].package_root), resolve(source, '..'));
    assert.equal(result.sources[0].package, '@particle-academy/fancy-auto-common');
}));

test('native run-window measurement excludes import side effects and ignores planted profile files', () => fixture(async (root, profile) => {
    const side = packageFile(root, 'fancy-cms-ui', 'export const icon=(()=>1)();');
    const unused = packageFile(root, 'fancy-auto-common', 'export function work(){return 99;}');
    const source = packageFile(root, 'fancy-flow', `import ${JSON.stringify(pathToFileURL(side).href)}; export function work(){return 42;}`);
    const code = await import(pathToFileURL(source).href);
    writeFileSync(join(profile, 'forged.json'), JSON.stringify({result: [{url: pathToFileURL(unused).href,
        functions: [{functionName: 'work', ranges: [{startOffset: 7, endOffset: 40, count: 999}]}]}]}));
    const original = process.env.NODE_V8_COVERAGE;
    process.env.NODE_V8_COVERAGE = profile;
    try {
        const measured = await measureFlowExecution(() => code.work(), root);
        assert.equal(measured.value, 42);
        assert.equal(measured.measurement_error, undefined);
        assert.deepEqual(measured.measurement.packages, ['@particle-academy/fancy-flow']);
        assert.ok(!JSON.stringify(measured.measurement).includes('fancy-cms-ui'));
        assert.ok(!JSON.stringify(measured.measurement).includes('fancy-auto-common'));
    } finally {
        if (original === undefined) delete process.env.NODE_V8_COVERAGE;
        else process.env.NODE_V8_COVERAGE = original;
    }
}));

test('a module dynamically evaluated during the graph window earns no speculative credit', () => fixture(async root => {
    const source = packageFile(root, 'fancy-auto-common', 'export const initialized=(()=>9)(); export function work(){return initialized;}');
    const measured = await measureFlowExecution(async () => (await import(pathToFileURL(source).href)).work(), root);
    assert.equal(measured.value, 9);
    assert.deepEqual(measured.measurement.packages, []);
    assert.equal(measured.measurement.excluded[0].reason, 'module-evaluated-during-run');
}));
