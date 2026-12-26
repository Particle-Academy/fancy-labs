import assert from 'node:assert/strict';
import {build} from 'vite';
import react from '@vitejs/plugin-react';
import {readFile,writeFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import {chromium} from '../../vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs';
const path=relative=>fileURLToPath(new URL(relative,import.meta.url));
const mode=process.argv.includes('--development')?'development':'production';
await build({root:path('../../'),configFile:false,plugins:[react()],logLevel:'warn',mode,define:{'process.env.NODE_ENV':JSON.stringify(mode)},resolve:{dedupe:['react','react-dom','react/jsx-runtime']},
    build:{lib:{entry:path('test-list-outcomes.fixture.tsx'),formats:['iife'],name:'TestListFixture',fileName:()=> 'fixture.js'},outDir:path('../../storage/framework/testing/test-list-outcomes'),emptyOutDir:false,minify:false}});
const browser=await chromium.launch({headless:true});const errors=[];
try{
 const page=await browser.newPage({viewport:{width:1600,height:1100}});page.setDefaultTimeout(10000);page.on('pageerror',e=>errors.push(e.message));page.on('console',m=>{if(m.type()==='error')errors.push(m.text());});
 await page.route('http://outcomes.test/**',route=>route.fulfill({contentType:'text/html',body:'<!doctype html><html><head></head><body><div id="app"></div></body></html>'}));await page.goto('http://outcomes.test/');
 try{const manifest=JSON.parse(await readFile(path('../../public/build/manifest.json'),'utf8'));await page.addStyleTag({path:path('../../public/build/'+manifest['resources/css/app.css'].file)});}catch{}
 await page.addScriptTag({path:path('../../storage/framework/testing/test-list-outcomes/fixture.js')});await page.locator('[data-testid="tests"]').waitFor();
 const headings=await page.locator('[data-testid="tests"] th').allTextContents();assert.ok(headings.includes('Spec'),'Approval column must be labelled Spec');assert.ok(headings.includes('Latest run'));
 const expected=['Never run','Unjudged','Failed','Builder failure','Passed'];
 for(let id=1;id<=5;id++){
  const row=page.locator('[data-testid="tests"] [data-test-id="'+id+'"]').first(),summary=row.locator('[data-testid="latest-run-outcome"]');assert.ok((await summary.innerText()).toLowerCase().includes(expected[id-1].toLowerCase()),expected[id-1]);assert.ok((await row.locator('[data-testid="test-status-'+id+'"]').innerText()).toLowerCase().includes('approved'));
  if(id===1){assert.equal(await summary.locator('a').count(),0);continue;}
  assert.equal(await summary.locator('[data-action="open-latest-run"]').getAttribute('href'),'/runs/'+(id+10));assert.equal(await summary.locator('time').getAttribute('datetime'),'2026-10-30T21:10:00.000Z');assert.ok((await summary.locator('time').innerText()).includes('2026-10-30'));
 }
 await page.locator('[data-test-id="3"] [data-action="open-latest-run"]').click();assert.deepEqual(await page.evaluate(()=>window.visits),['/runs/13']);
 assert.deepEqual(errors,[]);await page.screenshot({path:path('../../storage/framework/testing/test-list-outcomes/list.png'),fullPage:true});await writeFile(path('../../storage/framework/testing/test-list-outcomes/result.json'),JSON.stringify({success:true,mode,errors,examples:expected},null,2)+'\n');console.log('Native test list PASS: never, unjudged, scored failure, builder failure, passed, dates and normal run links.');
}finally{await browser.close();}
