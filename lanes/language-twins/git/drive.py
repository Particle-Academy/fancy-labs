"""The git family through the fancy-git Python package. Twin of drive.php and drive.mjs."""

import json
import os
from urllib.parse import urlsplit

from fancy_git import GitError, GitErrorCode, GitRepository, OperationProposal, ProviderRegistry, redact
from fancy_git.http import HttpRequest, UrllibTransport, require_base_url, require_token
from fancy_git.testing import FakeTransport, json_response


def error(problem):
    return str(getattr(problem.code, "value", problem.code)) if isinstance(problem, GitError) else None


def attempt(call):
    try:
        return call()
    except GitError as refused:
        return {"error": error(refused)}


def plain(result):
    return result.to_dict() if isinstance(result, OperationProposal) else result


def real(path):
    return os.path.realpath(path).lower()


def take(repo, dir, workspace):
    def info(s):
        return {**repo.info().to_dict(), "root": real(repo.info().root) == real(dir)}

    def status(s):
        found = repo.status().to_dict()
        # An absent side of a change is left out of the JSON here, and null in Node.
        return {**found, "files": [{"index": None, "worktree": None, **file} for file in found["files"]]}

    def diff(s):
        return repo.diff(s.get("from"), s.get("to"), staged=s.get("staged", False), paths=s.get("paths", ())).to_dict()

    def diff_outside(s):
        try:
            return "read: " + repo.diff(workspace["outside"] + "/one.txt", workspace["outside"] + "/two.txt").patch
        except GitError:
            return "refused"

    def commit(s):
        made = repo.commit(s["message"], propose=s.get("propose", False))
        if isinstance(made, OperationProposal):
            return made
        return {key: value for key, value in made.to_dict().items() if key in ("parents", "authorName", "authorEmail", "subject")}

    def remote_head(s):
        with open(f"{workspace['remote']}/refs/heads/{s['branch']}", encoding="ascii") as file:
            return file.read().strip()

    return {
        "info": info,
        "status": status,
        "log": lambda s: [c.to_dict() for c in repo.log(s.get("ref"), limit=s.get("limit", 50), skip=s.get("skip", 0))],
        "diff": diff,
        "diff-files": lambda s: list(repo.diff(staged=s["staged"], paths=s["paths"]).files),
        "diff-outside": diff_outside,
        "branches": lambda s: [b.to_dict() for b in repo.branches()],
        "stage": lambda s: repo.stage(s["paths"], propose=s.get("propose", False)),
        "unstage": lambda s: repo.unstage(s["paths"], propose=s.get("propose", False)),
        "commit": commit,
        "checkout": lambda s: repo.checkout(s["target"], propose=s.get("propose", False)),
        "fetch": lambda s: repo.fetch(s["remote"], propose=s.get("propose", False)),
        "pull": lambda s: repo.pull(s["remote"], s.get("branch"), propose=s.get("propose", False)),
        "push": lambda s: repo.push(s["remote"], s.get("branch"), propose=s.get("propose", False)),
        "exists": lambda s: os.path.exists(f"{dir}/{s['path']}"),
        "remote-head": remote_head,
    }


class Adapter:
    """A host's adapter as its author would write it, over the package's own transport double."""

    def __init__(self, kind, host, responses):
        self.kind, self.host, self.responses = kind, host, responses

    def _get(self, path):
        recorded = self.responses[path]
        transport = FakeTransport([json_response(recorded["body"], recorded["status"])])
        response = transport.send(HttpRequest("GET", f"https://{self.host}{path}"))
        body = json.loads(response.body)
        if response.status != 200:
            raise GitError(GitErrorCode.AUTH, body["message"])
        return body

    def identify(self, remote):
        url = urlsplit(remote["fetchUrl"])
        owner, name = url.path.strip("/").split("/")
        return {"provider": self.kind, "owner": owner, "name": name.removesuffix(".git")} if url.hostname == self.host else None

    def list_reviews(self, ref, query=None):
        pulls = self._get(f"/repos/{ref['owner']}/{ref['name']}/pulls?state={query['state']}")
        return {
            "items": [
                {"id": str(r["id"]), "number": r["number"], "title": r["title"], "state": r["state"], "webUrl": r["html_url"],
                 "sourceBranch": r["head"]["ref"], "targetBranch": r["base"]["ref"], "author": r["user"]["login"]}
                for r in pulls
            ]
        }  # fmt: skip

    def checks(self, ref, revision):
        return self._get(f"/repos/{ref['owner']}/{ref['name']}/commits/{revision}/checks")


def provider(args):
    lab = Adapter("gitlab", "git.example.com", args["responses"])
    registry = ProviderRegistry()
    for one in (Adapter("gitlab", "old.example.com", args["responses"]), Adapter("github", "hub.example.com", args["responses"]), lab):
        registry.register(one)
    found = [registry.identify({"name": "origin", "fetchUrl": url}) for url in args["remotes"]]
    chosen, ref = found[0]
    try:
        failure = chosen.checks(ref, "bad")
    except GitError as refused:
        failure = {"code": error(refused), "message": refused.message}
    return {
        "identified": [f and {"kind": f.provider.kind, "owner": f.ref["owner"], "name": f.ref["name"]} for f in found],
        "replaced": registry.get("gitlab") is lab,
        "unknown": registry.get("bitbucket"),
        "reviews": chosen.list_reviews(ref, {"state": "open"}),
        "failure": failure,
    }


def http(args):
    return {
        "bases": [attempt(lambda base=base: require_base_url(base, "Example")) for base in args["bases"]],
        "tokens": [attempt(lambda token=token: require_token(token, "Example")) for token in args["tokens"]],
        "plain": attempt(lambda: UrllibTransport().send(HttpRequest("GET", "http://git.example.com/"))),
    }


def driver(job):
    def repo(args):
        dir = job["workspace"][args["where"]]
        does = take(GitRepository(dir), dir, job["workspace"])
        return [attempt(lambda step=step: plain(does[step["do"]](step))) for step in args["steps"]]

    ops = {
        "repo": repo,
        "redact": lambda args: [redact("".join(parts)) for parts in args["texts"]],
        "leaks": lambda args: [args["secret"] in redact(text) for text in args["texts"]],
        "provider": provider,
        "http": http,
    }
    return ops, error
