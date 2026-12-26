"""The `sidecar-auth` benchmark's Python sidecar: a FastAPI app on loopback.

A Laravel host calls it with `Http::withServiceToken(...)`; this app verifies
every call with `fancy_service_token`'s ServiceTokenMiddleware, exactly as the
package's README tells a consumer to.

    python sidecar.py

Configuration comes from the environment, never from a file in the run
directory, because two of the values are secrets:

    FST_KEYS          JSON list of {"kid", "secret_hex", "accept_until"}
    FST_AUDIENCE      this sidecar's name
    FST_ISSUER        the Laravel app's name
    FST_CLOCK_SKEW    seconds (default 10)
    SIDECAR_LOG       the sidecar's log file (logging, with the request id)
    SIDECAR_EVENTS    one JSON line per request: the body-read counters
    SIDECAR_LOADED    written on exit: the distributions whose modules loaded

It prints `{"listening": <port>}` once it is serving, and stops when its stdin
reaches EOF (the runner closes it), so it exits normally and writes
SIDECAR_LOADED on every platform.

## Why it carries its own HTTP server

FastAPI needs an ASGI server, and the usual one (uvicorn) would be a third
party dependency the owner has not approved. The server below is ours, about
a hundred lines, and it is also the instrument: it reads request body bytes
from the socket ONLY when the application awaits `receive()`, and it counts
them. A refusal "before the body is read" is therefore a measured zero, not a
claim: `body_bytes_to_app` and `receive_calls` at the moment the response
starts. After the response it drains any unread body (so the client gets the
response rather than a reset) and reports that separately as
`drained_after_response`; those bytes never reach the application.
"""

from __future__ import annotations

import asyncio
import contextvars
import json
import logging
import os
import sys
import threading
import time
import importlib.util
from pathlib import Path
from typing import Any
from urllib.parse import parse_qs

from fastapi import Depends, FastAPI
from pydantic import BaseModel

from fancy_service_token import Claims, Key, RequestIdLogFilter, ServiceTokenMiddleware, Verifier, current_request_id
from fancy_service_token.depends import service_token_claims

_spec = importlib.util.spec_from_file_location("lab_behaviour_coverage", Path(__file__).resolve().parents[2] / "python/behaviour_coverage.py")
_coverage_module = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(_coverage_module)
COVERAGE = None

STATS: contextvars.ContextVar[dict[str, Any] | None] = contextvars.ContextVar("sidecar_stats", default=None)
MAX_HEAD = 16384


def _logger() -> logging.Logger:
    handler = logging.FileHandler(os.environ["SIDECAR_LOG"], encoding="utf-8")
    handler.addFilter(RequestIdLogFilter())
    handler.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(name)s rid=%(request_id)s %(message)s"))
    root = logging.getLogger()
    root.setLevel(logging.DEBUG)
    root.addHandler(handler)
    return logging.getLogger("sidecar")


log = _logger()

verifier = Verifier(
    keys=[
        Key(k["kid"], bytes.fromhex(k["secret_hex"]), accept_until=k.get("accept_until"))
        for k in json.loads(os.environ["FST_KEYS"])
    ],
    audience=os.environ["FST_AUDIENCE"],
    issuer=os.environ["FST_ISSUER"],
    clock_skew=int(os.environ.get("FST_CLOCK_SKEW", "10")),
)

app = FastAPI()
app.add_middleware(ServiceTokenMiddleware, verifier=verifier)


class Job(BaseModel):
    document: str
    pages: list[str]


@app.post("/ocr")
def ocr(job: Job, claims: Claims = Depends(service_token_claims)) -> dict[str, Any]:
    stats = STATS.get()
    if stats is not None:
        stats["handler_entered"] = True
        stats["handler_request_id"] = claims.request_id
    log.info("ocr %s: %d pages for request %s", job.document, len(job.pages), current_request_id())
    return {"ok": True, "request_id": claims.request_id, "pages": len(job.pages), "kid": claims.kid}


# --------------------------------------------------------------- the server


def _event(stats: dict[str, Any]) -> None:
    with open(os.environ["SIDECAR_EVENTS"], "a", encoding="utf-8") as fh:
        fh.write(json.dumps(stats, sort_keys=True) + "\n")


async def _handle(reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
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
    length = int(next((v for k, v in headers if k == b"content-length"), b"0") or b"0")

    stats: dict[str, Any] = {
        "at": time.time(),
        "method": method,
        "path": path,
        "scenario": (parse_qs(query).get("scenario") or [""])[0],
        "content_length": length,
        "receive_calls": 0,
        "body_bytes_to_app": 0,
        "handler_entered": False,
        "handler_request_id": None,
    }
    remaining = length
    finished = asyncio.Event()
    body_done = False

    async def receive() -> dict[str, Any]:
        nonlocal remaining, body_done
        stats["receive_calls"] += 1
        if not body_done:
            chunk = await reader.read(min(65536, remaining)) if remaining > 0 else b""
            remaining -= len(chunk)
            stats["body_bytes_to_app"] += len(chunk)
            body_done = remaining <= 0 or chunk == b""
            return {"type": "http.request", "body": chunk, "more_body": not body_done}
        await finished.wait()
        return {"type": "http.disconnect"}

    async def send(message: dict[str, Any]) -> None:
        if message["type"] == "http.response.start":
            # The verdict on "before the body is read": what the app had taken
            # from the socket when it decided to answer.
            stats["status"] = message["status"]
            stats["at_response_start"] = {"receive_calls": stats["receive_calls"], "body_bytes_to_app": stats["body_bytes_to_app"]}
            out = [f"HTTP/1.1 {message['status']} X".encode("latin-1")]
            for name, value in message.get("headers", []):
                if name.lower() == b"www-authenticate":
                    stats["www_authenticate"] = value.decode("latin-1")
                out.append(name + b": " + value)
            out.append(b"connection: close")
            writer.write(b"\r\n".join(out) + b"\r\n\r\n")
        elif message["type"] == "http.response.body":
            writer.write(message.get("body", b""))
            if not message.get("more_body", False):
                await writer.drain()
                finished.set()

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
    token = STATS.set(stats)
    try:
        with COVERAGE.request():
            await app(scope, receive, send)
    except Exception as exc:  # the class only: an exception's text could carry input
        stats["error"] = type(exc).__name__
    finally:
        STATS.reset(token)

    drained = 0
    try:
        while remaining > 0:
            chunk = await asyncio.wait_for(reader.read(min(65536, remaining)), timeout=5)
            if chunk == b"":
                break
            remaining -= len(chunk)
            drained += len(chunk)
    except (TimeoutError, ConnectionError):
        pass
    stats["drained_after_response"] = drained
    _event(stats)
    try:
        writer.close()
        await writer.wait_closed()
    except ConnectionError:
        pass


def _loaded() -> dict[str, Any]:
    """Keep import diagnostics separately from measured request behavior."""
    return COVERAGE.report()


async def main() -> None:
    global COVERAGE
    COVERAGE = _coverage_module.BehaviourCoverage()
    COVERAGE.start()
    stop = asyncio.Event()
    loop = asyncio.get_running_loop()

    def wait_for_eof() -> None:
        sys.stdin.buffer.read()
        loop.call_soon_threadsafe(stop.set)

    server = await asyncio.start_server(_handle, "127.0.0.1", 0, limit=MAX_HEAD)
    port = server.sockets[0].getsockname()[1]
    threading.Thread(target=wait_for_eof, daemon=True).start()
    print(json.dumps({"listening": port}), flush=True)
    async with server:
        await stop.wait()
    server.close()
    await server.wait_closed()
    COVERAGE.stop()
    with open(os.environ["SIDECAR_LOADED"], "w", encoding="utf-8") as fh:
        json.dump(_loaded(), fh, indent=1)


if __name__ == "__main__":
    asyncio.run(main())
