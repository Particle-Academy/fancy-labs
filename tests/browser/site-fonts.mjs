import assert from 'node:assert/strict';
import http from 'node:http';
import {createHash} from 'node:crypto';
import {readFile,mkdir,writeFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import {chromium} from '../../vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs';
import {capture,pinOrigins,readCaptureRequest,resolverRules} from '../../vendor/particle-academy/prism-browser/sidecar/capture.mjs';
const path=r=>fileURLToPath(new URL(r,import.meta.url)),root=path('../../storage/framework/testing/site-v3-images/'),output=root+'font-browser/';
await mkdir(output,{recursive:true});const fixture=JSON.parse(await readFile(root+'fixtures.json','utf8')),files=new Map(),hash=b=>createHash('sha256').update(b).digest('hex');
assert.equal(fixture.referenceVersion,3);assert.equal(fixture.fontProbes.length,2);
for(const [src,record]of Object.entries(fixture.fontFiles)){
 const bytes=await readFile(root+'fonts/'+record.file);assert.equal(hash(bytes),record.sha256);assert.equal(bytes.length,record.bytes);files.set(src,{...record,bytes});
}
assert.equal(files.size,8);
const probeFiles=new Map(fixture.fontProbes.flatMap(p=>Object.entries(p.files)));
assert.equal(probeFiles.size,8);
const observations=[],refusals=[],offOrigin=[],requests=[],nativeFacts=[];let browser,origin,fault,active;
const server=http.createServer((request,response)=>{
 const src=new URL(request.url,origin).pathname;requests.push({case:active,src});
 if(src.startsWith('/probe/')){const probe=fixture.fontProbes[Number(src.slice(7))];if(probe){response.writeHead(200,{'Content-Type':'text/html; charset=UTF-8','Content-Security-Policy':probe.csp});response.end(fault?.kind==='missing-css'?probe.html.replace(/@font-face \{[^}]*\}/g,''):probe.html);return;}}
 const canonical=probeFiles.get(src)??src,file=files.get(canonical);if(file){if(fault?.src===canonical&&fault.kind==='withheld'){response.writeHead(404);response.end();return;}response.writeHead(200,{'Content-Type':'font/woff2','X-Content-Type-Options':'nosniff'});response.end(fault?.src===canonical?Buffer.from('wOF2 corrupt negative control'):file.bytes);return;}
 response.writeHead(src==='/favicon.ico'?204:404);response.end();
});
try{
 await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));origin='http://site-fonts.test:'+server.address().port;
 const pins=await pinOrigins([origin],async()=>[{address:'127.0.0.1',family:4}]);browser=await chromium.launch({headless:true,args:['--host-resolver-rules='+resolverRules(pins)]});
 const observed={async newContext(options){const context=await browser.newContext(options),newPage=context.newPage.bind(context);context.on('request',r=>{if(new URL(r.url()).origin!==origin)offOrigin.push(new URL(r.url()).origin);});
  context.newPage=async()=>{const page=await newPage(),screenshot=page.screenshot.bind(page),received=[];
   page.on('response',r=>{const requested=new URL(r.url()).pathname,src=probeFiles.get(requested)??requested;if(files.has(src)&&r.status()===200)received.push(r.body().then(bytes=>({src,requested,sha256:hash(bytes),bytes:bytes.length})));});
   page.screenshot=async options=>{assert.equal(fault,undefined,'Native refusal must precede screenshot');
    const cdp=await context.newCDPSession(page);await cdp.send('DOM.enable');await cdp.send('CSS.enable');const {root:dom}=await cdp.send('DOM.getDocument'),glyphs=[];
    for(let i=0;i<fixture.fontProbes[active].required.length;i++){const {nodeId}=await cdp.send('DOM.querySelector',{nodeId:dom.nodeId,selector:`[data-cms="probe-${i}"]`});const {fonts}=await cdp.send('CSS.getPlatformFontsForNode',{nodeId});assert.ok(fonts.some(f=>f.isCustomFont&&f.glyphCount>0));glyphs.push({node:'probe-'+i,fonts});}
    await cdp.detach();const bodies=await Promise.all(received);for(const body of bodies)assert.equal(body.sha256,files.get(body.src).sha256);
    observations.push({probe:active,manifestSha256:fixture.fontProbes[active].manifestSha256,glyphs,received:bodies,at:'actual native SDK screenshot boundary'});return screenshot(options);
   };return page;
  };return context;
 }};
 const request=i=>readCaptureRequest({url:origin+'/probe/'+i,widths:[375],full_page:false,measure:true,wait_for_ready_attribute:true,require_fonts:fixture.fontProbes[i].required,timeout_ms:30000});
 for(let i=0;i<fixture.fontProbes.length;i++){active=i;const probe=fixture.fontProbes[i];assert.match(probe.csp,/script-src 'none'/);assert.match(probe.csp,/font-src 'self'/);assert.ok(!probe.html.includes('fonts.gstatic.com')&&!probe.html.includes('<script'));
  const result=await capture(observed,[origin],request(i));assert.equal(result.captures[0].facts.fonts_measured,true);nativeFacts.push({manifestSha256:probe.manifestSha256,...result.captures[0].facts});
 }
 const serif=fixture.cases.premium.fonts.assets['google:Source Serif 4'];active=fixture.fontProbes.findIndex(p=>p.manifestSha256===serif.manifestSha256);assert.ok(active>=0);
 for(const control of [{kind:'missing-css'},{kind:'withheld',src:serif.faces[0].src},{kind:'corrupt',src:serif.faces.at(-1).src}]){fault=control;const count=observations.length;await assert.rejects(()=>capture(observed,[origin],request(active)),error=>{assert.equal(error.code,'capture_fonts_failed');refusals.push({...control,code:error.code,...error.details});return true;});assert.equal(observations.length,count);}
 assert.deepEqual(offOrigin,[]);assert.equal(observations.flatMap(o=>o.glyphs).length,8);
 assert.deepEqual([...new Set(observations.flatMap(o=>o.received.map(r=>r.src)))].sort(),[...files.keys()].sort());
 const installed=JSON.parse(await readFile(path('../../vendor/composer/installed.json'),'utf8'));
 const evidence={status:'PASS',chromium:browser.version(),platform:process.platform,packages:installed.packages.filter(p=>['particle-academy/prism-browser','particle-academy/fancy-cms'].includes(p.name)).map(p=>({name:p.name,version:p.version,reference:p.source?.reference})),observations,nativeFacts,refusals,offOrigin,requests};
 await writeFile(output+'evidence.json',JSON.stringify(evidence,null,2)+'\n');console.log(JSON.stringify({status:'PASS',decodedFiles:8,nativeRefusals:refusals.length,offOrigin:0,output}));
}finally{if(browser)await browser.close();server.closeAllConnections();await new Promise(resolve=>server.close(resolve));}
