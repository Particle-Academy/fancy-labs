/**
 * The commit of an installed npm package, or null when there is none to report.
 *
 * A lab-run certificate names a COMMIT (lab:certify), so a lane has to say which
 * commit it loaded. A registry install carries no commit: the tarball's
 * package.json does not include one, so this answers null and such a run can
 * never certify a commit. A git install does carry one, in the lockfile's
 * `resolved` URL (`git+ssh://...#<sha>`), which is how a pre-release commit is
 * put in front of the lab before it is tagged.
 *
 * Read from the lab's own package-lock.json and the installed manifest. Never
 * guessed; anything that is not a full 40-character SHA is null.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const SHA = /^[0-9a-f]{40}$/;

function readJson(url) {
    try {
        return JSON.parse(readFileSync(url, 'utf8'));
    } catch {
        return null;
    }
}

export function installedCommit(name) {
    const lock = readJson(new URL('../../package-lock.json', import.meta.url));
    const resolved = lock?.packages?.[`node_modules/${name}`]?.resolved;

    if (typeof resolved === 'string') {
        const hash = resolved.lastIndexOf('#');
        const sha = hash >= 0 ? resolved.slice(hash + 1).toLowerCase() : '';
        if (SHA.test(sha)) return sha;
    }

    const manifest = readJson(new URL(`../../node_modules/${name}/package.json`, import.meta.url));
    const head = typeof manifest?.gitHead === 'string' ? manifest.gitHead.toLowerCase() : '';

    return SHA.test(head) ? head : null;
}

export function npmBase() {
    const flag = process.argv.find((arg) => arg.startsWith('--flabs-npm-base='));
    return flag ? resolve(flag.slice('--flabs-npm-base='.length)) : fileURLToPath(new URL('../../', import.meta.url));
}

export function installedManifest(name) {
    return JSON.parse(readFileSync(resolve(npmBase(), 'node_modules', name, 'package.json'), 'utf8'));
}
