import crypto from 'node:crypto';
import fs from 'node:fs';
import { createRequire, SourceMap } from 'node:module';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { PACKAGES } from './consumer-contract.mjs';

const hash = file => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
const normal = value => process.platform === 'win32' ? value.toLowerCase() : value;
const same = (a, b) => normal(a) === normal(b);
const refuse = reason => { throw new Error('Terminal candidate provenance refused: ' + reason); };
const operations = Object.freeze({
    host: new Set(['create', 'write', 'resize', 'getScrollback', 'cwdHookSpawn', 'writeShim', 'privateTempDir']),
    pty: new Set(['open', 'write', 'resize', 'onData', 'onExit']),
});

function physical(dir) {
    const absolute = path.resolve(dir);
    if (!fs.lstatSync(absolute).isDirectory() || !same(fs.realpathSync(absolute), absolute)) {
        refuse('the isolated runtime or selected package is a link.');
    }
    return absolute;
}

function filesIn(dir, prefix = '') {
    const result = {};
    for (const entry of fs.readdirSync(path.join(dir, prefix), { withFileTypes: true })) {
        // npm may resolve a dependency below this package; it never earns root credit.
        if (prefix === '' && entry.name === 'node_modules' && entry.isDirectory()) continue;
        const relative = prefix ? prefix + '/' + entry.name : entry.name;
        if (entry.isSymbolicLink()) refuse('the installed artifact contains a link.');
        if (entry.isDirectory()) Object.assign(result, filesIn(dir, relative));
        else if (entry.isFile()) result[relative] = hash(path.join(dir, relative));
        else refuse('the installed artifact contains a non-file entry.');
    }
    return result;
}

function verifyFiles(dir, expected) {
    if (!expected || typeof expected !== 'object' || Array.isArray(expected)
        || !Object.hasOwn(expected, 'package.json')) refuse('the packed file manifest is absent.');
    for (const [name, digest] of Object.entries(expected)) {
        if (!name || name.includes('\\') || name.includes(':') || name.includes('\0')
            || name.split('/').some(part => part === '' || part === '.' || part === '..')
            || !/^[0-9a-f]{64}$/.test(digest)) refuse('the packed file manifest is invalid.');
    }
    const actual = filesIn(dir);
    if (Object.keys(actual).length !== Object.keys(expected).length
        || Object.entries(expected).some(([name, digest]) => actual[name] !== digest)) {
        refuse('the installed bytes differ from the selected packed artifact.');
    }
}

/** Expected file hashes come from the verified tarball, not from the installed tree. */
export function verifyInstalled(project, selected) {
    const root = physical(project);
    physical(path.join(root, 'node_modules'));
    if (!selected || typeof selected !== 'object' || Array.isArray(selected) || Object.keys(selected).length === 0) {
        refuse('no package was explicitly selected.');
    }
    const locks = ['package-lock.json', 'node_modules/.package-lock.json'].map(file =>
        JSON.parse(fs.readFileSync(path.join(root, file), 'utf8')));
    const resolve = createRequire(path.join(root, 'package.json'));
    const proof = {};
    for (const [role, candidate] of Object.entries(selected)) {
        if (!Object.hasOwn(PACKAGES, role) || candidate?.name !== PACKAGES[role]
            || !/^[0-9a-f]{40}$/.test(candidate?.commit ?? '')
            || !/^sha512-[A-Za-z0-9+/]{86}==$/.test(candidate?.integrity ?? '')) {
            refuse('the selected name, commit or integrity is invalid.');
        }
        const dir = physical(path.join(root, 'node_modules', candidate.name));
        for (const lock of locks) {
            const installed = lock?.packages?.['node_modules/' + candidate.name];
            if (!installed || installed.integrity !== candidate.integrity || installed.link === true) {
                refuse('a resolved lock does not match the selected packed artifact.');
            }
        }
        verifyFiles(dir, candidate.files);
        const manifest = JSON.parse(fs.readFileSync(path.join(dir, 'package.json'), 'utf8'));
        if (manifest.name !== candidate.name) refuse('the installed manifest names another package.');
        const entry = fs.realpathSync(resolve.resolve(candidate.name));
        const relative = path.relative(dir, entry).split(path.sep).join('/');
        if (!Object.hasOwn(candidate.files, relative)) refuse('the public entry resolves outside the selected artifact.');
        proof[role] = { name: candidate.name, commit: candidate.commit, integrity: candidate.integrity,
            dir, entry, files: structuredClone(candidate.files) };
    }
    return proof;
}

export async function loadSelected(proof) {
    verifyFiles(physical(proof.dir), proof.files);
    const imported = await import(pathToFileURL(proof.entry).href);
    return imported.default ?? imported;
}

export function readCoverage(directory, { maxFiles, maxBytes }) {
    if (![maxFiles, maxBytes].every(value => Number.isSafeInteger(value) && value > 0)) {
        refuse('coverage limits must be positive finite integers.');
    }
    physical(directory);
    const files = fs.readdirSync(directory).filter(file => file.endsWith('.json')).sort();
    if (files.length > maxFiles) refuse('the coverage file limit was exceeded.');
    let bytes = 0;
    // Count the entire set before decoding even its first document.
    for (const file of files) {
        const target = path.join(directory, file);
        const stat = fs.lstatSync(target);
        if (!stat.isFile() || stat.isSymbolicLink()) refuse('coverage must be an owned regular file.');
        bytes += stat.size;
        if (!Number.isSafeInteger(bytes) || bytes > maxBytes) refuse('the coverage byte limit was exceeded.');
    }
    return files.map(file => JSON.parse(fs.readFileSync(path.join(directory, file), 'utf8')));
}

/** A top-level module evaluation or a dependency closure is never own execution. */
export function ownExecution(documents, proof, { maxFunctions = 200000 } = {}) {
    if (!Array.isArray(documents) || !Number.isSafeInteger(maxFunctions) || maxFunctions <= 0) {
        refuse('coverage limits or documents are invalid.');
    }
    const found = Object.fromEntries(Object.keys(proof).map(role => [role, new Map()]));
    const maps = new Map();
    for (const row of Object.values(proof)) verifyFiles(physical(row.dir), row.files);
    let functions = 0;
    for (const document of documents) {
        if (!Array.isArray(document?.result)) refuse('the coverage document is incomplete.');
        for (const script of document.result) {
            if (typeof script?.url !== 'string' || !Array.isArray(script?.functions)) refuse('the coverage script is malformed.');
            functions += script.functions.length;
            if (functions > maxFunctions) refuse('the coverage function limit was exceeded.');
            if (!script.url.startsWith('file:')) continue;
            const file = path.resolve(fileURLToPath(script.url));
            for (const [role, row] of Object.entries(proof)) {
                const relative = path.relative(row.dir, file).split(path.sep).join('/');
                if (!Object.hasOwn(row.files, relative)) continue;
                if (!same(fs.realpathSync(file), file) || hash(file) !== row.files[relative]) {
                    refuse('executed source differs from the selected artifact.');
                }
                const source = fs.readFileSync(file, 'utf8');
                const sourceLength = source.length;
                for (const fn of script.functions) {
                    if (!Array.isArray(fn?.ranges) || fn.ranges.length === 0
                        || fn.ranges.some(range => !Number.isSafeInteger(range?.count) || range.count < 0
                            || !Number.isSafeInteger(range.startOffset) || !Number.isSafeInteger(range.endOffset)
                            || range.startOffset < 0 || range.endOffset <= range.startOffset || range.endOffset > sourceLength)) {
                        refuse('the coverage execution counts are malformed.');
                    }
                    const range = fn.ranges[0];
                    if (operations[role].has(fn.functionName) && range.count > 0
                        && !(range.startOffset === 0 && range.endOffset === sourceLength)) {
                        const key = relative + ':' + range.startOffset + ':' + range.endOffset + ':' + fn.functionName;
                        const existing = found[role].get(key);
                        const measured = { name: fn.functionName, file: relative, sha256: row.files[relative],
                            count: (existing?.count ?? 0) + range.count, start: range.startOffset, end: range.endOffset };
                        if (Object.hasOwn(row.files, relative + '.map')) {
                            if (!maps.has(file)) maps.set(file, new SourceMap(JSON.parse(fs.readFileSync(file + '.map', 'utf8'))));
                            const nameOffset = source.slice(range.startOffset, range.endOffset).indexOf(fn.functionName);
                            const offset = range.startOffset + Math.max(0, nameOffset);
                            const prefix = source.slice(0, offset);
                            const line = prefix.split('\n').length - 1;
                            const column = offset - (prefix.lastIndexOf('\n') + 1);
                            const origin = maps.get(file).findEntry(line, column);
                            if (typeof origin.originalSource === 'string') measured.source = origin.originalSource.replaceAll('\\', '/');
                        }
                        found[role].set(key, measured);
                    }
                }
            }
        }
    }
    return Object.fromEntries(Object.entries(found).map(([role, rows]) => [role,
        [...rows.values()].sort((a, b) => a.file.localeCompare(b.file) || a.start - b.start || a.name.localeCompare(b.name))]));
}
