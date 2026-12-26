"""The HTTP half of the lab's Python hosts (lanes/cowork, lanes/passkeys).

Standard library only: a threaded loopback server that hands each request to one
function and sends back its status, JSON body and headers. Every request but
/lab/health runs in a measured window (behaviour_coverage.py), so a run proves
which package code its requests executed.

It prints {"listening": <port>} once it accepts connections. Closing stdin stops
it: requests in flight finish, then the measurement is written. A host that is
killed, or whose measurement is incomplete, writes none.
"""

import importlib.util
import json
import socketserver
import sys
import threading
import traceback
from dataclasses import dataclass, field
from http.server import BaseHTTPRequestHandler
from pathlib import Path
from urllib.parse import urlsplit

MAX_BODY = 2 * 1024 * 1024
#: Seconds a connection may stay silent, so an idle one cannot hold up a clean stop.
IDLE_TIMEOUT = 5


@dataclass
class Request:
    method: str
    path: str
    headers: object
    raw: bytes = b""
    #: Set-Cookie values to send with the answer.
    cookies: list = field(default_factory=list)
    target: str = ""
    peer: str = ""


class _Server(socketserver.ThreadingTCPServer):
    # Not http.server.HTTPServer, which looks up the machine's name when it binds.
    daemon_threads = False
    block_on_close = True
    request_queue_size = 64


def _coverage():
    path = Path(__file__).with_name("behaviour_coverage.py")
    spec = importlib.util.spec_from_file_location("flabs_measure", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module.BehaviourCoverage()


def serve(route, report, port=0, *, raw=False):
    """Serve `route(request) -> (status, body, headers)` until stdin closes, then write `report`."""
    coverage = _coverage()

    class Handler(BaseHTTPRequestHandler):
        timeout = IDLE_TIMEOUT

        def do_GET(self):
            request = Request(self.command, urlsplit(self.path).path, self.headers, target=self.path, peer=self.client_address[0])
            if request.path == "/lab/health":
                return self._send(200, b'{"ok":true}' if raw else {"ok": True}, [] if raw else {})
            length = self.headers.get("Content-Length", "0")
            if self.headers.get("Transfer-Encoding") or not (length.isascii() and length.isdigit()):
                return self._send(411, b"" if raw else {"reason": "lab.length-required"}, [] if raw else {})
            if int(length) > MAX_BODY:
                return self._send(413, b"" if raw else {"reason": "lab.body-too-large"}, [] if raw else {})
            request.raw = self.rfile.read(int(length))
            try:
                with coverage.request():
                    status, body, headers = route(request)
            except Exception:
                traceback.print_exc()
                status, body, headers = 500, b"" if raw else {"reason": "lab.host-error", "error": {"code": "server_error"}}, [] if raw else {}
            self._send(status, body, headers, request.cookies)

        do_POST = do_GET
        do_OPTIONS = do_GET

        def _send(self, status, body, headers, cookies=()):
            if raw:
                # The ASGI bridge owns no CORS or other response header. Keep
                # order/repeats and avoid send_response()'s Server/Date fields.
                self.send_response_only(status)
                for name, value in headers:
                    self.send_header(name.decode("latin1"), value.decode("latin1"))
                self.end_headers()
                self.wfile.write(body)
                return
            encoded = b"" if status == 204 else json.dumps(body, allow_nan=False).encode("ascii")
            self.send_response(status)
            for name, value in headers.items():
                self.send_header(name, value)
            for cookie in cookies:
                self.send_header("Set-Cookie", cookie)
            if status != 204:
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(encoded)))
            self.end_headers()
            self.wfile.write(encoded)

        def log_message(self, *args):
            pass

    coverage.start()
    server = _Server(("127.0.0.1", port), Handler)
    accepting = threading.Thread(target=server.serve_forever)
    accepting.start()
    print(json.dumps({"listening": server.server_address[1]}), flush=True)
    sys.stdin.buffer.read()
    server.shutdown()
    accepting.join()
    server.server_close()
    coverage.stop()
    Path(report).write_text(json.dumps(coverage.report(), indent=1), encoding="utf-8")
