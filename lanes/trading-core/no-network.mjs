import fs from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import net from 'node:net';
import tls from 'node:tls';
import {syncBuiltinESMExports} from 'node:module';

export function blockNetwork(log) {
  fs.writeFileSync(log, '', {flag: 'wx'});
  const refuse = () => {
    fs.appendFileSync(log, 'blocked network call\n');
    throw new Error('The zero-paid trading consumer has no network capability');
  };
  globalThis.fetch = refuse;
  http.request = http.get = https.request = https.get = refuse;
  net.connect = net.createConnection = tls.connect = refuse;
  net.Socket.prototype.connect = refuse;
  syncBuiltinESMExports();
}
