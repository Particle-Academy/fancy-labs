// Test-only replacement consumer. It exercises the REAL callers and servers,
// and deliberately refuses any benchmark verdict or package credit.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { randomUUID } from 'node:crypto';

const project=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'../..');
const scripts=new Set(['lanes/node/kit-site/inspect.mjs','lanes/node/kit-site/copilot.mjs','lanes/node/judging/gates.mjs'].map(name=>path.join(project,name)));
if(scripts.has(path.resolve(process.argv[1]??''))){
  const root=process.env.FLABS_TEST_KIT_LOG_ROOT;
  assert.ok(root&&fs.realpathSync(root).startsWith(path.join(project,'storage/framework/testing')+path.sep));
  const job=JSON.parse(fs.readFileSync(process.argv[2],'utf8'));
  const active=JSON.parse(fs.readFileSync(path.join(root,'active-run.json'),'utf8'));
  assert.equal(new URL(job.origin).hostname,'127.0.0.1');
  assert.equal(job.origin,active.origin);
  const tag=path.basename(process.argv[1],'.mjs');
  const token='fixture-'+tag+'-'+randomUUID();
  const log=path.join(active.dir,'php-server.log');
  const ssrLog=path.join(active.dir,'ssr-server.log');
  const metadata=(name='php')=>JSON.parse(fs.readFileSync(path.join(active.dir,name+'-server.log.meta.json'),'utf8'));
  const before=metadata().seen_bytes;
  const ssrBefore=metadata('ssr').seen_bytes;
  const response=await fetch(job.origin+'/emit?token='+token,{signal:AbortSignal.timeout(2000)});
  assert.equal(response.status,200);await response.text();
  const ssrPort=Number(fs.readFileSync(path.join(active.dir,'ssr-port.txt'),'utf8'));
  assert.ok(Number.isInteger(ssrPort)&&ssrPort>0&&ssrPort<65536);
  const ssrResponse=await fetch('http://127.0.0.1:'+ssrPort+'/emit?token='+token,{signal:AbortSignal.timeout(2000)});
  assert.equal(ssrResponse.status,200);await ssrResponse.text();
  const deadline=Date.now()+2000;
  let observed=false,meta,ssrMeta,ssrObserved=false;
  do{
    meta=metadata();
    ssrMeta=metadata('ssr');
    const ssrText=fs.readFileSync(ssrLog,'utf8');
    ssrObserved=ssrMeta.seen_bytes>ssrBefore&&ssrText.includes(token+'-out')&&ssrText.includes(token+'-err')&&ssrMeta.complete===false;
    observed=meta.seen_bytes>before&&fs.readFileSync(log,'utf8').includes(token)&&meta.complete===false&&ssrObserved;
    if(!observed)await new Promise(resolve=>setTimeout(resolve,20));
  }while(!observed&&Date.now()<deadline);
  const proof={fixture_application_only:true,observed_while_alive:observed,token,seen_before:before,seen_after:meta.seen_bytes,
    complete_before_exit:meta.complete,ssr_observed_while_alive:ssrObserved,ssr_seen_before:ssrBefore,ssr_seen_after:ssrMeta.seen_bytes,
    ssr_complete_before_exit:ssrMeta.complete,server_run:active.dir,origin:active.origin,diagnostics:job.diagnostics??null,paid_calls:0};
  fs.writeFileSync(path.join(path.dirname(process.argv[3]),tag+'-pump-proof.json'),JSON.stringify(proof));
  fs.writeFileSync(process.argv[3],JSON.stringify({errors:['FIXTURE_ONLY_LOG_CONSUMER'],pages:[],acceptance:[],coverage:{packages:[],scripts:0,unmapped:[]},
    connected:false,steps:[],routes:[],site:[],validator:null,fixture_application_only:true}));
  process.exit(observed?0:71);
}
