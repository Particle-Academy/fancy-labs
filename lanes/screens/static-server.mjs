import { createReadStream, realpathSync, statSync } from 'node:fs';
import { createServer } from 'node:http';
import { extname, isAbsolute, relative, resolve } from 'node:path';

const types = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.css': 'text/css', '.map': 'application/json', '.json': 'application/json' };

export async function serveBuilt(directory) {
    const root = realpathSync(directory);
    const server = createServer((request, response) => {
        let path;
        try {
            path = decodeURIComponent(new URL(request.url ?? '/', 'http://localhost').pathname);
        } catch {
            response.writeHead(400).end();
            return;
        }
        if (path === '/favicon.ico') {
            response.writeHead(204).end();
            return;
        }
        let file;
        try {
            file = realpathSync(resolve(root, '.' + (path === '/' ? '/index.html' : path)));
            const within = relative(root, file);
            if (isAbsolute(within) || within === '..' || within.startsWith('../') || within.startsWith('..\\') || !statSync(file).isFile()) throw new Error('outside fixture');
        } catch {
            response.writeHead(404).end();
            return;
        }
        response.writeHead(200, { 'content-type': types[extname(file)] ?? 'application/octet-stream', 'cache-control': 'no-store' });
        const stream = createReadStream(file);
        stream.on('error', () => response.destroy());
        stream.pipe(response);
    });
    await new Promise((accept, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', accept); });
    return { origin: `http://127.0.0.1:${server.address().port}`,
        close: () => new Promise((accept, reject) => {
            server.close((error) => error ? reject(error) : accept());
            server.closeAllConnections();
        }) };
}
