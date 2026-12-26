import {defineConfig} from 'vite';
import {fancyPwa} from '@particle-academy/fancy-pwa/vite';
import {fileURLToPath} from 'node:url';

export default defineConfig({plugins: [fancyPwa({sw: fileURLToPath(new URL('./src/sw.js', import.meta.url)), registerSw: false,
  manifest: {name: 'PWA lifecycle consumer', short_name: 'PWA lab', start_url: '/', scope: '/', display: 'standalone', icons: []}})],
  build: {sourcemap: true}});
