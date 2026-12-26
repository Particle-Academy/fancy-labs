// Preload only in the finite host process this consumer started.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const tag = process.env.FLABS_TERMINAL_TAG;
const profile = process.env.GENIE_USERDATA;
if (typeof tag !== 'string' || !/^[a-z0-9]+(?:-[a-z0-9]+)*$/i.test(tag)
    || typeof profile !== 'string' || !path.isAbsolute(profile)
    || !fs.lstatSync(profile).isDirectory() || fs.lstatSync(profile).isSymbolicLink()) {
    throw new Error('A terminal test host requires its own physical profile and private tag.');
}
const normal = value => process.platform === 'win32' ? value.toLowerCase() : value;
if (normal(fs.realpathSync(profile)) !== normal(path.resolve(profile))) {
    throw new Error('The terminal test profile resolves outside its declared directory.');
}
fs.writeFileSync(path.join(profile, '.flabs-terminal-probe.json'), JSON.stringify({ pid: process.pid, tag }), { flag: 'wx' });
os.hostname = () => `flabs-terminal-${tag}`;
