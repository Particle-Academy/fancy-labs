// The seo family through @particle-academy/fancy-seo. Twin of drive.php.
export default async function (load, job) {
  const { FancySeo, junitReport, ...builders } = await load(job.package);

  // A route's payload is a function of its parameters: `{name}` in a title.
  const titled = (payload) => (params) => ({ ...payload, ...(payload.title && { title: payload.title.replace('{name}', params.name) }) });
  const make = ({ site, defaults, routes = {}, noindexRoutes, disallow, llmsTxt }) => {
    const seo = new FancySeo({ ...site, noindexRoutes, disallow, llmsTxt });
    if (defaults) seo.defaults(defaults);
    for (const [name, payload] of Object.entries(routes)) seo.route(name, titled(payload));
    return seo;
  };
  const html = (args) => {
    const seo = make(args);
    if (args.infinite) seo.resolveUsing(() => ({ jsonLd: { '@context': 'https://schema.org', '@type': 'Thing', size: Infinity } }));
    // Asked for on another host: the canonical is the configured site's.
    return seo.head(new Request(`https://other.example.net${args.path}`), { route: args.route, params: args.params, seo: args.seo, nonce: args.nonce });
  };

  return {
    ops: {
      page: async (args) => (await html(args)).split('\n').map((line) => line.trim()).filter(Boolean),
      'page-html': html,
      node: ({ builder, input }) => builders[builder](input),
      async get({ urls, markdown, paths, statusOnly, ...args }) {
        const seo = make(args);
        if (urls) seo.sitemap((map) => urls.forEach((url) => map.add(...url)));
        if (markdown) seo.markdownUsing((path) => markdown[path] ?? null);
        const answers = [];
        for (const path of paths) {
          const response = await seo.handle(new Request(`https://other.example.net${path}`));
          if (response === null) answers.push({ status: 404 });
          else if (statusOnly) answers.push({ status: response.status });
          else answers.push({ status: response.status, type: response.headers.get('content-type').split(';')[0], body: await response.text() });
        }
        return answers;
      },
      'sitemap-returned': (args) => make(args).sitemap(() => ['/', '/about']).sitemapXml(),
      async lint({ pages, ...args }) {
        const report = await make(args).validate(pages, { strict: true });
        return { ok: report.ok, findings: report.findings.map((f) => [f.route, f.uri, f.severity, f.message]), junit: junitReport(report.findings) };
      },
    },
    error: (e) => (e instanceof TypeError && /returned 2 URL/.test(e.message) ? 'provider returned its URLs' : null),
  };
}
