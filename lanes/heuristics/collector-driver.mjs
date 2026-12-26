/** One finite browser, real cross-origin HTTP, installed consumer bytes and private PHP/SQLite. */
import {createServer} from 'node:http';
import {readFileSync, writeFileSync} from 'node:fs';
import {resolve, sep} from 'node:path';
import {pathToFileURL} from 'node:url';
import {spawn} from 'node:child_process';
import {createInterface} from 'node:readline';
import {once} from 'node:events';
import {createHash} from 'node:crypto';

const job = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const output = process.argv[3];
const result = {schema:'flabs.heuristics-collector.v1', errors:[], browser_count:0, candidate:job.fixture.identity,
  measurements:{}, variants:{}, teardown:{host_exit:null, frontend_closed:false, browser_closed:false}};
const root = resolve(job.fixture.dir, 'node_modules/@particle-academy/fancy-heuristics-js/dist');
const sleep = ms => new Promise(done => setTimeout(done, ms));
let frontend, browser, host, hostClosed;
let stderr = '', stdout = '';

async function state() {
  const response = await fetch(result.server_origin+'/lab/state', {signal:AbortSignal.timeout(job.poll_timeout*1000)});
  if (!response.ok) throw new Error('The private PHP state endpoint failed.');
  return response.json();
}
function siteState(value, key) {
  return {requests:value.requests.filter(r => r.method==='POST' && JSON.parse(r.body).siteKey===key),
    events:value.events.filter(e => e.site_key===key), sessions:value.sessions.filter(s => s.site_key===key)};
}
async function snapshot(key) {return siteState(await state(), key);}
async function until(key, count) {
  const end = Date.now()+job.poll_timeout*1000;
  let value;
  do {
    value = await snapshot(key);
    if (value.events.length>=count) return value;
    if (result.errors.length) throw new Error('Browser or host error; see retained diagnostics.');
    await sleep(30);
  } while(Date.now()<end);
  return value; // Missing events remain a named structural failure, never a pass.
}

async function initialize(page, variant, key, options={}) {
  if (variant==='script') {
    await page.addScriptTag({url:result.origin+'/sdk/fancy-heuristics.global.min.js'});
  }
  await page.evaluate(async ({variant,key,endpoint,options}) => {
    const sdk = variant==='npm' ? await import('/sdk/index.js') : window.FancyHeuristics;
    const collectorOptions = {siteKey:key, endpoint, consent:'denied', collect:'analytics', flushMs:60000,
      viewDelayMs:1, track:{pageview:true,click:true,dwell:false,scroll:false,pointer:false,agent:false},
      route:() => ({name:'lab-fixture', pattern:'/invites/accept/RouteSecret987654321'}), ...options};
    if (options.throwing) collectorOptions.redactPaths = () => {throw new Error('fixture redaction refusal');};
    window.collector = sdk.createCollector(collectorOptions);
    window.collector.start();
  }, {variant,key,endpoint:result.server_origin+'/heuristics',options});
}
async function grant(page) {
  await page.evaluate(() => window.collector.setConsent(true));
  await sleep(20);
}
async function flush(page) {await page.evaluate(() => window.collector.flush());}
async function stop(page) {await page.evaluate(() => window.collector?.stop());}
async function quiet(key) {await sleep(job.quiet_ms);return snapshot(key);}

async function measure(page, variant, session) {
  const coverage = await session.send('Profiler.takePreciseCoverage');
  let observed = result.measurements[variant] ?? {modules:{}};
  const current = {modules:{}};
  for (const entry of coverage.result) {
    if (!entry.url.startsWith(result.origin+'/sdk/')) continue;
    const file = 'dist/'+entry.url.slice((result.origin+'/sdk/').length);
    if (!job.fixture.modules[file]) throw new Error('Executed a collector module outside its installed manifest.');
    const {scriptSource} = await session.send('Debugger.getScriptSource', {scriptId:entry.scriptId});
    const found = {file,sha256:createHash('sha256').update(scriptSource).digest('hex'),bytes:Buffer.byteLength(scriptSource),functions:entry.functions};
    current.modules[file] = found;
    const previous = observed.modules[file];
    if (previous && (previous.sha256!==found.sha256 || previous.bytes!==found.bytes)) throw new Error('Two collector copies have different bytes.');
    observed.modules[file] = previous ? {...found,functions:[...previous.functions,...found.functions]} : found;
  }
  const entry = variant==='npm' ? 'dist/index.js' : 'dist/fancy-heuristics.global.min.js';
  result.measurements[variant] = {...observed,...observed.modules[entry]};
  await session.send('Profiler.stopPreciseCoverage');
  return {...current,...current.modules[entry]};
}

async function scenario(variant, name, action) {
  const key = variant+'-'+name;
  const context = await browser.newContext();
  context.on('request', request => {
    if (!['localhost','127.0.0.1'].includes(new URL(request.url()).hostname)) result.errors.push('A non-loopback browser request was attempted.');
  });
  context.on('requestfailed', request => {
    const text = request.failure()?.errorText;
    if (text!=='net::ERR_ABORTED') result.errors.push('Browser request: '+text);
  });
  const page = await context.newPage();
  page.setDefaultTimeout(job.poll_timeout*1000);
  page.on('pageerror', error => result.errors.push(String(error)));
  page.on('console', message => {
    if (message.type()==='warning' && name==='shared-0013-consent-denied-by-default'
      && /^\[fancy-heuristics\] No `consent` option/.test(message.text())) return;
    if (['warning','error'].includes(message.type())) result.errors.push(message.text());
  });
  const cdp = await context.newCDPSession(page);
  await cdp.send('Profiler.enable');
  await cdp.send('Debugger.enable');
  await cdp.send('Profiler.startPreciseCoverage', {callCount:true,detailed:true});
  try {
    const observations = await action(page,key);
    const captured = {...await quiet(key), ...observations};
    result.variants[variant][name] = captured;
    return {...captured,measurement:await measure(page,variant,cdp)};
  } finally {await context.close();}
}

/** The row supplies only actions and inputs. Expectations never enter this process. */
async function sharedRow(variant, row) {
  const capture = await scenario(variant,'shared-'+row.id,async (page,key) => {
    await page.goto(result.origin+'/fixture');
    await page.setContent('<!doctype html><meta charset="utf-8"><title>Fixture</title><button>Button</button><div>container-sentinel<input type="password" value="input-sentinel"></div>');
    await page.evaluate(input => {
      document.title=input.title??'Fixture';
      if (input.buttonName) document.querySelector('button').setAttribute('aria-label',input.buttonName);
    },row.input);
    if (variant==='script') await page.addScriptTag({url:result.origin+'/sdk/fancy-heuristics.global.min.js'});
    await page.evaluate(async ({variant,key,endpoint,input}) => {
      const sdk=variant==='npm'?await import('/sdk/index.js'):window.FancyHeuristics;
      const options={siteKey:key,endpoint,spa:false,flushMs:60000,
        track:{pageview:true,click:input.actions.some(action=>action.startsWith('click')),dwell:false,scroll:false,pointer:false,agent:false},
        ...(input.consent==='absent'?{}:{consent:input.consent})};
      window.collector=sdk.createCollector(options);
    },{variant,key,endpoint:result.server_origin+'/heuristics',input:row.input});
    try {
      for (const action of row.input.actions) {
        if (action==='click') await page.getByRole('button').click();
        else if (action==='clickInput') await page.locator('input').click();
        else await page.evaluate(action=>{
          if (action==='start') window.collector.start();
          else if (action==='deny') window.collector.setConsent(false);
          else if (action==='flush') window.collector.flush();
          else if (action==='stop') window.collector.stop();
          else throw new Error('Unknown shared collector action: '+action);
        },action);
      }
    } finally {await stop(page);}
    return {id:row.id,errors:[]};
  });
  return {id:row.id,requests:capture.requests,errors:capture.errors,measurement:capture.measurement};
}

async function run() {
  frontend = createServer((req,res) => {
    const path = new URL(req.url, 'http://localhost').pathname;
    if (path.startsWith('/sdk/')) {
      const file = resolve(root,decodeURIComponent(path.slice(5)));
      if (!file.startsWith(root+sep)) {res.writeHead(403).end();return;}
      try {res.writeHead(200,{'content-type':'text/javascript'}).end(readFileSync(file));}
      catch {res.writeHead(404).end();}
      return;
    }
    if (path==='/favicon.ico') {res.writeHead(204).end();return;}
    res.writeHead(200,{'content-type':'text/html','referrer-policy':'unsafe-url'}).end('<!doctype html><meta charset="utf-8"><title>Collector fixture</title><button data-handle="fixture-activate">Activate</button><a href="/safe">Next page</a>');
  });
  frontend.listen(0,'127.0.0.1');
  await once(frontend,'listening');
  result.origin = 'http://localhost:'+frontend.address().port;
  const hostJob = {...job, origin:result.origin};
  writeFileSync(resolve(job.out,'collector-host-job.json'),JSON.stringify(hostJob));
  host = spawn(job.php,[job.host_script,resolve(job.out,'collector-host-job.json')],{stdio:['pipe','pipe','pipe'],windowsHide:true});
  hostClosed = new Promise(done => host.once('close',(code,signal) => done({code,signal})));
  host.stderr.on('data',chunk => {stderr+=chunk;});
  host.stdout.on('data',chunk => {stdout+=chunk;});
  const port = await new Promise((done,reject) => {
    const timer = setTimeout(() => reject(new Error('The private PHP host did not announce readiness.')),job.ready_timeout*1000);
    const lines = createInterface({input:host.stdout});
    host.once('error',error => {clearTimeout(timer);reject(error);});
    host.once('exit',code => {clearTimeout(timer);reject(new Error('PHP host exited before readiness: '+code));});
    lines.once('line',line => {
      clearTimeout(timer);
      try {const value=JSON.parse(line);if (!Number.isInteger(value.listening)||value.listening<1) throw new Error('Invalid host port');done(value.listening);}
      catch(error) {reject(error);}
    });
  });
  result.server_origin = 'http://localhost:'+port;
  result.server = (await state()).server;
  const {chromium} = await import(pathToFileURL(job.playwright).href);
  browser = await chromium.launch({headless:true,timeout:job.ready_timeout*1000,
    args:['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1'],...(job.executablePath?{executablePath:job.executablePath}:{})});
  result.browser_count++;
  const shared=job.conformance;
  if (!shared || shared.row_count!==5 || shared.cases?.length!==5
    || JSON.stringify(shared.cases.map(row=>row.id))!==JSON.stringify(shared.row_ids)) throw new Error('Incomplete shared browser row job.');
  result.conformance={suite:shared.suite,version:shared.version,row_ids:shared.row_ids,row_count:shared.row_count,variants:{npm:[],script:[]}};
  for (const variant of ['npm','script']) {
    result.variants[variant]={};
    await scenario(variant,'consent',async (page,key) => {
      await page.goto(result.origin+'/home');
      await initialize(page,variant,key);
      await page.getByRole('button').click();
      await flush(page);
      const denied = await quiet(key);
      await grant(page);
      await page.getByRole('button').click();
      await page.evaluate(() => {
        window.collector.track('engage.scroll',{scrollPct:25});
        window.collector.track('engage.time',{dwellMs:1000});
      });
      await flush(page);
      await until(key,4);
      await stop(page);
      return {denied_requests:denied.requests,denied_events:denied.events};
    });
    await scenario(variant,'navigation',async (page,key) => {
      await page.goto(result.origin+'/home');
      await initialize(page,variant,key);
      await grant(page);await flush(page);await until(key,1);
      for (const [path,count] of [['/reset-password/MadeUpToken123456789',2],['/reset-password/MadeUpToken123456789',2],['/reset-password/AnotherToken987654321',3],['/done',4]]) {
        await page.evaluate(path => history.pushState({},'',path),path);
        await sleep(20);await flush(page);await until(key,count);
      }
      await stop(page);return {};
    });
    await scenario(variant,'privacy',async (page,key) => {
      await page.goto(result.origin+'/reset-password/MadeUpToken123456789');
      await initialize(page,variant,key);await grant(page);await flush(page);await until(key,1);await stop(page);
      await page.goto(result.origin+'/reset-password/ReferrerToken246813579');
      await page.getByRole('link',{name:'Next page'}).click();
      const observed_referrer = await page.evaluate(() => document.referrer);
      await initialize(page,variant,key);await grant(page);await flush(page);await until(key,2);await stop(page);
      return {observed_referrer};
    });
    await scenario(variant,'exclusions',async (page,key) => {
      await page.goto(result.origin+'/reset-password/opaque');
      const options = {excludePaths:['/reset-password/*']};
      await initialize(page,variant,key,options);await grant(page);await flush(page);
      for (const path of ['/RESET-PASSWORD/opaque','/%72eset-password/opaque','/reset-password']) {
        await page.evaluate(path => history.pushState({},'',path),path);await sleep(20);await flush(page);
      }
      const denied = await quiet(key);await stop(page);
      await page.goto(result.origin+'/reset-password/opaque');
      await page.getByRole('link',{name:'Next page'}).click();
      const observed_referrer = await page.evaluate(() => document.referrer);
      await initialize(page,variant,key,options);await grant(page);await flush(page);await until(key,1);await stop(page);
      return {denied_requests:denied.requests,denied_events:denied.events,observed_referrer};
    });
    await scenario(variant,'throwing',async (page,key) => {
      await page.goto(result.origin+'/reset-password/MadeUpToken123456789');
      await initialize(page,variant,key,{throwing:true});await grant(page);await page.getByRole('button').click();await flush(page);await stop(page);return {};
    });
    await scenario(variant,'disabled',async (page,key) => {
      await page.goto(result.origin+'/reset-password/MadeUpToken123456789');
      await initialize(page,variant,key,{redactPaths:false});await grant(page);await flush(page);await until(key,1);await stop(page);return {};
    });
    for (const row of shared.cases) result.conformance.variants[variant].push(await sharedRow(variant,row));
  }
}

try {await run();}
catch(error) {result.errors.push(String(error?.stack??error));}
finally {
  if (browser) {try {await browser.close();result.teardown.browser_closed=true;}catch(error){result.errors.push(String(error));}}
  if (frontend) {try {await new Promise((done,reject) => frontend.close(error => error?reject(error):done()));result.teardown.frontend_closed=true;}catch(error){result.errors.push(String(error));}}
  if (host) {
    if (result.server_origin) {
      try {await fetch(result.server_origin+'/lab/shutdown',{method:'POST',signal:AbortSignal.timeout(job.shutdown_timeout*1000)});}
      catch(error) {result.errors.push('PHP shutdown: '+String(error));}
    }
    host.stdin.end();let timer;
    try {const closed = await Promise.race([hostClosed,new Promise((_,reject) => {timer=setTimeout(() => reject(new Error('PHP host did not drain.')),job.shutdown_timeout*1000);})]);result.teardown.host_exit=closed.code;}
    catch(error) {host.kill();result.errors.push(String(error));}
    finally {clearTimeout(timer);}
    writeFileSync(resolve(job.out,'collector-host.log'),stdout+'\n'+stderr);
    if (stderr) result.errors.push('PHP host wrote stderr; see collector-host.log.');
  }
  writeFileSync(output,JSON.stringify(result,null,2));
}
process.exitCode = result.errors.length?1:0;
