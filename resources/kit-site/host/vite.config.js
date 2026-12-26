// The kit site host's Vite config: the starter kit's own config
// (repos/fancy-starter-kit/vite.config.js), plus source maps for both builds.
//
// The source maps are not optional. Coverage is measured as code that RAN,
// mapped back through these maps to node_modules/@particle-academy/<pkg>/, so a
// build without them would report every package as "installed, not loaded".
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            ssr: 'resources/js/ssr.tsx',
            refresh: false,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        react(),
        tailwindcss(),
    ],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
        dedupe: ['react', 'react-dom', 'react/jsx-runtime', 'react/jsx-dev-runtime'],
    },
    build: {
        sourcemap: true,
        // The whole kit is in one app; the default warning is noise here.
        chunkSizeWarningLimit: 8192,
    },
});
