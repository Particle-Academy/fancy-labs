// The git family through @particle-academy/fancy-git. Twin of drive.php and drive.py.
import { existsSync, readFileSync, realpathSync } from 'node:fs';
import { basename } from 'node:path';

export default async function (load, job) {
  const { GitError, GitRepository, ProviderRegistry, redactSecrets } = await load(job.package);
  const error = (e) => (e instanceof GitError ? e.code : null);
  const real = (path) => realpathSync.native(path).toLowerCase();

  const take = (repo, dir) => {
    const mode = ({ propose }) => (propose ? { pendingMode: 'propose' } : {});
    return {
      info: async () => {
        const info = await repo.info();
        return { ...info, root: real(info.root) === real(dir) };
      },
      status: () => repo.status(),
      log: ({ do: _, ...query }) => repo.log(query),
      diff: ({ do: _, ...query }) => repo.diff(query),
      'diff-files': async ({ staged, paths }) => (await repo.diff({ staged, paths })).files,
      'diff-outside': async () => {
        try {
          return `read: ${(await repo.diff({ from: `${job.workspace.outside}/one.txt`, to: `${job.workspace.outside}/two.txt` })).patch}`;
        } catch (e) {
          if (e instanceof GitError) return 'refused';
          throw e;
        }
      },
      branches: () => repo.branches(),
      stage: (s) => repo.stage(s.paths, mode(s)),
      unstage: (s) => repo.unstage(s.paths, mode(s)),
      commit: async (s) => {
        const made = await repo.commit(s.message, mode(s));
        if (s.propose) return made;
        const { parents, authorName, authorEmail, subject } = made;
        return { parents, authorName, authorEmail, subject };
      },
      checkout: (s) => repo.checkout(s.target, mode(s)),
      fetch: (s) => repo.fetch(s.remote, mode(s)),
      pull: (s) => repo.pull(s.remote, s.branch, mode(s)),
      push: (s) => repo.push(s.remote, s.branch, mode(s)),
      exists: ({ path }) => existsSync(`${dir}/${path}`),
      'remote-head': ({ branch }) => readFileSync(`${job.workspace.remote}/refs/heads/${branch}`, 'utf8').trim(),
    };
  };

  // A host's adapter as its author would write it, answering from recorded responses.
  const adapter = (kind, host, responses) => {
    const get = async (path) => {
      const { status, body } = responses[path];
      if (status !== 200) throw new GitError('auth', body.message);
      return body;
    };
    return {
      kind,
      identify({ fetchUrl }) {
        const url = new URL(fetchUrl);
        const [, owner, name] = url.pathname.split('/');
        return url.hostname === host ? { provider: kind, owner, name: basename(name, '.git') } : null;
      },
      async listReviews({ owner, name }, { state }) {
        const pulls = await get(`/repos/${owner}/${name}/pulls?state=${state}`);
        return { items: pulls.map((r) => ({ id: String(r.id), number: r.number, title: r.title, state: r.state, webUrl: r.html_url, sourceBranch: r.head.ref, targetBranch: r.base.ref, author: r.user.login })) };
      },
      checks: ({ owner, name }, revision) => get(`/repos/${owner}/${name}/commits/${revision}/checks`),
    };
  };

  return {
    ops: {
      async repo({ where, steps }) {
        const dir = job.workspace[where];
        const does = take(new GitRepository(dir), dir);
        const answers = [];
        for (const step of steps) {
          try {
            answers.push((await does[step.do](step)) ?? null);
          } catch (e) {
            if (error(e) === null) throw e;
            answers.push({ error: error(e) });
          }
        }
        return answers;
      },
      redact: ({ texts }) => texts.map((parts) => redactSecrets(parts.join(''))),
      leaks: ({ texts, secret }) => texts.map((text) => redactSecrets(text).includes(secret)),
      async provider({ remotes, responses }) {
        const lab = adapter('gitlab', 'git.example.com', responses);
        const registry = new ProviderRegistry().register(adapter('gitlab', 'old.example.com', responses)).register(adapter('github', 'hub.example.com', responses)).register(lab);
        const found = remotes.map((fetchUrl) => registry.identify({ name: 'origin', fetchUrl }));
        const { provider, ref } = found[0];
        return {
          identified: found.map((f) => f && { kind: f.provider.kind, owner: f.ref.owner, name: f.ref.name }),
          replaced: registry.get('gitlab') === lab,
          unknown: registry.get('bitbucket') ?? null,
          reviews: await provider.listReviews(ref, { state: 'open' }),
          failure: await provider.checks(ref, 'bad').catch((e) => ({ code: error(e), message: e.message })),
        };
      },
    },
    error,
  };
}
