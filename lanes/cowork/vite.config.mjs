// Builds the `cowork` benchmark's browser app (lanes/cowork/app, copied
// into the fixture project) with the lab's own Vite. Modules resolve from the
// fixture's node_modules (the candidate tarballs)
// and then the lab's (React, react-fancy). Source maps are kept so browser
// coverage maps back to the package each function came from.
//
//   CW_APP_ROOT=<fixture>/app CW_OUT=<fixture>/dist vite build --config lanes/cowork/vite.config.mjs
import { defineConfig } from 'vite';

export default defineConfig({
    root: process.env.CW_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    build: {
        outDir: process.env.CW_OUT,
        emptyOutDir: true,
        sourcemap: true,
        minify: false,
    },
});
