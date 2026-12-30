// Real Inspector + Chromium against an owned HTTP fixture. No model, database,
// candidate, Genie site/process/service/flow, or external request is needed.
// node tests/browser/kit-inspector-diagnostics.mjs <playwright/index.mjs> <output>
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { connect } from 'node:net';
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, isAbsolute, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const [, , playwright, output] = process.argv;
assert.ok(playwright && isAbsolute(playwright) && existsSync(playwright), 'Pass an existing Playwright module; never download a browser here.');
assert.ok(output && isAbsolute(output) && !existsSync(output), 'Use a fresh owned output directory.');
mkdirSync(join(output, 'host/public'), { recursive: true });
const state = { submissions: 0, beacons: 0, cancelledBodies: 0, actions: [], requests: [] };
const shell = (body) => `<!doctype html><html><head><title>Inspector fixture</title><link rel="icon" href="data:,"></head><body>${body}</body></html>`;
const brokenScript = (name) => `<script>console.error('${name}-sentinel')</script><script src="/missing-${name}.js"></script>`;
const form = (route, error = false) => shell(`<div data-cms-island="kit:Form"><form action="${route}" method="post" noValidate data-kit-form="contact"><label>Email<input name="email" type="email"${error ? ' aria-invalid="true"' : ''}></label>${error ? '<p role="alert">Email is required</p>' : '<p id="error"></p>'}<button type="submit">Send</button></form></div>${route === '/form-broken' ? brokenScript('form-bundle') : '<script src="/form-client.js"></script>'}`);
const formClient = `
const form = document.querySelector('form');
form.addEventListener('submit', async event => {
  event.preventDefault();
  const endpoint = new URL(form.action).pathname;
  if (!form.elements.email.value && endpoint === '/form-wrong-422') await fetch('/unrelated-validation', {method:'POST'}).then(response=>response.json());
  const response = await fetch(endpoint, {method:'POST',headers:{'Content-Type':'application/json','X-Fixture-Mounted':'yes'},body:JSON.stringify({email:form.elements.email.value})});
  await response.json(); // Complete this fixture's response before navigating.
  if(response.status===422){
    if(endpoint==='/form-delayed') await new Promise(resolve=>setTimeout(resolve,2100));
    if(endpoint!=='/form-no-error') {
      const error=document.getElementById('error');
      if(endpoint!=='/form-unexposed') {form.elements.email.setAttribute('aria-invalid','true');error.setAttribute('role','alert');}
      error.textContent='Email is required';
    }
  }
  else {
    if(endpoint==='/form-aborted') {
      const pending = await fetch('/cancel-body'); // Headers are a barrier: the real response is in flight.
      pending.text().catch(()=>{}); // Navigation cancels this unfinished body.
    }
    if(endpoint==='/form-http-500') await fetch('/actual-500').then(response=>response.json());
    if(endpoint==='/form-disconnected') await fetch('/disconnect').catch(()=>{});
    location.assign('/thanks');
  }
});
// This is the fixture consumer's actual client initialization, never SSR markup.
form.closest('[data-cms-island]').setAttribute('data-cms-island-ready','kit:Form');
`;
const consent = shell(`<button id="prefs">Preferences</button><div role="dialog" hidden>Privacy choices</div><button id="accept">Accept</button><script>
const dialog=document.querySelector('[role=dialog]');document.getElementById('prefs').onclick=()=>{dialog.hidden=false};document.addEventListener('keydown',e=>{if(e.key==='Escape')dialog.hidden=true});document.getElementById('accept').onclick=()=>fetch('/beacon',{method:'POST'});
</script>${brokenScript('consent-feature')}`);
const send = (response, status, body, type = 'text/html') => { response.writeHead(status, { 'Content-Type': `${type}; charset=utf-8` }); response.end(body); };
const server = createServer(async (request, response) => {
  const path = new URL(request.url, 'http://fixture.test').pathname;
  state.requests.push({ method: request.method, path });
  if (path === '/__lab/counts') return send(response, 200, JSON.stringify({ submissions: state.submissions, beacons: state.beacons }), 'application/json');
  if (path === '/form-client.js') return send(response, 200, formClient, 'application/javascript');
  if (path.startsWith('/missing-')) return send(response, 503, '// The fixture bundle is deliberately unavailable.', 'application/javascript');
  if (path === '/thanks') return send(response, 200, shell('<main>Thanks</main>'));
  if (path === '/beacon') { state.beacons++; return send(response, 204, ''); }
  if (path === '/unrelated-validation') return send(response, 422, '{}', 'application/json');
  if (path === '/cancel-body') {
    response.writeHead(200, {'Content-Type':'application/octet-stream'});
    response.write('unfinished-body');
    response.once('close',()=>{state.cancelledBodies++;});
    return;
  }
  if (path === '/actual-500') return send(response, 500, '{}', 'application/json');
  if (path === '/disconnect') { request.socket.destroy(); return; }
  if (['/form-broken','/form-healthy','/form-wrong-422','/form-aborted','/form-http-500','/form-disconnected','/form-delayed','/form-no-error','/form-unexposed','/form-stores-empty'].includes(path)) {
    if (request.method === 'GET') return send(response, 200, form(path));
    let body = ''; for await (const chunk of request) body += chunk;
    const data = request.headers['content-type']?.includes('application/json') ? JSON.parse(body) : Object.fromEntries(new URLSearchParams(body));
    state.actions.push({ path, empty: !data.email, mounted: request.headers['x-fixture-mounted'] === 'yes' });
    if (!data.email) {
      if(path==='/form-stores-empty') state.submissions++;
      return send(response, 422, path === '/form-broken' ? form(path, true) : '{}', path === '/form-broken' ? 'text/html' : 'application/json');
    }
    state.submissions++;
    if (path === '/form-broken') { response.writeHead(303, { Location: '/thanks' }); return response.end(); }
    return send(response, 201, '{}', 'application/json');
  }
  if (path === '/island-missing') return send(response, 200, shell(`<p>No island</p>${brokenScript('island-missing')}`));
  if (path === '/island-empty') return send(response, 200, shell(`<div data-cms-island="fixture:Unknown" style="width:0;height:0"></div>${brokenScript('island-empty')}`));
  if (path === '/island-present') return send(response, 200, shell(`<div data-cms-island="fixture:Unknown" style="width:200px;height:100px">Unsupported consumer</div>${brokenScript('island-present')}`));
  if (path === '/consent-missing') return send(response, 200, shell(`<p>No banner</p>${brokenScript('consent-missing')}`));
  if (path === '/consent-present') return send(response, 200, consent);
  if (path === '/burst') return send(response, 200, shell(`<script>for(let n=0;n<20;n++)console.error('burst-'+n+' '+String.fromCodePoint(0x1f9ea).repeat(500));throw new Error('burst-page-error')</script>`));
  return send(response, 404, shell('Not found'));
});

let child, port, timedOut = false;
const failures = [];
const check = (name, run) => { try { run(); console.log(`ok ${name}`); } catch (error) { failures.push({ name, message: error.message }); console.log(`FAIL ${name}: ${error.message}`); } };
const result = { mode: 'finite owned HTTP fixture and real Inspector', paid_calls: 0, live_changes: 0, fixture_application_only: true };
try {
  await new Promise((resolve, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', resolve); });
  port = server.address().port;
  const origin = `http://127.0.0.1:${port}`;
  const acceptance = [
    { id: 'broken-form', type: 'form', page: '/form-broken', form: 'contact', valid: { email: 'native@example.test' }, success: '/thanks' },
    { id: 'healthy-form', type: 'form', page: '/form-healthy', form: 'contact', valid: { email: 'native@example.test' }, success: '/thanks' },
    { id: 'wrong-422-form', type: 'form', page: '/form-wrong-422', form: 'contact', valid: { email: 'native@example.test' }, success: '/thanks' },
    ...['aborted','http-500','disconnected'].map(kind=>({id:`form-${kind}`,type:'form',page:`/form-${kind}`,form:'contact',valid:{email:'native@example.test'},success:'/thanks'})),
    ...['delayed','no-error','unexposed','stores-empty'].map(kind=>({id:`form-${kind}`,type:'form',page:`/form-${kind}`,form:'contact',valid:{email:'native@example.test'},success:'/thanks'})),
    ...['missing', 'empty', 'present'].map(kind => ({ id: `island-${kind}`, type: 'island', page: `/island-${kind}`, island: 'fixture:Unknown' })),
    {id:'island-exception',type:'island',page:'/island-present',island:'fixture:Invalid"]'},
    ...['missing', 'present'].map(kind => ({ id: `consent-${kind}`, type: 'consent', page: `/consent-${kind}` })),
    { id: 'burst', type: 'island', page: '/burst', island: 'fixture:Unknown' },
  ];
  const job = { origin, hostDir: join(output, 'host'), playwright, pages: [{route:'/burst',facts:[]}], widths: [1280], acceptance,
    axe:join(root,'resources/kit-site/axe/axe.min.js'),screenshots:join(output,'screenshots'),
    diagnostics: { max_entries: 3, max_text_chars: 80, summary_entries: 2, hydration_timeout_ms: 500, validation_timeout_ms: 3500, island_timeout_ms: 500 }, hiddenIslands: {} };
  writeFileSync(join(output, 'job.json'), JSON.stringify(job, null, 2));
  child = spawn(process.execPath, [join(root, 'lanes/node/kit-site/inspect.mjs'), join(output, 'job.json'), join(output, 'inspection.json')], { cwd: root, env: process.env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
  let log = ''; child.stdout.on('data', data => { log += data; }); child.stderr.on('data', data => { log += data; });
  const timer = setTimeout(() => { timedOut = true; child.kill(); }, 90000);
  const exit = await new Promise((resolve, reject) => { child.once('error', reject); child.once('exit', resolve); });
  clearTimeout(timer); writeFileSync(join(output, 'inspector.log'), log);
  assert.equal(timedOut, false, 'The owned fixture hit its finite child deadline.');
  assert.equal(exit, 0, log);
  const inspection = JSON.parse(readFileSync(join(output, 'inspection.json'), 'utf8'));
  assert.deepEqual(inspection.errors, [], 'A setup failure cannot count as a regression assertion.');
  const rows = Object.fromEntries(inspection.acceptance.map(row => [row.id, row]));
  // Preconditions, outside check(): an absent native abort or broken form is
  // setup failure, never a valid assertion red for the cancellation predicate.
  const cancelled = rows['form-aborted'];
  const cancelledIndex = cancelled.diagnostics.failed.findIndex(message=>message.includes('net::ERR_ABORTED') && message.includes('/cancel-body'));
  assert.ok(cancelledIndex>=0,'Fixture must observe an actual navigation-cancelled request.');
  assert.ok(cancelled.hydrated && cancelled.errorShown && cancelled.errorExposed);
  assert.match(cancelled.detail,/valid submit stored 1 row\(s\) and landed on \/thanks/);
  assert.ok(state.cancelledBodies>=1,'The native response must actually close.');
  check('an SSR-only form with a failed bundle is refused before any keypress', () => {
    assert.equal(rows['broken-form'].pass, false, 'Server-side fallback must not fake hydration.');
    assert.equal(rows['broken-form'].hydrated, false);
    assert.equal(rows['broken-form'].failure, 'not_hydrated');
    assert.equal(state.actions.filter(row => row.path === '/form-broken').length, 0, 'No action retry or unhydrated submit.');
  });
  check('a mounted functional form still satisfies every original rule', () => {
    assert.equal(rows['healthy-form'].pass, true, rows['healthy-form'].detail);
    assert.equal(rows['healthy-form'].hydrated, true);
    assert.equal(rows['healthy-form'].errorShown, true);
    assert.equal(rows['healthy-form'].errorExposed, true);
    assert.deepEqual(state.actions.filter(row => row.path === '/form-healthy'), [
      { path: '/form-healthy', empty: true, mounted: true }, { path: '/form-healthy', empty: false, mounted: true },
    ]);
  });
  check('an unrelated422 during empty validation remains an unexpected failure', () => {
    const row = rows['wrong-422-form'];
    assert.equal(row.pass, false, 'A different endpoint must not inherit the form validation exception.');
    assert.equal(row.hydrated, true);
    assert.equal(row.errorShown, true);
    assert.equal(row.errorExposed, true);
    assert.match(row.detail, /valid submit stored 1 row/);
    const index = row.diagnostics.failed.findIndex(message => message.includes('/unrelated-validation'));
    assert.ok(index >= 0, 'Keep the unrelated422 as evidence.');
    assert.equal(row.diagnostics.expected.failed.some(item => item.index === index), false);
    assert.deepEqual(state.actions.filter(action => action.path === '/form-wrong-422'), [
      { path: '/form-wrong-422', empty: true, mounted: true }, { path: '/form-wrong-422', empty: false, mounted: true },
    ]);
  });
  check('delayed accessible validation is observed before valid data is entered',()=>{
    const row=rows['form-delayed'];
    assert.equal(row.pass,true,row.detail);
    assert.ok(row.errorShown && row.errorExposed);
    assert.deepEqual(state.actions.filter(action=>action.path==='/form-delayed'),[
      {path:'/form-delayed',empty:true,mounted:true},{path:'/form-delayed',empty:false,mounted:true},
    ]);
  });
  check('a missing validation message still fails within its configured bound',()=>{
    const row=rows['form-no-error'];
    assert.equal(row.pass,false);
    assert.equal(row.errorShown,false);
    assert.equal(row.errorExposed,false);
    assert.match(row.detail,/empty submit refused with NO error shown/);
  });
  check('a visible but inaccessible validation message still fails',()=>{
    const row=rows['form-unexposed'];
    assert.equal(row.pass,false);
    assert.equal(row.errorShown,true);
    assert.equal(row.errorExposed,false);
    assert.match(row.detail,/NOT exposed/);
  });
  check('storing an empty submission still fails after visible accessible validation',()=>{
    const row=rows['form-stores-empty'];
    assert.equal(row.pass,false);
    assert.ok(row.errorShown && row.errorExposed);
    assert.match(row.detail,/empty submit NOT refused/);
  });
  check('a valid submit keeps its cancelled request visible without failing the item',()=>{
    assert.equal(cancelled.pass,true,cancelled.detail);
    const expected=cancelled.diagnostics.expected.failed.find(item=>item.index===cancelledIndex);
    assert.ok(expected && /cancel/i.test(expected.reason),'Keep the reason beside the original failed request.');
  });
  check('a real HTTP500 still fails an otherwise valid submit',()=>{
    const row=rows['form-http-500'];
    assert.ok(row.hydrated && row.errorShown && row.errorExposed);
    assert.match(row.detail,/valid submit stored 1 row\(s\) and landed on \/thanks/);
    const index=row.diagnostics.failed.findIndex(message=>message.startsWith('500 ') && message.includes('/actual-500'));
    assert.ok(index>=0,'The real HTTP500 must be recorded.');
    assert.equal(row.diagnostics.expected.failed.some(item=>item.index===index),false);
    assert.equal(row.pass,false);
  });
  check('a real connection failure still fails an otherwise valid submit',()=>{
    const row=rows['form-disconnected'];
    assert.ok(row.hydrated && row.errorShown && row.errorExposed);
    assert.match(row.detail,/valid submit stored 1 row\(s\) and landed on \/thanks/);
    const index=row.diagnostics.failed.findIndex(message=>message.includes('/disconnect') && /ERR_(EMPTY_RESPONSE|CONNECTION_RESET|FAILED)/.test(message));
    assert.ok(index>=0,'The native connection failure must be recorded.');
    assert.equal(row.diagnostics.expected.failed.some(item=>item.index===index),false);
    assert.equal(row.pass,false);
  });
  for (const id of ['broken-form', 'island-missing', 'island-empty', 'island-present', 'island-exception', 'consent-missing', 'consent-present']) {
    check(`${id} retains console and failed same-origin request evidence`, () => {
      assert.equal(rows[id].pass, false);
      assert.ok((rows[id].diagnostics?.console ?? []).some(message => message.includes('sentinel')));
      assert.ok((rows[id].diagnostics?.failed ?? []).some(message => message.includes('/missing-')));
    });
  }
  check('diagnostics are bounded at collection with explicit dropped counts', () => {
    const diagnostics = rows.burst.diagnostics ?? {};
    assert.equal((diagnostics.console ?? []).length, 3);
    assert.ok(diagnostics.console.every(message => message.length <= 80 && message.isWellFormed()));
    assert.ok((diagnostics.dropped?.console ?? 0) >= 17);
    assert.ok((diagnostics.text_truncated?.console ?? 0) > 0);
    assert.ok((diagnostics.pageErrors ?? []).some(message => message.includes('burst-page-error')));
    assert.equal(rows.burst.pass, false);
  });
  check('full page inspection preserves the collection bound metadata too',()=>{
    const diagnostics=inspection.pages[0].checks.console;
    assert.equal(diagnostics.errors.length,3);
    assert.ok(diagnostics.dropped?.console>=17);
    assert.ok(diagnostics.text_truncated?.console>0);
    assert.ok(diagnostics.pageErrors.some(message=>message.includes('burst-page-error')));
  });
  Object.assign(result, { failures, inspection: 'inspection.json', observations: state, assertions: 19, inspector_exit: exit });
} finally {
  if (child && child.exitCode === null) child.kill();
  server.closeAllConnections?.();
  await new Promise(resolve => server.close(resolve));
  result.port = port;
  result.port_closed = port ? await new Promise(resolve => { const socket = connect({ host: '127.0.0.1', port }); socket.once('connect', () => { socket.destroy(); resolve(false); }); socket.once('error', () => resolve(true)); }) : true;
  writeFileSync(join(output, 'RESULT.json'), JSON.stringify(result, null, 2));
}
assert.equal(result.port_closed, true, 'The temporary server port must close.');
assert.equal(failures.length, 0, JSON.stringify(failures));
