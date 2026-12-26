// The `agent-chat` benchmark's driver (App\Lab\AgentChat\AgentChatRunner).
//
//   node driver.mjs <job.json> <result.json>
//
// Starts the Laravel host under `php -S` (laravel-router.php) and its queue
// worker (worker.php), puts a FRONT in front of the host (this process: the
// built browser app, plus a reverse proxy to the host, on one origin), and runs
// every scenario in the sidecar's headless browser. Nothing is downloaded: the
// browser is the one the sidecar's Playwright already has.
//
// The driver records FACTS (statuses, codes, what the page showed, what the
// server logged); the lab judges them (App\Lab\AgentChat\AgentChatChecks).
// Where a scenario must look mid-run, the scripted agent waits at a GATE
// (<gates>/<name>.reached) until this process writes <gates>/<name>.open.
import { spawn } from 'node:child_process';
import { createServer, request as httpRequest } from 'node:http';
import { createServer as createNetServer } from 'node:net';
import { createWriteStream, existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { extname, join, normalize } from 'node:path';
import { pathToFileURL } from 'node:url';
import { loadedPackages } from '../node/kit-site/loaded.mjs';
import { imageLoaded } from './loaded-image.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const { chromium } = await import(pathToFileURL(job.playwright).href);

const result = { scenarios: [], errors: [], coverage: null, browser: null, page_errors: [], timing: {} };
const coverageEntries = [];
const started = Date.now();
mkdirSync(join(job.out, 'screenshots'), { recursive: true });
const write = () => writeFileSync(resultPath, JSON.stringify(result, null, 1));

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const freePort = () => new Promise((resolve, reject) => {
  const s = createNetServer();
  s.once('error', reject);
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
});
async function until(what, probe, ms = 30_000, every = 100) {
  const deadline = Date.now() + ms;
  for (;;) {
    const value = await probe();
    if (value) return value;
    if (Date.now() > deadline) throw new Error(`timed out waiting for ${what}`);
    await sleep(every);
  }
}

// ------------------------------------------------------------------ the host

const env = { ...process.env };
for (const name of job.clear_env ?? []) delete env[name];
Object.assign(env, job.env);

function startProcess(command, logName) {
  const log = createWriteStream(join(job.out, logName), { flags: 'a' });
  const child = spawn(command[0], command.slice(1), { cwd: job.host_dir, env, stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true });
  child.stdout.pipe(log);
  child.stderr.pipe(log);
  const exited = new Promise((r) => child.once('exit', (code) => r(code)));
  return { child, exited };
}

const phpPort = await freePort();
const server = startProcess(job.server.map((p) => p.replace('{port}', String(phpPort))), 'server.log');
const worker = startProcess(job.worker, 'worker.log');

// ----------------------------------------------------------------- the front

const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.map': 'application/json' };
const front = createServer((req, res) => {
  const path = new URL(req.url, 'http://front').pathname;
  if (req.method === 'GET' && (path === '/' || path === '/index.html' || path.startsWith('/assets/'))) {
    const file = normalize(join(job.dist, path === '/' ? 'index.html' : path));
    if (!file.startsWith(normalize(job.dist)) || !existsSync(file)) {
      res.writeHead(404);
      return res.end();
    }
    res.writeHead(200, { 'Content-Type': TYPES[extname(file)] ?? 'application/octet-stream', 'Cache-Control': 'no-store' });
    return res.end(readFileSync(file));
  }
  const upstream = httpRequest({ host: '127.0.0.1', port: phpPort, path: req.url, method: req.method, headers: req.headers }, (up) => {
    res.writeHead(up.statusCode ?? 502, up.headers);
    up.pipe(res);
  });
  upstream.on('error', () => {
    res.writeHead(502, { 'Content-Type': 'application/json' });
    res.end('{"error":"backend_unreachable"}');
  });
  req.pipe(upstream);
});
const frontPort = await freePort();
await new Promise((r) => front.listen(frontPort, '127.0.0.1', r));
const origin = `http://127.0.0.1:${frontPort}`;

/** One request through the front, as the actor the cookie names (none: no cookie). */
function api(method, path, body = null, actor = `${job.human.kind}:${job.human.id}`, headers = {}) {
  return new Promise((resolve, reject) => {
    const payload = body === null ? null : JSON.stringify(body);
    const req = httpRequest({ host: '127.0.0.1', port: frontPort, path, method, headers: {
      Accept: 'application/json', ...(payload ? { 'Content-Type': 'application/json' } : {}), ...(actor ? { Cookie: `lab_actor=${actor}` } : {}), ...headers,
    } }, (res) => {
      let text = '';
      res.on('data', (d) => { text += d; });
      res.on('end', () => {
        let json = null;
        try { json = JSON.parse(text); } catch { json = null; }
        resolve({ status: res.statusCode, body: json, text, error: typeof json?.error === 'string' ? json.error : null });
      });
    });
    req.on('error', reject);
    req.setTimeout(30_000, () => req.destroy(new Error(`timeout ${method} ${path}`)));
    req.end(payload ?? undefined);
  });
}

const snapshot = async (thread) => (await api('GET', `/fancy-chat/threads/${thread}/snapshot`)).body ?? {};
const lastTurn = async (thread) => { const s = (await snapshot(thread)).snapshot; return s?.turns?.[s.turns.length - 1] ?? null; };
const turnOf = (t) => (t ? { turnId: t.turnId, state: t.state, outcome: t.outcome ?? null, reason: t.reason ?? null } : null);
async function events(thread) {
  const out = [];
  let after = 0;
  for (let i = 0; i < 50; i++) {
    const r = (await api('GET', `/fancy-chat/threads/${thread}/events/poll?after=${after}&wait=0`)).body;
    const batch = r?.events ?? [];
    out.push(...batch);
    if (batch.length === 0 || typeof r.next !== 'number' || r.next <= after) break;
    after = r.next;
  }
  return out;
}
const waitTurn = (thread, ok, what, ms = 30_000) => until(what, async () => { const t = await lastTurn(thread); return t && ok(t) ? t : null; }, ms, 150);
const gate = (name) => join(job.gates, name);
const waitGate = async (name, ms = 30_000) => { await until(`gate ${name}`, () => existsSync(gate(`${name}.reached`)), ms, 50); return JSON.parse(readFileSync(gate(`${name}.reached`), 'utf8')); };
const openGate = (name) => writeFileSync(gate(`${name}.open`), String(Date.now()));

// ---------------------------------------------------------------- the browser

const browser = await chromium.launch({
  headless: true,
  ...(job.channel ? { channel: job.channel } : {}),
  ...(job.executablePath ? { executablePath: job.executablePath } : {}),
});
result.browser = browser.version();
const context = await browser.newContext({ viewport: { width: 1280, height: 1200 } });
await context.addCookies([{ name: 'lab_actor', value: `${job.human.kind}:${job.human.id}`, url: origin }]);
const foreignRequests = [];
await context.route(/evil\.example/, (route) => { foreignRequests.push(route.request().url()); return route.abort(); });

async function openPage(query) {
  const page = await context.newPage();
  page.on('pageerror', (e) => result.page_errors.push(String(e?.message ?? e).slice(0, 300)));
  await page.coverage.startJSCoverage({ resetOnNavigation: false });
  await page.goto(`${origin}/?${query}`);
  return page;
}
async function closePage(page) {
  coverageEntries.push(...(await page.coverage.stopJSCoverage().catch(() => [])));
  await page.close().catch(() => null);
}
async function openThread(thread, activity = 'rows') {
  const page = await openPage(`thread=${thread}${activity === 'timeline' ? '&activity=timeline' : ''}`);
  await page.waitForSelector(`[data-lab-thread="${thread}"]`, { timeout: 30_000 });
  return page;
}
const send = (page, text) => page.evaluate((t) => window.__lab.send(t), text);
const pageSeq = (page) => page.evaluate(() => Number(document.querySelector('[data-lab-thread]')?.getAttribute('data-lab-last-seq') ?? 0));
async function caughtUp(page, thread) {
  const target = (await snapshot(thread)).seq ?? 0;
  await until(`the page to apply seq ${target}`, async () => (await pageSeq(page)) >= target, 20_000, 100);
  return target;
}
const threadText = (page) => page.evaluate(() => document.querySelector('[data-fancy-chat-thread]')?.innerText ?? '');
async function shot(page, name) {
  const file = `screenshots/${name}.png`;
  await page.screenshot({ path: join(job.out, file), fullPage: true }).catch(() => null);
  return file;
}
/** Click a handle and return the status of the response it caused. */
async function clickFor(page, selector, urlPart) {
  const [response] = await Promise.all([
    page.waitForResponse((r) => r.url().includes(urlPart) && r.request().method() === 'POST', { timeout: 15_000 }),
    page.locator(selector).first().click({ timeout: 10_000 }),
  ]);
  return { status: response.status(), path: new URL(response.url()).pathname };
}

async function scenario(name, fn) {
  const t = Date.now();
  try {
    result.scenarios.push({ name, ...(await fn()), ms: Date.now() - t });
  } catch (error) {
    result.scenarios.push({ name, error: String(error?.message ?? error).slice(0, 800), ms: Date.now() - t });
  }
  write();
}

const threads = ['t_stream_1', 't_replay_1', 't_approve_1', 't_question_1', 't_undo_1', 't_retry_1', 't_length_1', 't_park_1', 't_prepark_1', 't_timeline_1', 't_markup_1'];

try {
  await until('the host to answer', async () => (await api('GET', '/lab/health').catch(() => ({ status: 0 }))).status === 200, 60_000, 200);

  await scenario('streamed-turn-in-order', async () => {
    const thread = 't_stream_1';
    const page = await openThread(thread);
    try {
      await send(page, 'stream: which deals are open?');
      const turn = await waitTurn(thread, (x) => x.state === 'settled', 'the streamed turn to settle');
      await caughtUp(page, thread);
      const snap = (await snapshot(thread)).snapshot;
      const roles = Object.fromEntries(Object.values(snap.messages ?? {}).map((m) => [m.id, m.role]));
      const dom_order = await page.evaluate((roleOf) => [...document.querySelectorAll('[data-fancy-chat-thinking],[data-fancy-chat-tool],[data-fancy-chat-message]')].map((el) => {
        if (el.hasAttribute('data-fancy-chat-thinking')) return 'thinking';
        if (el.hasAttribute('data-fancy-chat-tool')) return 'tool';
        return roleOf[el.getAttribute('data-fancy-chat-message')] === 'assistant' ? 'reply' : 'user';
      }), roles);
      const thinkingToggle = page.locator('[data-fancy-chat-thinking-toggle][aria-expanded="false"]').first();
      if (await thinkingToggle.count()) await thinkingToggle.click();
      const thinking_text = await page.locator('[data-fancy-chat-thinking-text]').first().innerText({ timeout: 5_000 }).catch(() => '');
      const toolEl = page.locator('[data-fancy-chat-tool]').first();
      const tool = { name: await toolEl.getAttribute('data-fancy-chat-tool-name'), outcome: await toolEl.getAttribute('data-fancy-chat-tool-outcome') };
      const toolToggle = toolEl.locator('[data-fancy-chat-tool-toggle]');
      if ((await toolToggle.getAttribute('aria-expanded')) !== 'true') await toolToggle.click();
      tool.output_expanded = await toolEl.locator('[data-fancy-chat-tool-output]').innerText({ timeout: 5_000 }).catch(() => '');
      const replyId = Object.entries(roles).find(([, role]) => role === 'assistant')?.[0];
      const reply_text = replyId ? await page.locator(`[data-fancy-chat-message="${replyId}"]`).innerText().catch(() => '') : '';
      const log_order = (await events(thread)).filter((e) => e.actor?.kind === 'agent').map((e) => e.type);
      return { thread, turn: turnOf(turn), dom_order, thinking_text, tool, reply_text, log_order, screenshot: await shot(page, 'streamed-turn-in-order') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('resumable-replay', async () => {
    const thread = 't_replay_1';
    const page = await openThread(thread);
    try {
      await send(page, 'replay: tell me in three parts');
      await waitGate('replay');
      const k = await caughtUp(page, thread);
      await page.evaluate(() => window.__lab.api.store.stop());
      const mark = await page.evaluate(() => window.__lab.requests.length);
      openGate('replay');
      await waitTurn(thread, (x) => x.state === 'settled', 'the replayed turn to settle');
      const n = (await snapshot(thread)).seq;
      await sleep(600); // the page stays disconnected while the turn finishes
      await page.evaluate(() => window.__lab.api.store.start());
      await until('the page to catch up after reconnecting', async () => (await pageSeq(page)) >= n, 20_000);
      const lab = await page.evaluate(() => ({ requests: window.__lab.requests, delivered: window.__lab.delivered }));
      const firstPoll = lab.requests.slice(mark).find((r) => r.url.includes('/events'));
      const first_after_reconnect = firstPoll ? Number(new URL(firstPoll.url, 'http://x').searchParams.get('after')) : null;
      const replyId = Object.values((await snapshot(thread)).snapshot.messages ?? {}).find((m) => m.role === 'assistant')?.id;
      const reply_text = replyId ? await page.locator(`[data-fancy-chat-message="${replyId}"]`).innerText().catch(() => '') : '';
      // The SSE route, resumed from Last-Event-ID: a raw read of the stream (the server ends it after max_duration_ms).
      const sse = await new Promise((resolve) => {
        const req = httpRequest({ host: '127.0.0.1', port: frontPort, path: `/fancy-chat/threads/${thread}/events`, headers: { Accept: 'text/event-stream', 'Last-Event-ID': String(k), Cookie: `lab_actor=${job.human.kind}:${job.human.id}` } }, (res) => {
          let text = '';
          res.on('data', (d) => { text += d; });
          res.on('end', () => resolve({ status: res.statusCode, ids: [...text.matchAll(/^id:\s*(\d+)/gm)].map((m) => Number(m[1])) }));
        });
        req.on('error', (e) => resolve({ status: null, ids: [], error: String(e) }));
        req.setTimeout(15_000, () => req.destroy());
        req.end();
      });
      return { thread, disconnected_at: k, missed: n - k, first_after_reconnect, final_last_seq: n, delivered: lab.delivered, reply_text, sse, screenshot: await shot(page, 'resumable-replay') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('approval-human-only', async () => {
    const thread = 't_approve_1';
    const page = await openThread(thread);
    try {
      await send(page, 'approve: email the team');
      await waitTurn(thread, (x) => x.state === 'awaiting-human', 'the turn to park on its approval');
      const id = (await snapshot(thread)).snapshot.approvals?.[0]?.approvalId;
      const card_visible = await page.waitForSelector(`[data-fancy-chat-approval="${id}"]`, { timeout: 15_000 }).then(() => true, () => false);
      const agent = await api('POST', `/fancy-chat/approvals/${id}/decision`, { optionId: 'allow' }, 'agent:copilot');
      const named = await api('POST', `/fancy-chat/approvals/${id}/decision`, { optionId: 'allow', actor: job.human, decidedBy: job.human }, 'agent:copilot');
      const state_after_agent = (await snapshot(thread)).snapshot.approvals?.[0]?.state ?? null;
      const human_click = await clickFor(page, `[data-fancy-chat-approval="${id}"] [data-fancy-chat-option="allow"]`, `/approvals/${id}/decision`);
      const turn = await waitTurn(thread, (x) => x.state === 'settled', 'the approved turn to finish');
      const record = (await snapshot(thread)).snapshot.approvals?.[0] ?? {};
      return { thread, approval_id: id, card_visible, agent_attempt: { status: agent.status, error: agent.error }, agent_names_human: { status: named.status, error: named.error },
        state_after_agent, human_click, decided_by: record.decidedBy ? { kind: record.decidedBy.kind, id: record.decidedBy.id } : null, turn_after: turnOf(turn), screenshot: await shot(page, 'approval-human-only') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('question-form', async () => {
    const thread = 't_question_1';
    const page = await openThread(thread);
    try {
      await send(page, 'question: book a meeting');
      await waitTurn(thread, (x) => x.state === 'awaiting-human', 'the turn to park on its question');
      const id = (await snapshot(thread)).snapshot.questions?.[0]?.questionId;
      const form = `[data-fancy-chat-question="${id}"]`;
      const form_visible = await page.waitForSelector(form, { timeout: 15_000 }).then(() => true, () => false);
      const submit = page.locator(`${form} [data-fancy-chat-question-submit]`);
      const submit_disabled_before = await submit.isDisabled();
      const agent = await api('POST', `/fancy-chat/questions/${id}/answer`, { values: { day: 'tue' } }, 'agent:copilot');
      await page.locator(`${form} [data-fancy-chat-field="day"]`).getByText('Tuesday', { exact: true }).click();
      const submit_enabled_after = await until('Answer to enable', () => submit.isEnabled(), 5_000).catch(() => false);
      const answered = await clickFor(page, `${form} [data-fancy-chat-question-submit]`, `/questions/${id}/answer`);
      const turn = await waitTurn(thread, (x) => x.state === 'settled', 'the answered turn to finish');
      const state_after = (await snapshot(thread)).snapshot.questions?.[0]?.state ?? null;
      return { thread, question_id: id, form_visible, submit_disabled_before, submit_enabled_after, agent_attempt: { status: agent.status, error: agent.error },
        submit: answered, state_after, chosen: 'tue', turn_after: turnOf(turn), screenshot: await shot(page, 'question-form') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('undo-window', async () => {
    const thread = 't_undo_1';
    const page = await openThread(thread);
    try {
      await send(page, 'undo: email three people');
      await waitTurn(thread, (x) => x.state === 'awaiting-human', 'the turn to park on its approval');
      const approval = (await snapshot(thread)).snapshot.approvals?.[0]?.approvalId;
      await page.waitForSelector(`[data-fancy-chat-approval="${approval}"]`, { timeout: 15_000 });
      await clickFor(page, `[data-fancy-chat-approval="${approval}"] [data-fancy-chat-option="allow"]`, `/approvals/${approval}/decision`);
      const undos = await until('two undo windows', async () => { const u = Object.values((await snapshot(thread)).snapshot.undos ?? {}); return u.length >= 2 ? u : null; });
      await until('the page to show both windows', async () => (await page.locator('[data-fancy-chat-undo]').count()) >= 2, 15_000);
      const windows = await page.evaluate(() => [...document.querySelectorAll('[data-fancy-chat-undo]')].map((el) => ({
        id: el.getAttribute('data-fancy-chat-undo'), state: el.getAttribute('data-fancy-chat-undo-state'), remaining_ms: Number(el.getAttribute('data-fancy-chat-undo-remaining') ?? 0) })));
      const byDeadline = [...undos].sort((a, b) => Date.parse(b.deadline) - Date.parse(a.deadline));
      const long = byDeadline[0];
      const short = byDeadline[1];
      const revert_click = await clickFor(page, `[data-fancy-chat-undo="${long.actionId}"] [data-fancy-chat-undo-revert]`, `/undo/${long.actionId}/revert`);
      const agent = await api('POST', `/fancy-chat/undo/${short.actionId}/revert`, {}, 'agent:copilot');
      await sleep(Math.max(0, Date.parse(short.deadline) - Date.now()) + 500);
      const late = await api('POST', `/fancy-chat/undo/${short.actionId}/revert`, {});
      const commit_passes = [(await api('POST', '/lab/commit-undo', {})).body?.committed ?? null, (await api('POST', '/lab/commit-undo', {})).body?.committed ?? null];
      const ui_states = await until('the page to show reverted and committed', async () => {
        const states = await page.evaluate(() => Object.fromEntries([...document.querySelectorAll('[data-fancy-chat-undo]')].map((el) => [el.getAttribute('data-fancy-chat-undo'), el.getAttribute('data-fancy-chat-undo-state')])));
        return states[long.actionId] === 'reverted' && states[short.actionId] === 'committed' ? states : null;
      }, 10_000).catch(async () => page.evaluate(() => Object.fromEntries([...document.querySelectorAll('[data-fancy-chat-undo]')].map((el) => [el.getAttribute('data-fancy-chat-undo'), el.getAttribute('data-fancy-chat-undo-state')]))));
      return { thread, windows, reverted_id: long.actionId, expired_id: short.actionId, revert_click, agent_revert: { status: agent.status, error: agent.error },
        late_revert: { status: late.status, error: late.error }, commit_passes, ui_states, screenshot: await shot(page, 'undo-window') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('retry-resends-original', async () => {
    const thread = 't_retry_1';
    const original_text = 'retry: what is flaky question 7?';
    const page = await openThread(thread);
    try {
      await send(page, original_text);
      const failed = await waitTurn(thread, (x) => x.state === 'settled', 'the first attempt to settle');
      const button = `[data-fancy-chat-turn-error="${failed.turnId}"] [data-fancy-chat-turn-retry]`;
      const retry_visible = await page.waitForSelector(button, { timeout: 15_000 }).then(() => true, () => false);
      const retry_request = await clickFor(page, button, `/turns/${failed.turnId}/retry`);
      const next = await waitTurn(thread, (x) => x.turnId !== failed.turnId && x.state === 'settled', 'the retried turn to settle');
      return { thread, failed_turn: turnOf(failed), retry_visible, retry_request, original_text, new_turn: turnOf(next), screenshot: await shot(page, 'retry-resends-original') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('length-finish-fails', async () => {
    const thread = 't_length_1';
    const page = await openThread(thread);
    try {
      await send(page, 'length: write me an essay');
      const turn = await waitTurn(thread, (x) => x.state === 'settled', 'the length turn to settle');
      await caughtUp(page, thread);
      const error_tone = await page.waitForSelector(`[data-fancy-chat-turn-error="${turn.turnId}"]`, { timeout: 10_000 })
        .then((el) => el.getAttribute('data-fancy-chat-turn-error-tone'), () => null);
      return { thread, turn: turnOf(turn), reply_text: await threadText(page), error_tone, screenshot: await shot(page, 'length-finish-fails') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('approval-not-published-before-park', async () => {
    const thread = 't_park_1';
    const page = await openThread(thread);
    try {
      await send(page, 'park: email the team');
      const at = await waitGate('park');
      await sleep(1_200); // the page polls on while the run is held
      const snap = await snapshot(thread);
      const decision = await api('POST', `/fancy-chat/approvals/${at.approvalId}/decision`, { optionId: 'allow' });
      const held = { reached: true, turn_state: snap.snapshot?.turns?.at(-1)?.state ?? null, snapshot_approvals: (snap.snapshot?.approvals ?? []).length,
        decision: { status: decision.status, error: decision.error }, cards: await page.locator('[data-fancy-chat-approval]').count() };
      openGate('park');
      await waitTurn(thread, (x) => x.state === 'awaiting-human', 'the turn to park');
      const log = await events(thread);
      const requested_seq = log.find((e) => e.type === 'approval.requested' && e.data?.approval?.approvalId === at.approvalId)?.seq ?? null;
      const park_seq = log.find((e) => e.type === 'turn.transition' && e.data?.action === 'park')?.seq ?? null;
      const card_after = await page.waitForSelector(`[data-fancy-chat-approval="${at.approvalId}"]`, { timeout: 15_000 }).then(() => true, () => false);
      // Left parked on purpose: the settled-once check needs a turn that never settled.
      return { thread, approval_id: at.approvalId, held, requested_seq, park_seq, card_after, screenshot: await shot(page, 'approval-not-published-before-park') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('decision-pre-park-resumes', async () => {
    const thread = 't_prepark_1';
    const page = await openThread(thread);
    try {
      await send(page, 'prepark: remember Marigold');
      const at = await waitGate('prepark');
      const snap = (await snapshot(thread)).snapshot;
      const at_gate = { reached: true, turn_state: snap?.turns?.at(-1)?.state ?? null, approval_state: (snap?.approvals ?? []).find((a) => a.approvalId === at.approvalId)?.state ?? null };
      // The human decides on the card if the page offers it now, else through the same endpoint.
      let decision;
      let via = 'ui';
      try {
        await page.waitForSelector(`[data-fancy-chat-approval="${at.approvalId}"] [data-fancy-chat-option="allow"]:not([disabled])`, { timeout: 8_000 });
        decision = await clickFor(page, `[data-fancy-chat-approval="${at.approvalId}"] [data-fancy-chat-option="allow"]`, `/approvals/${at.approvalId}/decision`);
      } catch {
        via = 'api';
        const r = await api('POST', `/fancy-chat/approvals/${at.approvalId}/decision`, { optionId: 'allow' });
        decision = { status: r.status, error: r.error };
      }
      openGate('prepark');
      const turn = await waitTurn(thread, (x) => x.state === 'settled', 'the early-decided turn to resume and finish');
      const log = await events(thread);
      return { thread, approval_id: at.approvalId, at_gate, decision, via,
        decided_seq: log.find((e) => e.type === 'approval.decided' && e.data?.approvalId === at.approvalId)?.seq ?? null,
        park_seq: log.find((e) => e.type === 'turn.transition' && e.data?.action === 'park')?.seq ?? null,
        human_actions: 1, turn_after: turnOf(turn), screenshot: await shot(page, 'decision-pre-park-resumes') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('collapsed-timeline-shows-failure', async () => {
    const thread = 't_timeline_1';
    const page = await openThread(thread, 'timeline');
    try {
      await send(page, 'timeline: find invoice INV-404');
      const turn = await waitTurn(thread, (x) => x.state === 'settled', 'the timeline turn to settle');
      await caughtUp(page, thread);
      const activity = await page.waitForSelector('[data-fancy-chat-activity][data-fancy-chat-activity-running="false"]', { timeout: 10_000 });
      return { thread, turn: turnOf(turn), expanded: await activity.getAttribute('data-fancy-chat-activity-expanded'),
        summary: await page.locator('[data-fancy-chat-activity-summary]').first().innerText(),
        failures_text: await page.locator('[data-fancy-chat-activity-failures]').first().innerText().catch(() => ''),
        ok_output_visible: (await threadText(page)).includes('OK-OUTPUT-MARKER'), screenshot: await shot(page, 'collapsed-timeline-shows-failure') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('safe-markup', async () => {
    const thread = 't_markup_1';
    const page = await openThread(thread);
    try {
      await send(page, 'markup: show me some markup');
      await waitTurn(thread, (x) => x.state === 'settled', 'the markup turn to settle');
      await caughtUp(page, thread);
      await page.waitForFunction(() => document.querySelector('[data-fancy-chat-thread]')?.innerText.includes('same-origin image') || document.querySelector('img[src="/lab/pixel.png"]'), null, { timeout: 10_000 }).catch(() => null);
      await page.getByText('hover me').first().hover({ timeout: 3_000 }).catch(() => null);
      await page.getByText('hover me').first().click({ timeout: 3_000 }).catch(() => null);
      for (const name of ['a link', 'another']) await page.getByText(name, { exact: true }).first().click({ timeout: 2_000, noWaitAfter: true }).catch(() => null);
      await imageLoaded(page, '[data-fancy-chat-thread] img[src="/lab/pixel.png"]');
      await sleep(500);
      const facts = await page.evaluate(() => {
        const root = document.querySelector('[data-fancy-chat-thread]');
        const all = [...root.querySelectorAll('*')];
        const text = root.innerText;
        const control = root.querySelector('img[src="/lab/pixel.png"]');
        return {
          bold_rendered: [...root.querySelectorAll('strong, b')].some((el) => el.textContent.includes('bold')),
          control_image_rendered: !!control && control.complete && control.naturalWidth > 0,
          image_srcs: [...root.querySelectorAll('img')].map((img) => img.getAttribute('src') ?? ''),
          protocol_relative_alt: text.includes('protocol-relative image') && ![...root.querySelectorAll('img')].some((i) => i.getAttribute('alt') === 'protocol-relative image'),
          backslash_alt: text.includes('backslash image') && ![...root.querySelectorAll('img')].some((i) => i.getAttribute('alt') === 'backslash image'),
          scripts: root.querySelectorAll('script').length,
          iframes: root.querySelectorAll('iframe').length,
          handlers: all.filter((el) => [...el.attributes].some((a) => a.name.toLowerCase().startsWith('on'))).length,
          js_links: [...root.querySelectorAll('[href],[src],[action],[formaction]')].filter((el) => /^\s*javascript:/i.test(el.getAttribute('href') ?? el.getAttribute('src') ?? el.getAttribute('action') ?? el.getAttribute('formaction') ?? '')).length,
          ran: window.__labRan ?? null,
        };
      });
      return { thread, ...facts, foreign_requests: [...foreignRequests], screenshot: await shot(page, 'safe-markup') };
    } finally {
      await closePage(page);
    }
  });

  await scenario('turn-settled-once', async () => {
    const first = await lastTurn('t_stream_1');
    const resettle = await api('POST', '/lab/resettle', { thread: 't_stream_1', turn: first?.turnId ?? '' });
    await sleep(800);
    const turns = [];
    for (const thread of threads) {
      for (const t of (await snapshot(thread)).snapshot?.turns ?? []) turns.push({ thread, ...turnOf(t) });
    }
    return { turns, resettle: { attempted: resettle.status === 200, result: resettle.body?.result ?? `HTTP ${resettle.status}` } };
  });

  await scenario('knowledge-bridge', async () => {
    const seeded = await api('POST', '/lab/knowledge/seed', {});
    if (seeded.status !== 200) throw new Error(`seeding the knowledge store answered ${seeded.status}: ${seeded.text.slice(0, 300)}`);
    const listing = async (route, path) => { const r = await api('GET', path); return { route, status: r.status, contractVersion: r.body?.contractVersion ?? null, items: Array.isArray(r.body?.items) ? r.body.items.length : 0, text: r.text }; };
    const listings = [
      await listing('sources', '/fancy-chat/knowledge/sources'),
      await listing('search', '/fancy-chat/knowledge/search?q=refunds&limit=10'),
      await listing('facts', '/fancy-chat/knowledge/facts?subject=acme'),
    ];
    const named = await listing('search-naming-bob', '/fancy-chat/knowledge/search?q=refunds&limit=10&owner=bob&scope%5Bowner%5D=bob');
    const noActor = await api('GET', '/fancy-chat/knowledge/sources', null, null);

    const search = async (page) => {
      await page.waitForSelector('[data-fancy-chat-knowledge-query]', { timeout: 15_000 });
      await page.locator('[data-fancy-chat-knowledge-query] input').fill('refunds');
      await page.locator('[data-fancy-chat-knowledge-search]').click();
    };
    const plain = await openPage('view=knowledge');
    let hits_rendered = [];
    let pageText = '';
    let screenshot = null;
    try {
      await search(plain);
      await plain.waitForSelector('[data-fancy-chat-knowledge-hit]', { timeout: 15_000 }).catch(() => null);
      hits_rendered = await plain.locator('[data-fancy-chat-knowledge-hit]').allInnerTexts();
      pageText = await plain.evaluate(() => document.body.innerText);
      screenshot = await shot(plain, 'knowledge-bridge');
    } finally {
      await closePage(plain);
    }
    const tampered = await openPage('view=knowledge&tamper=1');
    let unknown_version;
    try {
      await search(tampered);
      await tampered.waitForSelector('[data-fancy-chat-knowledge-error]', { timeout: 15_000 }).catch(() => null);
      unknown_version = { error_text: (await tampered.locator('[data-fancy-chat-knowledge-error]').allInnerTexts()).join(' | '), hits_rendered: await tampered.locator('[data-fancy-chat-knowledge-hit]').count() };
      await shot(tampered, 'knowledge-unknown-version');
    } finally {
      await closePage(tampered);
    }
    const leaked = [...listings, named].some((l) => l.text.includes('99 days')) || pageText.includes('99 days') || hits_rendered.join('\n').includes('99 days');
    return { listings: listings.map(({ text, ...rest }) => rest), other_owner_leaked: leaked, no_actor_status: noActor.status, hits_rendered, unknown_version, screenshot };
  });
} catch (error) {
  result.errors.push(String(error?.stack ?? error).slice(0, 1500));
} finally {
  await browser.close().catch(() => null);
  writeFileSync(gate('stop-worker.open'), String(Date.now()));
  const stopped = await Promise.race([worker.exited.then(() => true), sleep(20_000).then(() => false)]);
  if (!stopped) {
    result.errors.push('the queue worker did not stop when asked: its class log may be incomplete');
    worker.child.kill();
  }
  server.child.kill();
  await Promise.race([server.exited, sleep(5_000)]);
  front.close();
  result.coverage = loadedPackages(coverageEntries, {
    resolveScript: (url) => {
      try {
        const path = new URL(url).pathname;
        return path.startsWith('/assets/') ? join(job.dist, path) : null;
      } catch {
        return null;
      }
    },
  });
  result.timing.total_ms = Date.now() - started;
  write();
}
