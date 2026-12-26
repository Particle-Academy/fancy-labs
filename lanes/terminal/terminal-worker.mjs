// An actual command started inside the consumer's PTY, with a bounded protocol.
const [tag, byteValue, requestValue] = process.argv.slice(2);
const maxBytes = Number(byteValue);
const maxRequests = Number(requestValue);
function refuse(message) {
    process.stderr.write('Terminal worker: ' + message + '\n');
    process.exit(2);
}
if (!/^[a-z0-9-]+$/i.test(tag ?? '') || !Number.isSafeInteger(maxBytes) || maxBytes <= 0
    || !Number.isSafeInteger(maxRequests) || maxRequests <= 0) refuse('invalid owned tag or limits.');

let requests = 0;
let pending = '';
const emit = value => process.stdout.write('FLABS-' + tag + ' ' + JSON.stringify(value) + '\n');
const size = () => ({ c: process.stdout.columns ?? null, r: process.stdout.rows ?? null });
// Windows Node updates its TTY geometry from raw console input events.
// This bounded reporter owns its input; cooked mode keeps the initial size.
if (process.stdin.isTTY === true) process.stdin.setRawMode(true);
emit({ e: 'ready', tty: process.stdin.isTTY === true && process.stdout.isTTY === true, ...size(), pid: process.pid });
process.stdin.setEncoding('utf8');
process.stdin.on('data', chunk => {
    pending += chunk;
    if (Buffer.byteLength(pending) > maxBytes) refuse('command input limit exceeded.');
    while (pending.includes('\n')) {
        const split = pending.indexOf('\n');
        const command = pending.slice(0, split).replace(/\r$/, '');
        pending = pending.slice(split + 1);
        if (++requests > maxRequests) refuse('request limit exceeded.');
        if (command === 'SUM') emit({ e: 'sum', value: String(1234 * 5678) });
        else if (command === 'SIZE') emit({ e: 'size', ...size() });
        else if (command === 'EXIT') process.exit(7);
        else refuse('unknown command.');
    }
});
