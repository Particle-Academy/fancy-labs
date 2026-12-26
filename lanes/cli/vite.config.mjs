// Builds the `cli` benchmark's scratch app (lanes/cli/app, copied into the
// lane's app directory after the candidate CLI vendored its components) with
// the lab's own Vite. Vendored code resolves its bare imports (react,
// tailwind-merge, lucide-react, @particle-academy/fancy-flow) from the lab's
// node_modules, the way a consumer's would from theirs: the app directory sits
// under the lab's root. Not minified, so the build step can read back that
// each vendored component is IN the bundle.
//
//   CLI_APP_ROOT=<app> CLI_OUT=<app>/dist vite build --config lanes/cli/vite.config.mjs
import { defineConfig } from 'vite';

export default defineConfig({
    root: process.env.CLI_APP_ROOT,
    base: '/',
    logLevel: 'warn',
    build: {
        outDir: process.env.CLI_OUT,
        emptyOutDir: true,
        sourcemap: false,
        minify: false,
    },
});
