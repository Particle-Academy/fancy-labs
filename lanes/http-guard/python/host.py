"""The `http-guard` benchmark's FastAPI host, as a real HTTP server on loopback.

    python host.py <job.json>

Three FastAPI apps, one per profile in lanes/http-guard/scenarios.json (the
app-wide request-id settings differ), each set up the way fancy-http-guard's
AGENTS.md tells a consumer to:

    app = FastAPI(debug=True)
    fancy_http_guard.install(app, ...)

Debug mode is on deliberately: a crash must stay a fixed 500 there too
(SPEC 4.2). The routes and what they raise come from the same scenarios file
the Laravel host reads, so the two hosts serve one script. `/p/<profile>/...`
picks the app.

## Why it carries its own HTTP server

As in the sidecar-auth benchmark: an ASGI server (uvicorn) would be a third
party dependency nobody approved, and this one is also the instrument. Body
bytes are read from the socket ONLY when the application awaits `receive()`,
and counted; `app_read` is what the application had taken when it started its
response. Content-Length bodies are offered in chunks of at most 1024 bytes,
chunked bodies one transport chunk at a time. After the response, anything the
client still sends is drained and discarded, never shown to the application.

Prints {"listening": <port>}; a POST to /__lab/stop stops it, and it writes
the distributions whose modules it loaded (with PEP 610 origin) on the way out.
"""

import asyncio
import json
import os
import sys
import importlib.util
from pathlib import Path
from typing import Any
from urllib.parse import parse_qs

from fastapi import FastAPI, Request
from fastapi.exceptions import RequestValidationError
from fastapi.responses import JSONResponse, Response
from starlette.exceptions import HTTPException

import fancy_http_guard as guard

_spec = importlib.util.spec_from_file_location("lab_behaviour_coverage", Path(__file__).resolve().parents[2] / "python/behaviour_coverage.py")
_coverage_module = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_coverage_module)
COVERAGE = None

JOB = json.load(open(sys.argv[1], encoding="utf-8"))
DOC = json.load(open(JOB["scenarios"], encoding="utf-8"))
MAX_HEAD = 16384


def _raise(t: dict[str, Any]) -> Any:
    """What a scenario's `throws` entry describes (SPEC 4, Starlette / FastAPI column)."""
    kind = t["kind"]
    if kind == "http":
        raise HTTPException(status_code=t["status"], detail=t.get("message"), headers=t.get("headers"))
    if kind == "crash":
        raise RuntimeError(t["message"])
    if kind == "validation":
        raise RequestValidationError(
            [
                {"loc": ("body", *[int(p) if p.isdigit() else p for p in e["field"].split(".")]), "msg": e["message"], "type": "value_error"}
                for e in t["errors"]
            ]
        )
    if kind == "public":
        raise guard.HttpError(t["status"], t["message"], error=t["error"], public=True, retry_after=t.get("retryAfter"))
    if kind == "response":
        return Response(status_code=t["status"], headers=t.get("headers") or {})
    raise LookupError("unknown throw kind")


def _app(profile: str, settings: dict[str, Any]) -> FastAPI:
    app = FastAPI(debug=True)
    guard.install(
        app,
        request_id_header=settings.get("requestIdHeader", "x-request-id"),
        trust_incoming_request_id=bool(settings.get("trustIncomingRequestId", False)),
    )

    async def echo(request: Request) -> JSONResponse:
        import hashlib

        data = await request.body()
        return JSONResponse({"ok": True, "bytes": len(data), "sha256": hashlib.sha256(data).hexdigest()})

    for name, limits in DOC["routes"].items():
        # A fresh function per route: the guard marks the endpoint it decorates.
        async def endpoint(request: Request) -> JSONResponse:
            return await echo(request)

        endpoint.__name__ = f"echo_{name}"
        marked = guard.guard(**limits)(endpoint) if limits else endpoint
        app.add_api_route(f"/p/{profile}/{name}", marked, methods=["POST"], name=f"{profile}.{name}")

    @app.get(f"/p/{profile}/throw/{{case}}")
    async def throw(case: str) -> Any:
        return _raise(DOC["throws"][case])

    return app


APPS = {name: _app(name, settings) for name, settings in DOC["profiles"].items()}


def _event(event: dict[str, Any]) -> None:
    with open(JOB["events"], "a", encoding="utf-8") as fh:
        fh.write(json.dumps(event, sort_keys=True) + "\n")


async def _handle(reader: asyncio.StreamReader, writer: asyncio.StreamWriter, stop: asyncio.Event) -> None:
    try:
        head = await reader.readuntil(b"\r\n\r\n")
    except (asyncio.IncompleteReadError, asyncio.LimitOverrunError, ConnectionError):
        writer.close()
        return

    lines = head[:-4].decode("latin-1").split("\r\n")
    method, target, _version = (lines[0].split(" ", 2) + ["", ""])[:3]
    headers = []
    for line in lines[1:]:
        name, _, value = line.partition(":")
        headers.append((name.strip().lower().encode("latin-1"), value.strip().encode("latin-1")))
    path, _, query = target.partition("?")
    if method == "POST" and path == "/__lab/stop":
        writer.write(b"HTTP/1.1 204 No Content\r\nconnection: close\r\n\r\n")
        await writer.drain()
        writer.close()
        stop.set()
        return

    found = {k.decode("latin-1"): v.decode("latin-1") for k, v in headers}
    length_header = found.get("content-length")
    if found.get("transfer-encoding", "").lower() == "chunked":
        mode, remaining = "chunked", 0
    elif length_header is not None and length_header.isdigit() and len(length_header) <= 15:
        mode, remaining = "length", int(length_header)
    elif length_header is not None:
        mode, remaining = "unknown", 0
    else:
        mode, remaining = "none", 0

    stats: dict[str, Any] = {"kind": "request", "scenario": (parse_qs(query).get("scenario") or [""])[0], "method": method, "path": path,
                             "pulled": 0, "app_read": None, "error": None}
    state = {"done": mode == "none" or (mode == "length" and remaining == 0), "remaining": remaining}
    finished = asyncio.Event()

    async def next_bytes() -> bytes:
        if state["done"]:
            return b""
        try:
            if mode == "length":
                chunk = await asyncio.wait_for(reader.read(min(1024, state["remaining"])), timeout=5)
                state["remaining"] -= len(chunk)
                state["done"] = state["remaining"] <= 0 or chunk == b""
                return chunk
            if mode == "chunked":
                size = (await asyncio.wait_for(reader.readline(), timeout=5)).strip().split(b";")[0]
                n = int(size or b"0", 16)
                if n == 0:
                    await asyncio.wait_for(reader.readline(), timeout=5)
                    state["done"] = True
                    return b""
                data = await asyncio.wait_for(reader.readexactly(n + 2), timeout=5)
                return data[:n]
            chunk = await asyncio.wait_for(reader.read(1024), timeout=1)
            state["done"] = chunk == b""
            return chunk
        except (TimeoutError, asyncio.IncompleteReadError, ConnectionError, ValueError):
            state["done"] = True
            return b""

    async def receive() -> dict[str, Any]:
        if not state["done"]:
            chunk = await next_bytes()
            stats["pulled"] += len(chunk)
            if state["done"]:
                stats["offered_end"] = True
            return {"type": "http.request", "body": chunk, "more_body": not state["done"]}
        if not stats.get("offered_end"):
            stats["offered_end"] = True
            return {"type": "http.request", "body": b"", "more_body": False}
        await finished.wait()
        return {"type": "http.disconnect"}

    out_head: list[bytes] = []
    out_body: list[bytes] = []

    async def send(message: dict[str, Any]) -> None:
        if message["type"] == "http.response.start":
            stats["app_read"] = stats["pulled"]
            stats["status"] = message["status"]
            out_head.append(f"HTTP/1.1 {message['status']} X\r\n".encode("latin-1"))
            for name, value in message.get("headers", []):
                if name.lower() not in (b"content-length", b"connection"):
                    out_head.append(name + b": " + value + b"\r\n")
        elif message["type"] == "http.response.body":
            out_body.append(message.get("body", b""))
            if not message.get("more_body", False):
                finished.set()

    profile = path.split("/")[2] if path.startswith("/p/") and path.count("/") >= 2 else "default"
    scope = {
        "type": "http",
        "asgi": {"version": "3.0"},
        "http_version": "1.1",
        "method": method,
        "scheme": "http",
        "path": path,
        "raw_path": path.encode("latin-1"),
        "query_string": query.encode("latin-1"),
        "root_path": "",
        "headers": headers,
        "client": writer.get_extra_info("peername"),
        "server": writer.get_extra_info("sockname"),
    }
    try:
        with COVERAGE.request():
            await APPS.get(profile, APPS["default"])(scope, receive, send)
    except Exception as exc:  # the class only: an exception's text could carry input
        stats["error"] = type(exc).__name__
    if not out_head:
        out_head, out_body = [b"HTTP/1.1 599 X\r\n"], []
        stats["app_read"] = stats["pulled"]
    body = b"".join(out_body)
    writer.write(b"".join(out_head) + f"content-length: {len(body)}\r\nconnection: close\r\n\r\n".encode("latin-1") + body)
    await writer.drain()
    try:
        writer.write_eof()
    except (OSError, RuntimeError):
        pass

    drained = 0
    try:
        while True:
            chunk = await asyncio.wait_for(reader.read(65536), timeout=2)
            if chunk == b"":
                break
            drained += len(chunk)
    except (TimeoutError, ConnectionError):
        pass
    stats["drained_after_response"] = drained
    del stats["pulled"]
    stats.pop("offered_end", None)
    _event(stats)
    try:
        writer.close()
        await writer.wait_closed()
    except ConnectionError:
        pass


def _loaded() -> dict[str, Any]:
    """Imports stay visible; only measured request-time function entries are use."""
    return COVERAGE.report()


async def main() -> None:
    global COVERAGE
    COVERAGE = _coverage_module.BehaviourCoverage()
    COVERAGE.start()
    stop = asyncio.Event()
    server = await asyncio.start_server(lambda r, w: _handle(r, w, stop), "127.0.0.1", 0, limit=MAX_HEAD)
    port = server.sockets[0].getsockname()[1]
    _event({"kind": "version", "package": "fancy-http-guard", "version": guard.__version__, "module": guard.__file__})
    print(json.dumps({"listening": port}), flush=True)
    async with server:
        await stop.wait()
    server.close()
    await server.wait_closed()
    COVERAGE.stop()
    with open(JOB["loaded"], "w", encoding="utf-8") as fh:
        json.dump(_loaded(), fh, indent=1)


if __name__ == "__main__":
    asyncio.run(main())
