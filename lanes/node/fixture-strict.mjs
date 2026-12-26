// Synchronous hooks also cover CommonJS require and createRequire. The legacy
// async loader cannot prevent those from finding ancestor shared modules.
import {relative, isAbsolute} from 'node:path';
import {realpathSync} from 'node:fs';
import {fileURLToPath} from 'node:url';

export function strictFixtureResolve({root, parent, target}) {
  const realRoot = realpathSync(root);
  const inside = (url) => {
    if (!url?.startsWith('file:')) return false;
    const rel = relative(realRoot, realpathSync(fileURLToPath(url)));
    return rel !== '' && rel !== '..' && !rel.startsWith('../') && !rel.startsWith('..\\') && !isAbsolute(rel);
  };
  return (specifier, context, nextResolve) => {
    const bare = !specifier.startsWith('.') && !specifier.startsWith('/') && !specifier.includes(':');
    const result = nextResolve(specifier, bare && context.parentURL === target ? {...context, parentURL: parent} : context);
    if (result.url.startsWith('file:') && (bare || inside(context.parentURL)) && !inside(result.url)) {
      throw new Error('A dependency loaded outside the retained npm environment: ' + specifier);
    }
    return result;
  };
}
