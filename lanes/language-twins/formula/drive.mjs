// The formula family through @particle-academy/fancy-formula. Twin of drive.php.
export default async function (load, job) {
  const { Engine, FixedClock, Formula, FormulaError, FunctionPolicy, Limits, Seed } = await load(job.package);

  const engine = (host = {}) =>
    new Engine({
      ...(host.limits && { limits: Limits.defaults().with(host.limits) }),
      ...(host.clock && { clock: new FixedClock(...host.clock) }),
      ...(host.seed && { random: Seed.fromString(host.seed) }),
      ...(host.deny && { functions: FunctionPolicy.all().deny(host.deny) }),
      ...(host.provider && {
        providers: [{ name: () => host.provider.name, call: ([symbol]) => host.provider.answers[symbol.v] ?? { t: 'error', v: '#N/A' } }],
      }),
    });

  const value = (cell) => {
    if (cell.t === 'number' || cell.t === 'bool') return cell.v;
    if (cell.t === 'string') return { text: cell.v };
    if (cell.t === 'error') return { error: cell.v };
    if (cell.t === 'empty') return null;
    throw new Error(`a ${cell.t} cell`);
  };
  const sorted = (items) => [...new Set(items)].sort();
  const source = ({ source, repeat = '', times = 0 }) => source + repeat.repeat(times);

  return {
    ops: {
      evaluate({ host, request }) {
        const r = engine(host).evaluate(request);
        if (r.ok) return { results: Object.fromEntries(Object.entries(r.results).map(([name, one]) => [name, value(one.value)])) };
        return {
          refused: r.code,
          ...(r.diagnostics && { codes: sorted(r.diagnostics.map((d) => d.code)) }),
          ...(r.violations && { violations: sorted(r.violations.map((v) => `${v.input} ${v.rule}`)) }),
          ...(r.limit !== undefined && { limit: r.limit }),
          ...(r.results && { 'partial results': true }),
        };
      },
      trace({ output, request }) {
        const r = engine().evaluate(request);
        const trace = r.traces[output];
        const [step] = trace.steps;
        const { sorted, bracket, returned } = step.lookup;
        return { formula: trace.formula, display: r.results[output].display, fn: step.fn, mode: step.mode, sorted, bracket, returned };
      },
      check({ host, request }) {
        const report = engine(host).check(request);
        return { ok: report.ok, errors: sorted(report.diagnostics.filter((d) => d.severity === 'error').map((d) => `${d.target} ${d.code}`)) };
      },
      parse(args) {
        const formula = Formula.parse(source(args));
        const { names, functions } = formula.references();
        return { normalized: formula.normalized(), names, functions };
      },
      'parse-code'(args) {
        try {
          Formula.parse(source(args));
        } catch (e) {
          if (e instanceof FormulaError) throw Object.assign(new Error(), { code: e.errorCode });
          throw e;
        }
        return 'parsed';
      },
      fingerprint: ({ host, request }) => engine(host).evaluate(request).fingerprint,
      'fingerprint-moves'({ request, changed }) {
        const of = (host, r) => engine(host).evaluate(r).fingerprint;
        const first = of({}, request);
        return {
          repeated: of({}, request) === first,
          input_changed: of({}, { ...request, inputs: changed }) === first,
          clock_added: of({ clock: ['2026-10-27T09:00:00', 'Europe/London'] }, request) === first,
        };
      },
    },
    error: (e) => (e instanceof FormulaError ? `${e.errorCode}@${e.at}` : typeof e?.code === 'string' ? e.code : null),
  };
}
