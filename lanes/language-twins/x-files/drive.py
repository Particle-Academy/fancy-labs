"""The x-files family through the fancy-x-files Python package. Twin of drive.php and drive.mjs."""

from fancy_x_files import AgentsTxt, HonorsRobots, HumansTxt, LlmsTxt, Registry, RobotsPolicy, RobotsTxt, SecurityTxt, Sitemap, well_known_response

BUILDERS = {"robots": RobotsTxt, "security": SecurityTxt, "llms": LlmsTxt, "humans": HumansTxt, "sitemap": Sitemap, "agents": AgentsTxt}
METHODS = {"userAgent": "user_agent"}


def driver(job):
    def build(kind, config):
        return BUILDERS[kind].from_array(config)

    def answers(policy, asks):
        return [policy.allowed(*ask) for ask in asks]

    def file(args):
        built = build(args["kind"], args["config"])
        return {"path": built.path(), "type": built.content_type(), "issues": built.validate(), "text": built.render()}

    def robots(args):
        built = RobotsTxt.make()
        for method, *values in args["steps"]:
            getattr(built, METHODS.get(method, method))(*values)
        text = built.render()
        return {"text": text, "issues": built.validate(), "answers": answers(RobotsPolicy.parse(text), args["asks"])}

    def allowed_long(args):
        hostile = "User-agent: *\nDisallow: /" + "*a" * args["stars"] + "*b"
        return HonorsRobots.allows(hostile, "/" + "a" * args["length"], "MyCrawler")

    def served(registry, path):
        found = well_known_response(registry, path)
        return found and {"status": found.status, "type": found.headers["Content-Type"], "body": found.body}

    def registry(args):
        files = Registry()
        for kind, config in args["files"]:
            files.add(build(kind, config))
        return {
            "paths": files.paths(),
            "issues": {path: len(issues) for path, issues in files.validate().items()},
            "served": [served(files, path) for path in args["serve"]],
        }

    ops = {
        "file": file,
        "issues": lambda args: len(build(args["kind"], args["config"]).validate()),
        "robots": robots,
        "allowed": lambda args: answers(RobotsPolicy.parse(args["robots"]), args["asks"]),
        "allowed-long": allowed_long,
        "registry": registry,
    }
    return ops, lambda problem: "bad date" if isinstance(problem, ValueError) else None
