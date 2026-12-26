// Builds the `template-builder-v1` benchmark's browser app (lanes/template-builder/app,
// copied into the fixture project) with the lab's own Vite. Modules resolve from the
// fixture's node_modules (the fancy-template-ui candidate tarball, and the react-fancy
// and fancy-template releases it needs) and then the lab's (React). Source maps are kept
// so browser coverage maps back to the package each function came from.
//
//   TB_APP_ROOT=<fixture>/app TB_OUT=<fixture>/dist vite build --config lanes/template-builder/vite.config.mjs
import { defineConfig } from 'vite';

export default defineConfig({
    root: process.env.TB_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    esbuild: { jsx: 'automatic' },
    build: {
        outDir: process.env.TB_OUT,
        emptyOutDir: true,
        sourcemap: true,
        minify: false,
    },
});
