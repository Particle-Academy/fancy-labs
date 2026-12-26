import fs from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import net from 'node:net';
import tls from 'node:tls';
import { syncBuiltinESMExports } from 'node:module';

const record = process.env.FLABS_MCP_NETWORK_LOG;
if (!record) throw new Error('A network-attempt receipt is required');
fs.writeFileSync(record, '', { flag: 'wx' });
const refuse = () => {
    fs.appendFileSync(record, 'blocked network call\n');
    throw new Error('This zero-paid MCP consumer has no network capability');
};
globalThis.fetch = refuse;
http.request = http.get = https.request = https.get = refuse;
net.connect = net.createConnection = tls.connect = refuse;
net.Socket.prototype.connect = refuse;
syncBuiltinESMExports();
