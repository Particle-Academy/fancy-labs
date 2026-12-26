import { defineConfig } from 'vite';
import { dirname } from 'node:path';
import { assertConsumerFile } from './dependency-guard.mjs';

export default defineConfig({
    root: process.env.SCREENS_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    plugins: [{
        name: 'screens-isolated-consumer',
        enforce: 'pre',
        async resolveId(source, importer, options) {
            const resolved = await this.resolve(source, importer, { ...options, skipSelf: true });
            if (resolved) {
                assertConsumerFile(resolved.id, dirname(process.env.SCREENS_APP_ROOT));
                if (resolved.external) throw new Error(`Screens external dependency resolves outside its isolated consumer: ${source}`);
            }
            return resolved;
        },
    }],
    resolve: { dedupe: ['react', 'react-dom', 'zustand'] },
    build: { outDir: process.env.SCREENS_OUT, emptyOutDir: true, sourcemap: true, minify: false },
});
