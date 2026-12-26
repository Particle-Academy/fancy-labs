"""The git-<host> families in Python: one driver, given each host's provider. Twin of drive.php and drive.mjs."""

import json
import time
import traceback
from urllib.request import ProxyHandler, Request, build_opener

from fancy_git import GitError


def code(problem):
    return str(getattr(problem.code, "value", problem.code)) if isinstance(problem, GitError) else None


def driver(job, make, ref):
    """`make(token, base_url)` builds the provider; `ref(base_url)` names the repository."""
    host = job["workspace"]
    token = host["token"]
    opener = build_opener(ProxyHandler({}))

    def control(path, body=None):
        with opener.open(Request(host["control"] + path, data=json.dumps(body or {}).encode()), timeout=10) as answer:
            return json.load(answer)

    def ask(provider, base, args):
        at, do = ref(base), args["call"]
        if do == "identify":
            return provider.identify({"name": "origin", "fetchUrl": args["remote"]}) or "none"
        if do == "repository":
            return provider.repository(at)
        if do == "numbers":
            page = provider.list_reviews(at, {"state": args["state"]}) if "state" in args else provider.list_reviews(at)
            return [item["number"] for item in page["items"]]
        if do == "walk":
            pages, items, cursor = 0, [], None
            while pages < 6:
                page = provider.list_reviews(at, {"state": args["state"], "limit": args["limit"], **({} if cursor is None else {"cursor": cursor})})
                pages, items, cursor = pages + 1, items + page["items"], page.get("nextCursor")
                if cursor is None:
                    break
            return {"pages": pages, "items": items}
        if do == "getReview":
            return provider.get_review(at, args["number"])
        if do == "createReview":
            return provider.create_review(at, args["input"])
        if do == "compare":
            return provider.compare(at, args["from"], args["to"])
        return provider.checks(at, args["revision"])

    def call(args):
        at = control("/scenario", {"twin": "python", "provider": host["provider"], "id": args["scenario"]})
        base = args.get("base", "{base}").replace("{base}", at["base"]).replace("{plain}", at["plain"])

        def shown(value):
            """An absent field and a null one are the same fact, and this run's address is not part of the answer."""
            if isinstance(value, dict):
                return {key: shown(v) for key, v in value.items() if v is not None}
            if isinstance(value, list | tuple):
                return [shown(v) for v in value]
            return value.replace(at["base"], "{base}") if isinstance(value, str) else value

        began = time.monotonic()
        try:
            result = {"value": shown(ask(make(token, base), base, args))}
        except GitError as refused:
            # Everything a log would hold of it: the message, the chain and the attributes.
            text = "".join(traceback.format_exception(refused)) + repr(refused) + repr(vars(refused))
            result = {"refused": code(refused), "leaked": token[:12] in text}
        if time.monotonic() - began > 30:
            result["waited"] = True
        heard = control("/requests")
        return {**result, **{key: shown(value) for key, value in heard.items() if value}, "sent": heard["sent"]}

    return {"call": call}, code
