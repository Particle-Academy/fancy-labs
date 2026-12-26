// Copied into the immutable consumer; install the guard before resolving any package.
import { createRequire } from 'node:module';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { installConsumerResolutionGuard } from './dependency-guard.mjs';

try {
    installConsumerResolutionGuard(dirname(fileURLToPath(import.meta.url)));
    const format = process.argv[2] ?? 'esm';
    if (!['esm', 'commonjs', 'adapter-esm', 'adapter-commonjs'].includes(format)) throw new Error(`Unknown screens SSR format: ${format}`);
    const React = await import('react');
    const { renderToStaticMarkup } = await import('react-dom/server');
    if (format.startsWith('adapter-')) {
        const { FauxClientScreenThumbnail } = format === 'adapter-commonjs'
            ? createRequire(import.meta.url)('@particle-academy/fancy-screens/react-fancy')
            : await import('@particle-academy/fancy-screens/react-fancy');
        const html = renderToStaticMarkup(React.createElement(FauxClientScreenThumbnail,
            { variant: 'browser', screen: { id: 'adapter', title: 'Adapter' }, active: true },
            React.createElement('span', { 'data-lab-adapter-content': '' }, 'Adapter content')));
        process.stdout.write(JSON.stringify({ text: html.match(/<span data-lab-adapter-content="">([^<]*)<\/span>/)?.[1] ?? null,
            active: /data-screen-active="true"/.test(html), errors: [] }));
    } else {
        const { Screen } = format === 'commonjs' ? createRequire(import.meta.url)('@particle-academy/fancy-screens')
            : await import('@particle-academy/fancy-screens');
        const html = renderToStaticMarkup(React.createElement(Screen.System, null,
            React.createElement(Screen, { id: 'server' }, 'Server screen')));
        process.stdout.write(JSON.stringify({ text: html.replace(/<[^>]+>/g, ''),
            screen_count: (html.match(/data-fancy-screens-screen=/g) ?? []).length, errors: [] }));
    }
} catch (error) {
    process.stdout.write(JSON.stringify({ errors: [String(error?.message ?? error)] }));
    process.exitCode = 1;
}
