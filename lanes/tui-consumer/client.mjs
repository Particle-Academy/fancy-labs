import net from 'node:net';
import { StringDecoder } from 'node:string_decoder';

/** An external, bounded JSON-RPC byte-stream client; it invokes no callbacks. */
export class McpClient {
    constructor(endpoint, bounds) {
        if (endpoint.host !== '127.0.0.1' || !Number.isSafeInteger(endpoint.port) || endpoint.port < 1 || endpoint.port > 65535) {
            throw new Error('The TUI client accepts only its owned loopback endpoint.');
        }
        for (const key of ['call_timeout_ms', 'max_frame_bytes', 'max_total_bytes', 'max_exchanges']) {
            if (!Number.isSafeInteger(bounds[key]) || bounds[key] < 1) throw new Error('Invalid TUI client bound: ' + key);
        }
        this.bounds = bounds;
        this.nextId = 0;
        this.requests = 0;
        this.pending = new Map();
        this.trace = [];
        this.notifications = [];
        this.exchanges = {};
        this.error = null;
        this.closed = false;
        this.input = '';
        this.bytes = 0;
        this.decoder = new StringDecoder('utf8');
        this.socket = net.createConnection(endpoint);
        this.socket.on('data', chunk => {
            try {
                this.bytes += chunk.length;
                if (this.bytes > bounds.max_total_bytes) throw new Error('TUI MCP response bytes exceeded their bound.');
                this.input += this.decoder.write(chunk);
                while (this.input.includes('\n')) {
                    const index = this.input.indexOf('\n');
                    const line = this.input.slice(0, index);
                    this.input = this.input.slice(index + 1);
                    if (Buffer.byteLength(line) > bounds.max_frame_bytes) throw new Error('TUI MCP response frame exceeded its bound.');
                    if (!line.trim()) continue;
                    const message = JSON.parse(line);
                    if (message?.jsonrpc !== '2.0') throw new Error('The TUI bridge sent an invalid JSON-RPC frame.');
                    if (!Object.hasOwn(message, 'id') && typeof message.method === 'string') {
                        this.trace.push({ notification: message });
                        continue;
                    }
                    const pending = this.pending.get(message.id);
                    if (!pending) throw new Error('The TUI bridge sent an unsolicited reply id.');
                    clearTimeout(pending.timer);
                    this.pending.delete(message.id);
                    const row = { request: pending.request, response: message };
                    this.trace.push(row);
                    pending.resolve(row);
                }
                if (Buffer.byteLength(this.input) > bounds.max_frame_bytes) throw new Error('An incomplete TUI MCP frame exceeded its bound.');
            } catch (error) { this.fail(error); }
        });
        this.socket.on('error', error => this.fail(error));
        this.socket.on('end', () => {
            this.input += this.decoder.end();
            if (this.input.trim()) this.fail(new Error('The TUI MCP connection ended inside a frame.'));
        });
        this.socket.once('close', () => {
            this.closed = true;
            if (this.pending.size) this.fail(new Error('The TUI MCP connection closed with replies outstanding.'));
        });
    }

    static async open(endpoint, bounds) {
        const client = new McpClient(endpoint, bounds);
        await new Promise((resolve, reject) => {
            const timer = setTimeout(() => { client.socket.destroy(); reject(new Error('The private TUI MCP connection timed out.')); }, bounds.call_timeout_ms);
            client.socket.once('connect', () => { clearTimeout(timer); resolve(); });
            client.socket.once('error', error => { clearTimeout(timer); reject(error); });
        });
        return client;
    }

    fail(error) {
        this.error ??= error;
        for (const pending of this.pending.values()) {
            clearTimeout(pending.timer);
            pending.reject(this.error);
        }
        this.pending.clear();
        this.socket.destroy();
    }

    async call(method, params = {}) {
        if (this.error) throw this.error;
        if (this.closed) throw new Error('The TUI MCP client is closed.');
        if (++this.requests > this.bounds.max_exchanges) throw new Error('The TUI MCP exchange bound was reached.');
        const request = { jsonrpc: '2.0', id: ++this.nextId, method, params };
        const line = JSON.stringify(request) + '\n';
        if (Buffer.byteLength(line) > this.bounds.max_frame_bytes) throw new Error('The TUI MCP request exceeded its frame bound.');
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => this.fail(new Error('A TUI MCP reply timed out.')), this.bounds.call_timeout_ms);
            this.pending.set(request.id, { request, resolve, reject, timer });
            this.socket.write(line, error => { if (error) this.fail(error); });
        });
    }

    async named(label, method, params = {}) {
        if (Object.hasOwn(this.exchanges, label)) throw new Error('An original TUI exchange label would be overwritten.');
        const row = await this.call(method, params);
        this.exchanges[label] = row;
        return row;
    }

    notify(method, params = {}) {
        if (this.error) throw this.error;
        if (this.closed || ++this.requests > this.bounds.max_exchanges) throw new Error('The TUI MCP notification cannot be sent.');
        const message = { jsonrpc: '2.0', method, params };
        const line = JSON.stringify(message) + '\n';
        if (Buffer.byteLength(line) > this.bounds.max_frame_bytes) throw new Error('The TUI MCP notification exceeded its frame bound.');
        this.notifications.push(message);
        this.trace.push({ sent_notification: message });
        this.socket.write(line, error => { if (error) this.fail(error); });
    }

    keep(label, row) {
        if (Object.hasOwn(this.exchanges, label)) throw new Error('An original TUI observation would be overwritten.');
        this.exchanges[label] = row;
    }

    close() {
        if (!this.closed) this.socket.end();
    }

    destroy() {
        this.socket.destroy();
    }
}

export function toolValue(row) {
    const result = row?.response?.result;
    if (row?.response?.error || result?.isError || result?.content?.[0]?.type !== 'text' || typeof result.content[0].text !== 'string') {
        throw new Error('The TUI bridge refused or omitted a required tool reply.');
    }
    return JSON.parse(result.content[0].text);
}
