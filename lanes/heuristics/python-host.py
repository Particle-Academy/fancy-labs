"""The real candidate ASGIApp on the lab's small stdlib HTTP bridge.

This is a test adapter, not a production ASGI server. HTTP headers retain
order and repeats; every browser-facing response header comes from ASGIApp.
Closing stdin drains requests and writes measured execution plus stored state.
"""
import asyncio
import importlib.util
import json
from pathlib import Path
import sys
import threading
from urllib.parse import urlsplit

from fancy_heuristics import ASGIApp, Config, Heuristics, SQLiteStore

job = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))
database = Path(job["database"])
if database.exists():
    raise RuntimeError("A heuristics host needs a fresh private database")
store = SQLiteStore(database)
analytics = Heuristics(store, config=Config(allowed_origins=(job["origin"],),
    ip_hash_key=b"lab-only-fixed-hmac-key", throttle_requests=0), clock=lambda: job["now"])
app = ASGIApp(analytics)
requests = []
lock = threading.Lock()


def snapshot():
    with lock:
        seen = list(requests)
    return {"events": list(store.iter_events()), "sessions": store.sessions(), "pings": store.pings(),
        "heatmap": analytics.heatmap("browser-site", "/fixture", 2), "requests": seen}


async def dispatch(request):
    target = urlsplit(request.target)
    messages = [{"type": "http.request", "body": request.raw, "more_body": False}]
    sent = []

    async def receive():
        if not messages:
            raise RuntimeError("The ASGI app read past the complete body")
        return messages.pop(0)

    async def send(message):
        sent.append(message)

    await app({"type": "http", "asgi": {"version": "3.0"}, "http_version": "1.0",
        "method": request.method, "scheme": "http", "path": target.path,
        "raw_path": target.path.encode("ascii"), "query_string": target.query.encode("ascii"),
        "headers": [(name.lower().encode("latin1"), value.encode("latin1")) for name, value in request.headers.raw_items()],
        "client": (request.peer, 0)}, receive, send)
    if len(sent) != 2 or sent[0].get("type") != "http.response.start" or sent[1].get("type") != "http.response.body":
        raise RuntimeError("The ASGI app wrote an incomplete response")
    status, headers, body = sent[0]["status"], sent[0].get("headers", []), sent[1]["body"]
    entry = {"method": request.method, "path": request.path, "origin": request.headers.get("Origin"),
        "credential": "heuristics_lab=credential-sentinel" in request.headers.get("Cookie", ""),
        "status": status, "cors": {name.decode("latin1"): value.decode("latin1") for name, value in headers},
        "headers": [[name.decode("latin1"), value.decode("latin1")] for name, value in headers]}
    if request.method == "POST" and request.path == "/heuristics/collect":
        entry["batch"] = json.loads(request.raw)
        entry["result"] = json.loads(body)
    with lock:
        requests.append(entry)
    return status, body, headers


def route(request):
    if request.method == "GET" and request.path == "/lab/state":
        return 200, json.dumps(snapshot()).encode("ascii"), [(b"content-type", b"application/json")]
    return asyncio.run(dispatch(request))


bridge_path = Path(__file__).resolve().parents[1] / "python/json_host.py"
spec = importlib.util.spec_from_file_location("heuristics_bridge", bridge_path)
bridge = importlib.util.module_from_spec(spec)
sys.modules["heuristics_bridge"] = bridge
spec.loader.exec_module(bridge)
try:
    bridge.serve(route, job["measurement"], raw=True)
    state = snapshot()
    store.close()
    files = [path for path in [database, Path(str(database) + "-wal"), Path(str(database) + "-shm")] if path.is_file()]
    state["database_no_raw_ip"] = all(raw not in path.read_bytes() for path in files for raw in [b"127.0.0.1", b"::1"])
    state["database_files_checked"] = len(files)
    state["database_size"] = sum(path.stat().st_size for path in files)
    Path(job["state"]).write_text(json.dumps(state, indent=1), encoding="utf-8")
finally:
    store.close()
