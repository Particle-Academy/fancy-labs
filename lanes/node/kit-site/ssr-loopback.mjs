// Preloaded (`node --import`) into the kit site host's SSR process.
//
// Inertia's SSR server listens on 0.0.0.0 unless given a host, and
// fancy-inertia's createFancyServer forwards only `port` -- so the starter
// kit's own SSR entry binds every interface. A lab run serves on loopback only,
// so this pins any listen() without an explicit loopback host to 127.0.0.1,
// leaving the starter kit's code path untouched. (Recorded as a fancy-inertia
// finding: there is no way to pass a host.)
//
// It also gives the process a clean exit on SIGTERM / SIGINT / SIGBREAK, so
// NODE_V8_COVERAGE is written: V8 writes coverage only on a normal exit.
import net from 'node:net';

const LOOPBACK = new Set(['127.0.0.1', '::1', 'localhost']);
const listen = net.Server.prototype.listen;

net.Server.prototype.listen = function patchedListen(...args) {
  const first = args[0];
  if (typeof first === 'object' && first !== null && !Array.isArray(first)) {
    if (!LOOPBACK.has(first.host ?? '')) args[0] = { ...first, host: '127.0.0.1' };
  } else if (typeof first === 'number' || (typeof first === 'string' && /^\d+$/.test(first))) {
    if (typeof args[1] !== 'string' || !LOOPBACK.has(args[1])) {
      const rest = typeof args[1] === 'string' ? args.slice(2) : args.slice(1);
      args = [Number(first), '127.0.0.1', ...rest];
    }
  }
  return listen.apply(this, args);
};

for (const signal of ['SIGTERM', 'SIGINT', 'SIGBREAK']) {
  try {
    process.on(signal, () => process.exit(0));
  } catch {
    // not every signal exists on every platform
  }
}
