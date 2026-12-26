// Builds the `passkeys` benchmark's browser app (lanes/passkeys/app, copied
// into the fixture project) with the lab's own Vite. Modules resolve from the
// fixture's node_modules (the candidate tarballs and @simplewebauthn/browser)
// and then the lab's (React, react-fancy). Source maps are kept so browser
// coverage maps back to the package each function came from.
//
//   PK_APP_ROOT=<fixture>/app PK_OUT=<fixture>/dist vite build --config lanes/passkeys/vite.config.mjs
import { defineConfig } from 'vite';

export default defineConfig({
    root: process.env.PK_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    build: {
        outDir: process.env.PK_OUT,
        emptyOutDir: true,
        sourcemap: true,
        minify: false,
    },
});
