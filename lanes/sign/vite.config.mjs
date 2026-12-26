// Builds the `sign` benchmark's browser app (lanes/sign/app, copied into the
// fixture project) with the lab's own Vite. Modules resolve from the fixture's
// node_modules (the fancy-sign-ui candidate tarball) and then the lab's (React,
// react-fancy). Source maps are kept so browser coverage maps back to the
// package each function came from.
//
//   SIGN_APP_ROOT=<fixture>/app SIGN_OUT=<fixture>/dist vite build --config lanes/sign/vite.config.mjs
import { defineConfig } from 'vite';

export default defineConfig({
    root: process.env.SIGN_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    build: {
        outDir: process.env.SIGN_OUT,
        emptyOutDir: true,
        sourcemap: true,
        minify: false,
    },
});
