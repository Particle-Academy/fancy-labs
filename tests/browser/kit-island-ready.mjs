// Actual React SSR, hydration, prop change and unmount of the host's wrapper.
// Uses an existing Playwright and a finite loopback server; no Genie infrastructure.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import net from 'node:net';
import { createServer } from 'node:http';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createElement } from 'react';
import { renderToString } from 'react-dom/server';
import { build } from 'vite';

const work = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const [, , playwright, output] = process.argv;
assert.ok(playwright && path.isAbsolute(playwright) && fs.existsSync(playwright));
assert.ok(output && path.isAbsolute(output) && !fs.existsSync(output));
fs.mkdirSync(output);
const temporary = fs.mkdtempSync(path.join(work, 'storage/framework/testing/island-ready-'));
const source = path.join(work, 'resources/kit-site/host/resources/js/kit/Island.tsx');
const built = await build({ configFile: false, root: work, envDir: temporary, logLevel: 'silent',
  ssr: { external: ['react', 'react/jsx-runtime'] },
  build: { ssr: source, write: false, minify: false, rollupOptions: { output: { entryFileNames: 'entry.mjs' } } } });
assert.ok(!Array.isArray(built) && 'output' in built);
for (const item of built.output) {
  const target = path.resolve(temporary, item.fileName);
  assert.ok(target.startsWith(temporary + path.sep));
  fs.mkdirSync(path.dirname(target), { recursive: true });
  fs.writeFileSync(target, item.type === 'chunk' ? item.code : item.source);
}
const { Island } = await import(pathToFileURL(path.join(temporary, 'entry.mjs')).href);
const markup = renderToString(createElement(Island, { type: 'kit:Form' }, createElement('button', { id: 'actual-button', type: 'button' }, 'Run')));
const client = `
import React from 'react';
import {hydrateRoot} from 'react-dom/client';
import {Island} from ${JSON.stringify(source.replaceAll('\\', '/'))};
window.__clicks=0;
const render=type=>React.createElement(Island,{type},React.createElement('button',{id:'actual-button',type:'button',onClick:()=>window.__clicks++},'Run'));
const root=hydrateRoot(document.getElementById('root'),render('kit:Form'));
window.__change=()=>root.render(render('kit:Updated'));
window.__unmount=()=>root.unmount();
window.__started=true;`;
const entry=path.join(temporary,'client.mjs');
fs.writeFileSync(entry,client);
// Bundle before listening so browser readiness cannot race Vite's dev optimizer.
const clientBuilt=await build({configFile:false,root:work,envDir:temporary,logLevel:'silent',
  build:{write:false,minify:false,rollupOptions:{input:entry,output:{entryFileNames:'client.js',inlineDynamicImports:true}}}});
assert.ok(!Array.isArray(clientBuilt) && 'output' in clientBuilt);
const assets=new Map(clientBuilt.output.map(item=>['/'+item.fileName,item.type==='chunk'?item.code:item.source]));
assert.ok(assets.has('/client.js'));
const html=`<!doctype html><html><head><link rel="icon" href="data:,"></head><body><div id="root">${markup}</div><script type="module" src="/client.js"></script></body></html>`;
let server, browser, port;
const errors=[], failedRequests=[], failures=[];
const check=(name,run)=>{try{run();console.log('ok '+name)}catch(error){failures.push({name,message:error.message});console.log('FAIL '+name+': '+error.message)}};
const result={mode:'actual React wrapper, prebuilt bundle, finite loopback HTTP',paid_calls:0,live_changes:0};
try {
  check('SSR markup never asserts client readiness',()=>{assert.match(markup,/data-kit-island="kit:Form"/);assert.doesNotMatch(markup,/data-kit-island-ready/)});
  server=createServer((request,response)=>{
    if(request.url==='/'){response.setHeader('Content-Type','text/html');response.end(html);return}
    if(assets.has(request.url)){response.setHeader('Content-Type','text/javascript');response.end(assets.get(request.url));return}
    response.writeHead(404);response.end();
  });
  await new Promise((resolve,reject)=>{server.once('error',reject);server.listen(0,'127.0.0.1',resolve)});
  port=server.address().port;
  const {chromium}=await import(pathToFileURL(playwright).href);
  browser=await chromium.launch({headless:true});
  const page=await browser.newPage();
  page.on('pageerror',error=>errors.push(String(error)));
  page.on('console',message=>{if(message.type()==='error')errors.push(message.text())});
  page.on('requestfailed',request=>failedRequests.push(request.url()));
  await page.goto(`http://127.0.0.1:${port}/`,{waitUntil:'networkidle',timeout:30000});
  await page.waitForFunction(()=>window.__started===true,null,{timeout:2000});
  await page.click('#actual-button');
  assert.equal(await page.evaluate(()=>window.__clicks),1,'The real React event handler must execute before the readiness assertion.');
  await page.evaluate(()=>{window.__retained=document.querySelector('[data-kit-island]')});
  const first=await page.locator('[data-kit-island]').getAttribute('data-kit-island-ready');
  check('mounted legacy wrapper reports its exact island type',()=>assert.equal(first,'kit:Form'));
  await page.evaluate(()=>window.__change());
  await page.waitForFunction(()=>document.querySelector('[data-kit-island]')?.getAttribute('data-kit-island')==='kit:Updated',null,{timeout:2000});
  const changed=await page.locator('[data-kit-island]').getAttribute('data-kit-island-ready');
  check('a changed type replaces the previous readiness value',()=>assert.equal(changed,'kit:Updated'));
  await page.evaluate(()=>window.__unmount());
  assert.equal(await page.locator('[data-kit-island]').count(),0);
  const retained=await page.evaluate(()=>window.__retained.getAttribute('data-kit-island-ready'));
  check('unmount removes readiness from the retained actual DOM node',()=>assert.equal(retained,null));
  check('real hydration has clean diagnostics',()=>{assert.deepEqual(errors,[]);assert.deepEqual(failedRequests,[])});
  Object.assign(result,{failures,errors,failed_requests:failedRequests,checks:5,first,changed,retained,actual_clicks:1});
} finally {
  await browser?.close();
  if(server?.listening)await new Promise((resolve,reject)=>server.close(error=>error?reject(error):resolve()));
  Object.assign(result,{failures,errors,failed_requests:failedRequests});
  result.port=port;
  result.port_closed=port?await new Promise(resolve=>{const socket=net.connect({host:'127.0.0.1',port});socket.once('connect',()=>{socket.destroy();resolve(false)});socket.once('error',()=>resolve(true));socket.setTimeout(2000,()=>{socket.destroy();resolve(false)})}):true;
  fs.writeFileSync(path.join(output,'RESULT.json'),JSON.stringify(result,null,2));
  assert.ok(temporary.startsWith(path.join(work,'storage/framework/testing')+path.sep));
  fs.rmSync(temporary,{recursive:true,force:false});
}
assert.equal(result.port_closed,true);
assert.equal(failures.length,0,JSON.stringify(failures));
