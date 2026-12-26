// Builds the `graph` benchmark's browser app (lanes/graph/app, copied into the
// fixture project) with the lab's own Vite. Modules resolve from the fixture's
// node_modules: the fancy-graph candidate tarball, fancy-3d-three at the version
// the candidate builds against, and what npm installs for their peers (three,
// fancy-3d, React). Source maps are kept so browser coverage maps back to the
// package each function came from.
//
//   GRAPH_APP_ROOT=<fixture>/app GRAPH_OUT=<fixture>/dist vite build --config lanes/graph/vite.config.mjs
import { defineConfig } from 'vite';

export default defineConfig({
    root: process.env.GRAPH_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    // One React and one three: the packages and the app share the fixture's copies.
    resolve: { dedupe: ['react', 'react-dom', 'three'] },
    build: {
        outDir: process.env.GRAPH_OUT,
        emptyOutDir: true,
        sourcemap: true,
        minify: false,
        chunkSizeWarningLimit: 4096,
    },
});
