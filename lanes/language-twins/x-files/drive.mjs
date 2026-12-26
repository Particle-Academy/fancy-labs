// The x-files family through @particle-academy/fancy-x-files. Twin of drive.php and drive.py.
export default async function (load, job) {
  const { AgentsTxt, HonorsRobots, HumansTxt, LlmsTxt, Registry, RobotsPolicy, RobotsTxt, SecurityTxt, Sitemap, wellKnownResponse } = await load(job.package);
  const builders = { robots: RobotsTxt, security: SecurityTxt, llms: LlmsTxt, humans: HumansTxt, sitemap: Sitemap, agents: AgentsTxt };
  const build = (kind, config) => builders[kind].fromArray(config);
  const answers = (policy, asks) => asks.map((ask) => policy.allowed(...ask));

  return {
    ops: {
      file({ kind, config }) {
        const file = build(kind, config);
        return { path: file.path(), type: file.contentType(), issues: file.validate(), text: file.render() };
      },
      issues: ({ kind, config }) => build(kind, config).validate().length,
      robots({ steps, asks }) {
        const robots = RobotsTxt.make();
        for (const [method, ...args] of steps) robots[method](...args);
        const text = robots.render();
        return { text, issues: robots.validate(), answers: answers(RobotsPolicy.parse(text), asks) };
      },
      allowed: ({ robots, asks }) => answers(RobotsPolicy.parse(robots), asks),
      'allowed-long': ({ stars, length }) => HonorsRobots.allows(`User-agent: *\nDisallow: /${'*a'.repeat(stars)}*b`, `/${'a'.repeat(length)}`, 'MyCrawler'),
      registry({ files, serve }) {
        const registry = new Registry();
        for (const [kind, config] of files) registry.add(build(kind, config));
        return {
          paths: registry.paths(),
          issues: Object.fromEntries(Object.entries(registry.validate()).map(([path, issues]) => [path, issues.length])),
          served: serve.map((path) => {
            const found = wellKnownResponse(registry, path);
            return found && { status: found.status, type: found.headers['Content-Type'], body: found.body };
          }),
        };
      },
    },
    error: (e) => (e instanceof RangeError ? 'bad date' : null),
  };
}
