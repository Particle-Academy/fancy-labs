import { spawn } from 'node:child_process';

/** A finite, external JSON-RPC stdio client. No package API is called in this process. */
export class StdioClient {
    constructor(command, directory, environment, bounds) {
        for (const key of ['timeout_ms', 'stop_timeout_ms', 'max_frame_bytes', 'max_exchanges']) {
            if (!Number.isSafeInteger(bounds[key]) || bounds[key] < 1) throw new Error(`Invalid MCP client bound: ${key}`);
        }
        this.bounds = bounds;
        this.exchanges = {};
        this.pending = new Map();
        this.errors = [];
        this.stderr = '';
        this.buffer = '';
        this.nextId = 0;
        this.stopped = false;
        this.exitCode = null;
        this.child = spawn(command[0], command.slice(1), { cwd: directory, env: environment, windowsHide: true, stdio: ['pipe', 'pipe', 'pipe'] });
        this.child.stdout.setEncoding('utf8');
        this.child.stderr.setEncoding('utf8');
        this.child.stdout.on('data', chunk => this.frames(chunk));
        this.child.stderr.on('data', chunk => {
            this.stderr += chunk;
            if (Buffer.byteLength(this.stderr) > bounds.max_frame_bytes) this.fail(new Error('MCP stderr exceeded its configured bound'));
        });
        this.child.stdin.on('error', error => this.fail(error));
        this.child.on('error', error => this.fail(error));
        this.closed = new Promise(resolve => this.child.once('close', code => {
            this.exitCode = code;
            this.stopped = true;
            if (this.buffer.trim()) this.fail(new Error('The MCP server left an incomplete frame'));
            if (this.pending.size) this.fail(new Error(`The MCP server exited before replying (exit ${code})`));
            resolve();
        }));
    }

    fail(error) {
        this.failure ??= error;
        this.errors.push(error.message);
        for (const pending of this.pending.values()) { clearTimeout(pending.timer); pending.reject(error); }
        this.pending.clear();
    }

    frames(chunk) {
        this.buffer += chunk;
        try {
            while (this.buffer.includes('\n')) {
                const end = this.buffer.indexOf('\n');
                const line = this.buffer.slice(0, end);
                this.buffer = this.buffer.slice(end + 1);
                if (!line.trim()) continue;
                if (Buffer.byteLength(line) > this.bounds.max_frame_bytes) throw new Error('The MCP frame exceeded its configured bound');
                const message = JSON.parse(line);
                if (message.jsonrpc !== '2.0') throw new Error('Invalid MCP JSON-RPC envelope');
                if (message.id === undefined && typeof message.method === 'string') continue;
                const pending = this.pending.get(message.id);
                if (!pending || (('result' in message) === ('error' in message))) throw new Error('Uncorrelated or malformed MCP reply');
                clearTimeout(pending.timer);
                this.pending.delete(message.id);
                this.exchanges[pending.label].response = message;
                if (message.error) pending.reject(new Error(`MCP protocol error: ${JSON.stringify(message.error)}`));
                else pending.resolve(message.result);
            }
            if (Buffer.byteLength(this.buffer) > this.bounds.max_frame_bytes) throw new Error('The incomplete MCP frame exceeded its configured bound');
        } catch (error) { this.fail(error); }
    }

    request(method, params, label) {
        if (this.failure) return Promise.reject(this.failure);
        if (this.stopped) return Promise.reject(new Error('The MCP server already stopped'));
        if (this.exchanges[label] || this.nextId >= this.bounds.max_exchanges) return Promise.reject(new Error('Duplicate MCP receipt or exchange bound exceeded'));
        const request = { jsonrpc: '2.0', id: ++this.nextId, method, params };
        this.exchanges[label] = { request };
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => this.fail(new Error(`MCP reply exceeded ${this.bounds.timeout_ms} ms: ${label}`)), this.bounds.timeout_ms);
            this.pending.set(request.id, { label, resolve, reject, timer });
            this.child.stdin.write(JSON.stringify(request) + '\n');
        });
    }

    notify(method) { this.child.stdin.write(JSON.stringify({ jsonrpc: '2.0', method }) + '\n'); }

    async close() {
        if (!this.stopped) {
            this.child.stdin.end();
            const timer = setTimeout(() => { if (!this.stopped) this.child.kill(); }, this.bounds.stop_timeout_ms);
            await this.closed;
            clearTimeout(timer);
        }
    }
}
