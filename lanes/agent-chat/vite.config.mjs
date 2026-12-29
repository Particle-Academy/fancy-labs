// Builds the `agent-chat` benchmark's browser app (lanes/agent-chat/app, copied
// into the fixture project) with the lab's own Vite. Modules resolve from the
// fixture's node_modules (the fancy-chat-ui and fancy-chat-js candidate
// tarballs, and react-fancy at the commit the UI candidate builds against) and
// then the lab's (React). Source maps are kept so browser coverage maps back to
// the package each function came from.
//
//   AC_APP_ROOT=<fixture>/app AC_OUT=<fixture>/dist vite build --config lanes/agent-chat/vite.config.mjs
import { defineConfig } from 'vite';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const appRoot = process.env.AC_APP_ROOT;
const manifest = appRoot ? JSON.parse(readFileSync(resolve(appRoot, '../package.json'), 'utf8')) : {};
// A file override binds transitive imports to the verified fixture, even when
// another copy is available beside the lab's Vite installation.
const aliases = Object.entries(manifest.overrides ?? {})
    .filter(([name, spec]) => spec === `$${name}` && manifest.dependencies?.[name]?.startsWith('file:'))
    .map(([name]) => ({ find: name, replacement: resolve(appRoot, '../node_modules', name).replaceAll('\\', '/') }));

export default defineConfig({
    root: process.env.AC_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    // One React: the fixture's packages and the app must share the lab's copy.
    resolve: { dedupe: ['react', 'react-dom'], alias: aliases },
    build: {
        outDir: process.env.AC_OUT,
        emptyOutDir: true,
        sourcemap: true,
        minify: false,
    },
});
