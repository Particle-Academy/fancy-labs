import { build } from 'vite';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
await build({
    configFile: false,
    root: path.resolve(here, '../..'),
    logLevel: 'warn',
    define: { 'process.env.NODE_ENV': JSON.stringify('production') },
    resolve: { dedupe: ['react', 'react-dom'] },
    build: {
        outDir: path.resolve(process.argv[2]),
        emptyOutDir: true,
        minify: false,
        lib: { entry: path.join(here, process.argv[3] ?? 'client.jsx'), formats: ['es'], fileName: () => 'app.js' },
    },
});
