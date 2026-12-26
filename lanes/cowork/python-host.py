"""The `cowork` benchmark's PYTHON host (cowork-python-v1): fancy-cowork the way its
guide tells a consumer to use it, plus the half it leaves to the host: the contracts
and the routes. Publishing and channel auth are the package's own (PusherPublisher,
PusherApp); the HTTP server is the standard library's (lanes/python/json_host.py).

    python -I -B python-host.py --port <port>    serve
    python -I -B python-host.py --doctor         the package's doctor(), nothing bound

CW_BIND=none binds no contract, which is a fresh install: every route must refuse with
its named reason. Otherwise the contracts read the scenario the driver writes to
CW_SCENARIO, the same file the Laravel router and the Node host read:

    {"config": {...}, "members": [...], "grants": {"a": ["*"]}, "acting": {...}, "presence": {...}}

- identify: the `X-Lab-Peer` header the browser app sends. A real host reads its own
  verified session here.
- middleware: one HOST function in front of the defaults, refusing an `app` intent whose
  topic is `lab.blocked` (403 lab.host-refused).

The socket service's connection is read from REVERB_* and never written anywhere. Every
request is one JSON line in CW_EVENTS, in the other hosts' shape. The
execution measurement goes to CW_PYTHON_REPORT_DIR, one file per process.
"""

import http.client
import importlib.util
import json
import os
import re
import socket
import ssl
import sys
import threading
import time
from pathlib import Path
from urllib.parse import unquote

from fancy_cowork import Cowork, MemoryStore, Participant, Presence, PusherApp, PusherPublisher, read_body

ENV = os.environ
UNBOUND = ENV.get("CW_BIND") == "none"
SESSION = re.compile(r"/cowork/sessions/([^/]+)(?:/(activate|join|consent|leave|end|heartbeat|follow|intents))?")
_LOG = threading.Lock()


def log(**event):
    if ENV.get("CW_EVENTS"):
        line = json.dumps({"at": time.time_ns() // 1_000_000, "backend": "python", **event})
        with _LOG, open(ENV["CW_EVENTS"], "a", encoding="utf-8") as file:
            file.write(line + "\n")


def scenario():
    try:
        read = json.loads(Path(ENV["CW_SCENARIO"]).read_text(encoding="utf-8"))
    except (KeyError, OSError, ValueError):
        return {}
    return read if isinstance(read, dict) else {}


# -- the contracts --------------------------------------------------------------


def peer_of(request):
    ref = request.headers.get("X-Lab-Peer", "")
    return ref if re.fullmatch(r"[a-z][a-z0-9-]{0,31}", ref) else None


def identify(request):
    ref = peer_of(request)
    if ref is None:
        return None
    return Participant(ref, label=ref.upper(), acting_for=scenario().get("acting", {}).get(ref))


def members(session, participant):
    return participant.ref in scenario().get("members", [])


def authorize(participant, ability, session, intent):
    return any(glob_match(glob, ability) for glob in scenario().get("grants", {}).get(participant.ref, []))


def config(session):
    return scenario().get("config", {})


def glob_match(glob, value):
    """`*` matches anything, everything else literally."""
    return re.fullmatch(".*".join(map(re.escape, glob.split("*"))), value) is not None


def host_refusal(ctx, intent, next_):
    if intent.get("kind") == "app" and intent.get("topic") == "lab.blocked":
        return {"allow": False, "reason": "lab.host-refused", "status": 403}
    return next_()


# -- one Cowork per presence policy, over one store --------------------------------

_store = MemoryStore()
_apps = {}


def cowork():
    policy = {} if UNBOUND else scenario().get("presence") or {}
    key = json.dumps(policy, sort_keys=True)
    if key not in _apps:
        _apps[key] = build(policy)
    return _apps[key]


class ServiceConnection(http.client.HTTPSConnection):
    """The connection to Genie's TLS socket service, given to the package's `connect` option.

    The certificate's chain and host name are verified. Two defaults are changed for this
    machine only: Python 3.13 also refuses a certificate with no Authority Key Identifier,
    which Genie's local one lacks; and the service listens on IPv4 only, while its name
    lists ::1 first, which costs about 4 s a connection here.
    """

    def connect(self):
        context = ssl.create_default_context()
        context.minimum_version = ssl.TLSVersion.TLSv1_2
        context.verify_flags &= ~ssl.VERIFY_X509_STRICT
        plain = socket.create_connection((socket.gethostbyname(self.host), self.port), self.timeout)
        self.sock = context.wrap_socket(plain, server_hostname=self.host)


def build(policy):
    key, secret = ENV["REVERB_APP_KEY"], ENV["REVERB_APP_SECRET"]

    def service():
        return ServiceConnection(ENV["REVERB_HOST"], int(ENV["REVERB_PORT"]), timeout=5)

    publisher = PusherPublisher(
        app_id=ENV["REVERB_APP_ID"],
        key=key,
        secret=secret,
        host=ENV["REVERB_HOST"],
        port=int(ENV["REVERB_PORT"]),
        scheme=ENV["REVERB_SCHEME"],
        connect=service if ENV["REVERB_SCHEME"] == "https" else None,
    )
    shared = {
        "store": _store,
        "broadcast": publisher.broadcast,
        "pusher": PusherApp(key, secret),
        "on_broadcast_failed": lambda failed: log(type="publish_failed", event=failed.event, reason=failed.reason),
    }
    if UNBOUND:
        return Cowork(**shared)
    names = {"idleMs": "idle_ms", "emptyMs": "empty_ms", "endWhenStarterLeaves": "end_when_starter_leaves"}
    return Cowork(
        identify=identify,
        members=members,
        authorize=authorize,
        config=config,
        middleware=lambda defaults: [host_refusal, *defaults],
        presence=Presence(**{names[name]: value for name, value in policy.items()}),
        on_event=lambda event: log(type="audit", event=event["type"]),
        **shared,
    )


# -- the routes, as the package's guide maps them ----------------------------------


def handle(request, body):
    app = cowork()
    if request.method == "POST" and request.path == "/cowork/sessions":
        return app.create(request, body)
    if request.method == "POST" and request.path == "/cowork/auth":
        return app.auth(request, body)
    match = SESSION.fullmatch(request.path)
    if match is None:
        return None
    session, action = unquote(match[1]), match[2]
    if action is None:
        return app.sync(request, session) if request.method == "GET" else None
    if request.method != "POST":
        return None
    if action == "intents":
        return app.intent(request, session, body, request.headers.get("X-Socket-ID"))
    if action in ("activate", "join", "follow"):
        return getattr(app, action)(request, session, body)
    return getattr(app, action)(request, session)


def route(request):
    body = read_body(request.raw)
    answer = handle(request, body)
    status, reply, headers = (
        (404, {"reason": "lab.not-found"}, {}) if answer is None else (answer.status, answer.body, answer.headers)
    )
    intent = body.get("intent")
    log(
        type="request",
        method=request.method,
        path=request.path,
        peer=peer_of(request),
        kind=intent.get("kind") if isinstance(intent, dict) else None,
        status=status,
        reason=reply.get("reason"),
    )
    return status, reply, headers


def json_host():
    path = Path(__file__).parents[1] / "python" / "json_host.py"
    spec = importlib.util.spec_from_file_location("flabs_json_host", path)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module  # its dataclass looks itself up
    spec.loader.exec_module(module)
    return module


def main(args):
    if args == ["--doctor"]:
        report = Cowork().doctor()
        print(f"cowork doctor: {'ok' if report.ok else 'unbound contracts: ' + ', '.join(report.unbound)}")
        return 0 if report.ok else 1
    report = "cowork-python-unbound.json" if UNBOUND else "cowork-python.json"
    json_host().serve(route, Path(ENV["CW_PYTHON_REPORT_DIR"], report), port=int(args[args.index("--port") + 1]))
    return 0


sys.exit(main(sys.argv[1:]))
