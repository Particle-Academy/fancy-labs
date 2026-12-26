"""A finite loopback FastAPI fixture; stdlib transport follows http-guard's host.

The selected virtualenv supplies the package. Request-time behaviour evidence
uses the shared lab instrument. No expected response is substituted here.
"""
import asyncio
import importlib.util
import json
from pathlib import Path
import sys
from urllib.parse import unquote

from fastapi import FastAPI, Request
from starlette.responses import JSONResponse, RedirectResponse, Response
import fancy_inertia_server as package
from fancy_inertia_server import InertiaConfig, InertiaMiddleware, inertia
from fancy_inertia_server.vite import root_template

JOB = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))
STATE = {"version": "build-one", "counter": 0, "requests": []}
app = FastAPI()
app.add_middleware(InertiaMiddleware, config=InertiaConfig(
    version=lambda: STATE["version"],
    root_template=root_template(assets=lambda: '<script type="module" src="/assets/app.js"></script>', title="Protocol <&> fixture"),
))


@app.get("/")
async def home(request: Request):
    return inertia(request).render("Home", {"title": "Start", "unsafe": '</script><script data-lab-page>globalThis.__page_injected=1</script>&\'"'})


@app.get("/users")
async def users(request: Request):
    STATE["counter"] += 1
    return inertia(request).render("Users", {"title": "Users", "counter": STATE["counter"], "omitted": "not requested"})


@app.get("/form")
async def form(request: Request):
    return inertia(request).render("Form", {"title": "Form"})


@app.post("/form")
async def submit(request: Request):
    await request.body()
    return inertia(request).back({"name": ["Name required", "Second message"], "address.city": ["City required"]}, component="Form", props={"title": "Form"})


@app.api_route("/mutate/{name}", methods=["PUT", "DELETE"])
async def mutate(name: str):
    return RedirectResponse("/users", status_code=302)


@app.get("/back")
async def back(request: Request):
    return inertia(request).back(fallback="/fallback")


@app.get("/location")
async def location(request: Request):
    try:
        return inertia(request).location(request.query_params["target"])
    except ValueError:
        return JSONResponse({"refused": True}, status_code=422)


@app.get("/assets/app.js")
async def script():
    return Response(Path(JOB["client"]).read_bytes(), media_type="text/javascript")


@app.get("/favicon.ico")
async def favicon():
    return Response(status_code=204)


@app.get("/__lab/state")
async def state():
    return STATE


@app.post("/__lab/version")
async def version():
    STATE["version"] = "build-two"
    return {"version": STATE["version"]}


async def handle(reader, writer, stop, coverage):
    """A bounded request/response transport, derived from the existing host."""
    timeout = JOB["request_timeout"]
    try:
        head = await asyncio.wait_for(reader.readuntil(b"\r\n\r\n"), timeout)
        lines = head[:-4].decode("latin-1").split("\r\n")
        method, target, _ = lines[0].split(" ", 2)
        headers = []
        for line in lines[1:]:
            key, sep, value = line.partition(":")
            if not sep:
                raise ValueError("header")
            headers.append((key.strip().lower().encode("latin-1"), value.strip().encode("latin-1")))
        found = {k.decode("latin-1"): v.decode("latin-1") for k, v in headers}
        path, _, query = target.partition("?")
        length = found.get("content-length", "0")
        if "transfer-encoding" in found or not length.isdigit() or len(length) > 9 or int(length) > JOB["max_body_bytes"]:
            raise ValueError("body")
        body = await asyncio.wait_for(reader.readexactly(int(length)), timeout)
        if method == "POST" and path == "/__lab/stop":
            writer.write(b"HTTP/1.1 204 No Content\r\ncontent-length: 0\r\nconnection: close\r\n\r\n")
            await writer.drain()
            stop.set()
            return
        scope = {"type": "http", "asgi": {"version": "3.0"}, "http_version": "1.1", "scheme": "http",
            "method": method, "path": unquote(path), "raw_path": path.encode("ascii"), "query_string": query.encode("ascii"),
            "root_path": "", "headers": headers, "client": writer.get_extra_info("peername"), "server": writer.get_extra_info("sockname")}
        STATE["requests"].append({"method": method, "path": path, "inertia": found.get("x-inertia"), "version": found.get("x-inertia-version")})
        finished = asyncio.Event()
        sent = False
        output = {"status": None, "headers": [], "body": []}

        async def receive():
            nonlocal sent
            if not sent:
                sent = True
                return {"type": "http.request", "body": body, "more_body": False}
            await finished.wait()
            return {"type": "http.disconnect"}

        async def send(message):
            if message["type"] == "http.response.start":
                output["status"] = message["status"]
                output["headers"] = message.get("headers", [])
            elif message["type"] == "http.response.body":
                output["body"].append(message.get("body", b""))
                if not message.get("more_body", False):
                    finished.set()

        with coverage.request():
            await asyncio.wait_for(app(scope, receive, send), timeout)
        if output["status"] is None or not finished.is_set():
            raise RuntimeError("incomplete response")
        answer = b"".join(output["body"])
        wire = [f"HTTP/1.1 {output['status']} X\r\n".encode("ascii")]
        wire += [k + b": " + v + b"\r\n" for k, v in output["headers"] if k.lower() not in (b"content-length", b"connection")]
        wire += [f"content-length: {len(answer)}\r\nconnection: close\r\n\r\n".encode("ascii"), answer]
        writer.write(b"".join(wire))
        await writer.drain()
    except Exception as error:
        with Path(JOB["errors"]).open("a", encoding="utf-8") as out:
            out.write(type(error).__name__ + "\n")
        try:
            writer.write(b"HTTP/1.1 599 X\r\ncontent-length: 0\r\nconnection: close\r\n\r\n")
            await writer.drain()
        except (ConnectionError, OSError):
            pass
    finally:
        writer.close()
        try:
            await writer.wait_closed()
        except (ConnectionError, OSError):
            pass


async def main():
    spec = importlib.util.spec_from_file_location("lab_behaviour", Path(__file__).resolve().parents[1] / "python/behaviour_coverage.py")
    instrument = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(instrument)
    coverage = instrument.BehaviourCoverage()
    coverage.start()
    stop = asyncio.Event()
    pending = set()

    async def connection(reader, writer):
        task = asyncio.current_task()
        pending.add(task)
        try:
            await handle(reader, writer, stop, coverage)
        finally:
            pending.remove(task)

    server = await asyncio.start_server(connection, "127.0.0.1", 0, limit=JOB["max_header_bytes"])
    print(json.dumps({"listening": server.sockets[0].getsockname()[1]}), flush=True)
    async with server:
        await stop.wait()
    server.close()
    await server.wait_closed()
    if pending:
        await asyncio.wait_for(asyncio.gather(*list(pending)), JOB["shutdown_timeout"])
    coverage.stop()
    Path(JOB["loaded"]).write_text(json.dumps(coverage.report(), indent=2), encoding="utf-8")
    Path(JOB["state"]).write_text(json.dumps({**STATE, "package_version": package.__version__}, indent=2), encoding="utf-8")


if __name__ == "__main__":
    asyncio.run(main())
