import { realpathSync } from 'node:fs';
import * as nodeModule from 'node:module';
import { isAbsolute, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

/** A consumer may resolve only files it installed, never an ancestor's packages. */
export function assertConsumerFile(id, consumer) {
    if (id.startsWith('\0')) return;
    const path = id.startsWith('file:') ? fileURLToPath(id) : id.split('?')[0];
    if (!isAbsolute(path)) throw new Error(`Screens dependency resolves outside its isolated consumer: ${id}`);
    const root = realpathSync(consumer);
    const actual = realpathSync(path);
    const within = relative(root, actual);
    if (within === '..' || within.startsWith('..' + sep) || isAbsolute(within)) {
        throw new Error(`Screens dependency resolves outside its isolated consumer: ${id}`);
    }
}

export function installConsumerResolutionGuard(consumer) {
    if (typeof nodeModule.registerHooks !== 'function') {
        throw new Error('Screens dependency isolation requires Node registerHooks; unchecked resolution is refused.');
    }
    nodeModule.registerHooks({
        resolve(specifier, context, nextResolve) {
            const result = nextResolve(specifier, context);
            if (result.url.startsWith('node:')) return result;
            assertConsumerFile(result.url, consumer);
            return result;
        },
    });
}
