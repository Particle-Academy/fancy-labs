// The git-<host> families in Node: one driver, given each host's provider. Twin of drive.php and drive.py.
import { inspect } from 'node:util';

/** `make(token, baseUrl)` builds the provider; `ref(baseUrl)` names the repository; `GitError` is the kit's own error. */
export default function driver(job, { GitError, make, ref }) {
  const host = job.workspace;
  const code = (e) => (e instanceof GitError ? e.code : null);
  const control = async (path, body) => (await fetch(host.control + path, { method: 'POST', body: JSON.stringify(body ?? {}) })).json();

  async function ask(provider, base, args) {
    const at = ref(base);
    switch (args.call) {
      case 'identify': return provider.identify({ name: 'origin', fetchUrl: args.remote }) ?? 'none';
      case 'repository': return provider.repository(at);
      case 'numbers': return (await (args.state === undefined ? provider.listReviews(at) : provider.listReviews(at, { state: args.state }))).items.map((item) => item.number);
      case 'walk': {
        let pages = 0;
        let cursor;
        const items = [];
        do {
          const page = await provider.listReviews(at, { state: args.state, limit: args.limit, ...(cursor === undefined ? {} : { cursor }) });
          pages += 1;
          items.push(...page.items);
          cursor = page.nextCursor ?? undefined;
        } while (cursor !== undefined && pages < 6);
        return { pages, items };
      }
      case 'getReview': return provider.getReview(at, args.number);
      case 'createReview': return provider.createReview(at, args.input);
      case 'compare': return provider.compare(at, args.from, args.to);
      default: return provider.checks(at, args.revision);
    }
  }

  return {
    ops: {
      async call(args) {
        const at = await control('/scenario', { twin: 'node', provider: host.provider, id: args.scenario });
        const base = (args.base ?? '{base}').replace('{base}', at.base).replace('{plain}', at.plain);
        // An absent field and a null one are the same fact, and this run's address is not part of the answer.
        const shown = (value) => {
          if (Array.isArray(value)) return value.map(shown);
          if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value).filter(([, v]) => v !== null && v !== undefined).map(([k, v]) => [k, shown(v)]));
          return typeof value === 'string' ? value.replaceAll(at.base, '{base}') : value;
        };
        const began = performance.now();
        let result;
        try {
          result = { value: shown(await ask(make(host.token, base), base, args)) };
        } catch (e) {
          if (code(e) === null) throw e;
          // Everything a log would hold of it: the message, the causes and the attributes.
          const text = inspect(e, { depth: 12, showHidden: true, maxStringLength: null, maxArrayLength: null }) + String(e.stack);
          result = { refused: code(e), leaked: text.includes(host.token.slice(0, 12)) };
        }
        if (performance.now() - began > 30_000) result.waited = true;
        const heard = await control('/requests');
        return { ...result, sent: heard.sent, ...(heard.posted.length ? { posted: shown(heard.posted) } : {}), ...(heard.elsewhere ? { elsewhere: heard.elsewhere } : {}), ...(heard.plain ? { plain: heard.plain } : {}) };
      },
    },
    error: code,
  };
}
