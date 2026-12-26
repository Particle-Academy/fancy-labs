import {execFileSync} from 'node:child_process';
import path from 'node:path';
import {fileURLToPath, pathToFileURL} from 'node:url';

export function inspectTrackedNames(files) {
  return files.flatMap((file) => {
    const name = file.replaceAll('\\', '/').replace(/^\.\//, '').toLowerCase();
    if (name.startsWith('.ai/learnings/')) return [{category: 'generated operating note'}];
    if (name === 'local/lab.json') return [{category: 'private deployment settings'}];
    return [];
  });
}

if (process.argv[1] && pathToFileURL(path.resolve(process.argv[1])).href === import.meta.url) {
  try {
    const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
    const env = Object.fromEntries(Object.entries(process.env).filter(([name]) => !name.toUpperCase().startsWith('GIT_')));
    const files = execFileSync('git', ['-C', root, 'ls-files', '-z'], {encoding: 'utf8', env}).split('\0').filter(Boolean);
    const findings = inspectTrackedNames(files);
    for (const finding of findings) console.error('Refused tracked ' + finding.category + '; keep it in private deployment storage.');
    if (findings.length) process.exitCode = 1;
    else console.log('Public source file policy passed: no local settings or generated operating notes tracked.');
  } catch {
    console.error('Cannot enumerate tracked source; publication file policy refused.');
    process.exitCode = 1;
  }
}
