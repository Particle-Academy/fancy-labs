// Builds the `map` benchmark's consumer page (lanes/map/app, copied into the
// fixture project) with the lab's own Vite. Modules resolve from the fixture's
// node_modules. Source maps are kept so browser coverage maps back to the
// package each function came from. One file, no chunks: a bundler that inlines
// `import('leaflet')` resolves two of them back to back, which is when a second
// provider can reach the element before the first one has left it.
import { defineConfig } from 'vite';

export default defineConfig({
    root: process.env.MAP_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    resolve: { dedupe: ['react', 'react-dom'] },
    build: { outDir: process.env.MAP_OUT, emptyOutDir: true, sourcemap: true, minify: false,
        rolldownOptions: { output: { codeSplitting: false } } },
});
