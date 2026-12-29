import {createRequire} from 'node:module';
import {readFile, readdir, writeFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import path from 'node:path';

const tool = createRequire(path.join(process.env.FLABS_EDITOR_BUILD_ROOT, 'package.json'));
const {compile} = tool('tailwindcss');
const sourceRoot = path.resolve('node_modules/@particle-academy/fancy-code/dist');
const candidates = new Set();
async function scan(dir) {
  for (const item of await readdir(dir, {withFileTypes: true})) {
    const file = path.join(dir, item.name);
    if (item.isDirectory()) await scan(file);
    else if (file.endsWith('.js')) for (const token of (await readFile(file, 'utf8')).split(/[\s"'`]+/)) if (token) candidates.add(token);
  }
}
await scan(sourceRoot);
const compiler = await compile('@import "tailwindcss";', {
  base: process.cwd(),
  loadStylesheet: async (id, base) => {
    const file = id.startsWith('.') ? path.resolve(base, id) : tool.resolve(id === 'tailwindcss' ? 'tailwindcss/index.css' : id);
    return {path: file, base: path.dirname(file), content: await readFile(file, 'utf8')};
  },
});
await writeFile('styles.css', compiler.build([...candidates]) + await readFile(path.join(sourceRoot, 'styles.css'), 'utf8') + '\nbody{margin:20px;font-family:system-ui}#app{max-width:900px}');
const modules = {};
export default {
  build: {outDir: 'dist', emptyOutDir: true, minify: false},
  plugins: [{
    name: 'verify-editor-inputs', enforce: 'pre',
    transform(code, id) {
      const file = id.split('?')[0].replaceAll('\\', '/');
      const prefix = sourceRoot.replaceAll('\\', '/') + '/';
      if (file.startsWith(prefix)) modules['dist/' + file.slice(prefix.length)] = createHash('sha256').update(code).digest('hex');
    },
    generateBundle() { this.emitFile({type: 'asset', fileName: 'code-editor-modules.json', source: JSON.stringify(modules)}); },
  }],
};

