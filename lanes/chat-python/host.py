"""Finite consumer app using the selected installed fancy-chat.

A scripted agent stands in for a model, a person's browser is a plain HTTP
client on loopback, and the threads are kept in one SQLite file. The app is
closed half way and a new one opened on that file.

It records what was answered and what was streamed, and judges none of it:
the expectations are in App/Lab/ChatPython/ChatChecks.php.
"""
import asyncio
import contextlib
import importlib.util
import json
from pathlib import Path
import socket
import sqlite3
import sys
from urllib.parse import unquote

START = 1893456000000  # 2030-01-01T00:00:00Z
EXPIRES = "2030-01-01T00:01:00.000Z"
OPTIONS = [{"id": "yes", "kind": "allow-once", "label": "Send"}, {"id": "no", "kind": "reject-once", "label": "Do not send"}]
PARK = {"type": "turn.transition", "data": {"action": "park"}}


def text(words, part="p"):
    return {"id": part, "kind": "text", "format": "plain", "text": words}


class Agent:
    """What each thread's agent does is fixed by the thread's name. No model, no network."""

    def __init__(self, patience):
        self.turns = []
        self.cancels = []
        self.patience, self.gone_on = patience, False
        self.seen = asyncio.Event()  # The person has read the first words.
        self.stopped = {"stop": asyncio.Event(), "stop-late": asyncio.Event()}

    async def start(self, turn):
        thread, said = turn.thread_id, f"a_{len(self.turns) + 1}_{turn.turn_id}"
        self.turns.append({"thread": thread, "kind": turn.kind, "asked": "".join(p.get("text", "") for p in turn.parts or []),
                           "decision": (turn.approval or {}).get("state")})

        def says(words=None):
            return {"type": "message.created", "data": {"message": {"id": said, "role": "assistant", "parts": [] if words is None else [text(words)]}}}

        def delta(words):
            return {"type": "part.delta", "data": {"messageId": said, "partId": "p", "text": words}}

        if turn.kind == "resume":
            yield says("Carried on.")
        elif turn.parts[0]["text"] == "And now?":
            yield says("Still here.")
        elif thread == "talk":
            yield says()
            yield {"type": "part.started", "data": {"messageId": said, "part": text("Two ")}}
            yield delta("files ")
            # Held here until the person has read this much: only a stream that arrives as it is written does that.
            with contextlib.suppress(TimeoutError):
                await asyncio.wait_for(self.seen.wait(), self.patience)
            self.gone_on = True
            yield delta("changed.")
            yield {"type": "part.completed", "data": {"messageId": said, "partId": "p"}}
        elif thread.startswith("stop"):
            yield says("Working")
            await self.stopped[thread].wait()
            if thread == "stop":
                return
            yield {"type": "message.created", "data": {"message": {"id": said + "_late", "role": "assistant", "parts": [text("Too late.")]}}}
        else:
            yield {"type": "approval.requested", "data": {"approval": {"approvalId": "ap_" + thread, "title": "Send the letter?", "options": OPTIONS,
                   "stagedWrite": "letter", "proposal": {"to": "ann"}, **({"expiresAt": EXPIRES} if thread == "expired" else {})}}}
            yield PARK

    async def cancel(self, thread_id, turn_id, mode, confirm_wait_ms):
        self.cancels.append([thread_id, mode])
        self.stopped[thread_id].set()
        # One agent stops when it is told to. The other cannot say, and goes on talking.
        return "ok" if thread_id == "stop" else "uncertain"

    def capabilities(self):
        return {"steering": False, "cancel": True, "approvals": True}


class Letters:
    """The change a person approves."""

    def __init__(self):
        self.sent = []

    def preview(self, proposal):
        return [text("To " + proposal["to"])]

    def apply(self, approval, decision, edited):
        self.sent.append([approval["approvalId"], decision])
        return {"ok": True}


async def serve(app, reader, writer, limit):
    """One HTTP/1.1 request handed to an ASGI application: what any ASGI server does, no more."""
    try:
        head = (await reader.readuntil(b"\r\n\r\n")).decode("latin-1").split("\r\n")
        method, target, _ = head[0].split(" ")
        path, _, query = target.partition("?")
        headers = [(name.strip().lower().encode(), value.strip().encode("latin-1")) for name, _, value in (line.partition(":") for line in head[1:] if line)]
        length = int(dict(headers).get(b"content-length", b"0"))
        if not 0 <= length <= limit:
            raise RuntimeError("The chat fixture request exceeded its configured bound")
        unread = [await reader.readexactly(length)]

        async def receive():
            if unread:
                return {"type": "http.request", "body": unread.pop(), "more_body": False}
            await reader.read()  # Ends when the client hangs up.
            return {"type": "http.disconnect"}

        async def send(message):
            if message["type"] == "http.response.start":
                writer.write(f"HTTP/1.1 {message['status']} X\r\n".encode())
                for name, value in [*message["headers"], (b"connection", b"close")]:
                    writer.write(name + b": " + value + b"\r\n")
                writer.write(b"\r\n")
            else:
                writer.write(message.get("body", b""))
            await writer.drain()

        await app({"type": "http", "method": method, "path": unquote(path), "raw_path": path.encode(), "query_string": query.encode(),
                   "headers": headers, "root_path": ""}, receive, send)
    except (ConnectionError, asyncio.IncompleteReadError):
        pass
    finally:
        writer.close()


class Host:
    """The consumer's app on a loopback port, and the person's side of it."""

    def __init__(self, job, database, agent, letters):
        from fancy_chat import Chat, ChatApp, SqliteStore

        self.job, self.now, self.errors = job, START, []
        self.chat = Chat(actor=self.who, access=lambda request, thread, ability: thread != "private", backend=agent, store=SqliteStore(database),
                         staged_writes={"letter": letters}, clock=lambda: self.now, on_error=lambda e: self.errors.append(type(e).__name__ + ": " + str(e)))
        self.app = ChatApp(self.chat)
        self.open = set()

    @staticmethod
    def who(request):
        name = request.headers.get("x-lab-user")
        return {"kind": "human", "id": name} if name else None

    async def __aenter__(self):
        def accept(reader, writer):
            task = asyncio.ensure_future(serve(self.app, reader, writer, self.job["max_body_bytes"]))
            self.open.add(task)
            task.add_done_callback(self.open.discard)

        self.server = await asyncio.start_server(accept, "127.0.0.1", 0)
        self.port = self.server.sockets[0].getsockname()[1]
        return self

    async def __aexit__(self, *_):
        self.server.close()
        for task in list(self.open):
            task.cancel()
        await asyncio.gather(*self.open, return_exceptions=True)
        await self.chat.aclose()

    async def request(self, method, path, body=None, user="ann"):
        raw = b"" if body is None else json.dumps(body).encode()
        reader, writer = await asyncio.open_connection("127.0.0.1", self.port)
        who = f"x-lab-user: {user}\r\n" if user else ""
        writer.write(f"{method} /fancy-chat{path} HTTP/1.1\r\nhost: 127.0.0.1\r\n{who}content-type: application/json\r\ncontent-length: {len(raw)}\r\n\r\n".encode() + raw)
        await writer.drain()
        head = (await reader.readuntil(b"\r\n\r\n")).decode("latin-1")
        return int(head.split(" ")[1]), reader, writer

    async def call(self, method, path, body=None, user="ann"):
        async with asyncio.timeout(self.job["http_timeout"]):
            status, reader, writer = await self.request(method, path, body, user)
            try:
                raw = await reader.read(-1)
                if len(raw) > self.job["max_body_bytes"]:
                    raise RuntimeError("The chat response exceeded its configured bound")
                return {"status": status, "body": json.loads(raw)}
            finally:
                writer.close()

    async def idle(self):
        async with asyncio.timeout(self.job["http_timeout"]):
            await self.chat.idle()

    def say(self, thread, words):
        return self.call("POST", f"/threads/{thread}/messages", {"parts": [text(words)]})

    async def look(self, thread):
        return (await self.call("GET", f"/threads/{thread}/snapshot"))["body"]["snapshot"]

    async def listen(self, thread, on_event):
        """Server-sent events, one at a time, until the turn is settled."""
        events = []
        async with asyncio.timeout(self.job["http_timeout"]):
            _, reader, writer = await self.request("GET", f"/threads/{thread}/events?after=0")
            try:
                while line := await reader.readline():
                    if line.startswith(b"data: "):
                        event = json.loads(line[6:])
                        events.append(event)
                        on_event(events)
                        if event["type"] == "turn.settled":
                            return events
            finally:
                writer.close()
        raise RuntimeError("The event stream ended before the turn did")


def heard(events):
    return "".join(e["data"]["text"] for e in events if e["type"] == "part.delta")


async def scenario(job, database, result):
    agent, letters = Agent(job["http_timeout"] / 2), Letters()
    kept = result["reload"] = {}
    threads = ["talk", "granted", "refused", "expired", "stop", "stop-late"]
    async with Host(job, database, agent, letters) as host:
        calls = result["calls"]
        calls["nobody"] = await host.call("GET", "/threads/talk/snapshot", user=None)
        calls["not-allowed"] = await host.call("GET", "/threads/private/snapshot")

        def read(events):
            if heard(events) == "files " and not agent.gone_on:
                result["heard_while_running"] = heard(events)
                agent.seen.set()

        listener = asyncio.create_task(host.listen("talk", read))
        calls["talk"] = await host.say("talk", "What changed?")
        result["stream"] = await listener

        for thread in ("granted", "refused", "expired"):
            calls[thread] = await host.say(thread, "Write to Ann.")
            await host.idle()
            result["waiting"][thread] = {"thread": await host.look(thread), "sent": len(letters.sent)}
        calls["grant"] = await host.call("POST", "/approvals/ap_granted/decision", {"optionId": "yes"})
        calls["grant-again"] = await host.call("POST", "/approvals/ap_granted/decision", {"optionId": "yes"})
        calls["refuse"] = await host.call("POST", "/approvals/ap_refused/decision", {"optionId": "no"})
        host.now = START + 60001
        calls["too-late"] = await host.call("POST", "/approvals/ap_expired/decision", {"optionId": "yes"})
        await host.idle()

        for thread in ("stop", "stop-late"):
            calls[thread] = await host.say(thread, "Take your time.")
            async with asyncio.timeout(job["http_timeout"]):
                while len((await host.look(thread))["messages"]) < 2:
                    await asyncio.sleep(0.01)
            calls["cancel-" + thread] = await host.call("POST", f"/threads/{thread}/cancel", {"mode": "stop"})
        await host.idle()

        kept["before"] = {thread: await host.look(thread) for thread in threads}
        result["host_errors"] = host.errors
    result["first_port"] = host.port

    # Read by nobody but SQLite: the file holds the threads, not the process.
    with sqlite3.connect(database) as stored:
        tables = {name for [name] in stored.execute("SELECT name FROM sqlite_master")}
        rows = stored.execute("SELECT thread_id, COUNT(*) FROM fancy_chat_events GROUP BY thread_id") if "fancy_chat_events" in tables else []
        kept["stored_events"] = dict(rows)
    stored.close()

    async with Host(job, database, agent, letters) as host:
        host.now = START + 120000
        kept["after"] = {thread: await host.look(thread) for thread in threads}
        calls["again"] = await host.say("granted", "And now?")
        await host.idle()
        kept["continued"] = await host.look("granted")
        result["host_errors"] += host.errors
    result["ports"] = [result.pop("first_port"), host.port]
    result["turns"], result["cancels"], result["sent"] = agent.turns, agent.cancels, letters.sent


def main():
    job_file, result_file = map(Path, sys.argv[1:])
    job = json.loads(job_file.read_text(encoding="utf-8"))
    execution_file = result_file.with_name("chat-python-execution.json")
    database = result_file.with_name("chat-python.sqlite")
    if any(path.exists() for path in (result_file, execution_file, database)):
        raise RuntimeError("Existing chat evidence is preserved")
    for key in ["http_timeout", "max_body_bytes"]:
        if type(job.get(key)) is not int or job[key] < 1:
            raise RuntimeError("Invalid chat host bound: " + key)
    source = Path(__file__).resolve().parents[1] / "python/behaviour_coverage.py"
    spec = importlib.util.spec_from_file_location("flabs_chat_measure", source)
    instrument = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(instrument)
    import fancy_chat  # noqa: F401  Imported before the measurement, so importing earns nothing.

    coverage = instrument.BehaviourCoverage(kind="judged-steps")
    result = {"schema": "flabs.chat-python.v1", "calls": {}, "waiting": {}, "errors": []}
    coverage.start()
    try:
        with coverage.request():
            asyncio.run(scenario(job, str(database), result))
    except Exception as error:
        result["errors"].append(type(error).__name__ + ": " + str(error))
    finally:
        coverage.stop()
    result["host_stopped"] = True
    for port in result.pop("ports", []):
        with socket.socket() as probe:
            probe.settimeout(job["http_timeout"])
            result["host_stopped"] &= probe.connect_ex(("127.0.0.1", port)) != 0
    with execution_file.open("x", encoding="utf-8") as output:
        json.dump(coverage.report(), output, indent=2)
    with result_file.open("x", encoding="utf-8") as output:
        json.dump(result, output, indent=2)
    return 1 if result["errors"] else 0


if __name__ == "__main__":
    sys.exit(main())
