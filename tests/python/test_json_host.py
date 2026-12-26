"""lanes/python/json_host.py, over a real loopback socket. Standard library only.

This file serves when started with a report path, and tests that server otherwise.
"""

import http.client
import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

HOST = Path(__file__).parents[2] / "lanes" / "python" / "json_host.py"


def serve(report):
    spec = importlib.util.spec_from_file_location("flabs_json_host", HOST)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)

    def route(request):
        if request.path == "/boom":
            raise ValueError("a private detail")
        if request.path == "/empty":
            return 204, {}, {}
        request.cookies += ["a=1", "b=2"]
        return 200, {"method": request.method, "body": request.raw.decode("utf-8")}, {"Cache-Control": "no-store"}

    module.serve(route, report)


class JsonHost(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        # An environment of its own, as every lab host has. The measurement refuses a
        # system Python whose packages came from apt, because they have no RECORD.
        folder = tempfile.TemporaryDirectory()
        cls.addClassCleanup(folder.cleanup)
        subprocess.run([sys.executable, "-I", "-m", "venv", "--without-pip", folder.name], check=True, timeout=50)
        cls.python = Path(folder.name, "Scripts/python.exe" if os.name == "nt" else "bin/python")

    def setUp(self):
        self.folder = tempfile.TemporaryDirectory()
        self.addCleanup(self.folder.cleanup)
        self.report = Path(self.folder.name) / "report.json"
        self.host = subprocess.Popen(
            [str(self.python), "-I", "-B", __file__, str(self.report)],
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
        )
        self.addCleanup(self.stop)
        line = self.host.stdout.readline()
        if not line:
            _, errors = self.host.communicate(timeout=30)
            self.fail(f"the host exited {self.host.returncode} before it listened:\n{errors.decode(errors='replace')}")
        self.port = json.loads(line)["listening"]

    def stop(self):
        if self.host.poll() is None:
            self.host.kill()
        self.host.wait(timeout=30)
        for pipe in (self.host.stdin, self.host.stdout, self.host.stderr):
            pipe.close()

    def call(self, method, path, body=None, headers=None):
        connection = http.client.HTTPConnection("127.0.0.1", self.port, timeout=20)
        try:
            connection.request(method, path, body, headers or {})
            answer = connection.getresponse()
            return answer.status, answer.read(), answer.headers
        finally:
            connection.close()

    def finish(self):
        self.host.stdin.close()
        self.assertEqual(self.host.wait(timeout=30), 0)
        return json.loads(self.report.read_text(encoding="utf-8"))

    def test_it_answers_and_measures_every_request_but_health(self):
        self.assertEqual(self.call("GET", "/lab/health")[0], 200)
        status, raw, headers = self.call("POST", "/x", "h\u00e9".encode())
        self.assertEqual((status, json.loads(raw)), (200, {"method": "POST", "body": "h\u00e9"}))
        self.assertEqual(headers.get_all("Set-Cookie"), ["a=1", "b=2"])
        self.assertEqual(headers["Cache-Control"], "no-store")
        self.assertEqual(self.call("GET", "/empty")[:2], (204, b""))
        measured = self.finish()["measurement"]
        self.assertEqual((measured["complete"], measured["requests"]), (True, 2))

    def test_a_failing_route_is_a_500_that_says_nothing_private(self):
        status, raw, _ = self.call("GET", "/boom")
        self.assertEqual(status, 500)
        self.assertNotIn(b"private", raw)
        self.assertEqual(self.finish()["measurement"]["requests"], 1)

    def test_a_body_it_cannot_bound_is_refused_unread(self):
        self.assertEqual(self.call("POST", "/x", headers={"Content-Length": str(3 * 1024 * 1024)})[0], 413)
        self.assertEqual(self.call("POST", "/x", headers={"Content-Length": "-1"})[0], 411)

    def test_a_killed_host_leaves_no_report(self):
        self.call("GET", "/x")
        self.host.kill()
        self.host.wait(timeout=30)
        self.assertFalse(self.report.exists())


if __name__ == "__main__":
    serve(sys.argv[1]) if len(sys.argv) == 2 else unittest.main()
