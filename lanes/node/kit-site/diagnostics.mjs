const channels = ['console', 'pageErrors', 'failed', 'offOrigin', 'dialogs'];
const defaults = { max_entries: 100, max_text_chars: 600, summary_entries: 3, hydration_timeout_ms: 5000, validation_timeout_ms: 5000,
  network_idle_timeout_ms: 15000, island_timeout_ms: 15000, island_sample_ms: 50 };

export function diagnosticOptions(input = {}) {
  const options = { ...defaults, ...input };
  for (const name of Object.keys(defaults)) {
    if (!Number.isSafeInteger(options[name]) || options[name] < 1) throw new Error(`Invalid Inspector diagnostics.${name}: a positive safe integer is required.`);
  }
  return options;
}

export function createDiagnostics(input = {}) {
  const options = diagnosticOptions(input);
  const log = Object.fromEntries(channels.map(name => [name, []]));
  const dropped = Object.fromEntries(channels.map(name => [name, 0]));
  const truncated = Object.fromEntries(channels.map(name => [name, 0]));
  const repaired = Object.fromEntries(channels.map(name => [name, 0]));
  const expected = Object.fromEntries(channels.map(name => [name, new Map()]));
  let validation = null;

  const append = (channel, value, reason = null) => {
    if (!Object.hasOwn(log, channel)) throw new Error(`Unknown Inspector diagnostic channel: ${channel}`);
    if (log[channel].length >= options.max_entries) { dropped[channel]++; return; }
    const raw = String(value);
    let end = Math.min(raw.length, options.max_text_chars);
    // Do not manufacture an invalid UTF16 string at a truncation boundary.
    const high = raw.charCodeAt(end - 1), low = raw.charCodeAt(end);
    if (high >= 0xd800 && high <= 0xdbff && low >= 0xdc00 && low <= 0xdfff) end--;
    const prefix = raw.slice(0, end), text = prefix.toWellFormed();
    truncated[channel] += raw.length - end;
    if (text !== prefix) repaired[channel]++;
    const index = log[channel].push(text) - 1;
    if (reason !== null) expected[channel].set(index, reason);
  };
  const snapshot = () => ({
    ...Object.fromEntries(channels.map(name => [name, [...log[name]]])),
    dropped: { ...dropped }, text_truncated: { ...truncated }, encoding_repaired: { ...repaired },
    expected: Object.fromEntries(channels.map(name => [name, [...expected[name]].map(([index, reason]) => ({ index, reason }))])),
    limits: { ...options },
  });
  const unexpected = () => {
    const messages = [];
    let count = 0;
    for (const channel of channels) {
      for (const [index, text] of log[channel].entries()) {
        if (expected[channel].has(index)) continue;
        count++;
        if (messages.length < options.summary_entries) messages.push(`${channel}: ${text}`);
      }
      if (dropped[channel] > 0) {
        count += dropped[channel];
        if (messages.length < options.summary_entries) messages.push(`${channel}: ${dropped[channel]} additional diagnostic(s) omitted by the configured bound`);
      }
    }
    return { count, messages };
  };
  return {
    log, options, append, snapshot,
    expectValidation(url) { validation = { url, method: 'POST', status: 422, consoles: 0 }; },
    clearValidation() { validation = null; },
    expectedResponse(url, method, status) {
      const matches = validation !== null && validation.url === url && validation.method === method && validation.status === status;
      if (matches) validation.consoles++;
      return matches;
    },
    expectedConsole(url, text) {
      const matches = validation !== null && validation.consoles > 0 && validation.url === url && /Failed to load resource.*(?:status of )?422\b/i.test(text);
      if (matches) validation.consoles--;
      return matches;
    },
    finish(out) {
      const problems = unexpected();
      return { ...out, pass: out.pass && problems.count === 0, diagnostics: snapshot(),
        detail: `${out.detail ?? ''}${problems.count ? `; ${problems.count} unexpected diagnostic(s): ${problems.messages.join(' | ')}` : ''}` };
    },
  };
}
