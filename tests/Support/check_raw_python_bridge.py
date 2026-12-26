"""Finite stdlib-only check: repeated headers and OPTIONS survive the bridge."""
import http.client
import json
from pathlib import Path
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix="heuristics-bridge-") as tmp:
    report = str(Path(tmp) / "coverage.json")
    code = """import importlib.util,json,sys
spec=importlib.util.spec_from_file_location('bridge',sys.argv[1]); m=importlib.util.module_from_spec(spec);sys.modules['bridge']=m;spec.loader.exec_module(m)
def route(r):
    body=json.dumps({'method':r.method,'headers':list(r.headers.raw_items()),'body':r.raw.decode('ascii')}).encode('ascii')
    return 207,body,[(b'x-repeat',b'first'),(b'x-repeat',b'second')]
m.serve(route,sys.argv[2],raw=True)
"""
    process = subprocess.Popen([sys.executable, "-I", "-S", "-B", "-c", code,
        str(ROOT / "lanes/python/json_host.py"), report], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    try:
        line = process.stdout.readline()
        assert line, process.stderr.read().decode()
        port = json.loads(line)["listening"]
        for method in ["POST", "OPTIONS"]:
            client = http.client.HTTPConnection("127.0.0.1", port, timeout=10)
            try:
                client.putrequest(method, "/heuristics/collect?unchanged=1")
                client.putheader("Cookie", "first=1")
                client.putheader("Cookie", "second=2")
                client.putheader("Origin", "http://origin.test")
                client.putheader("Content-Length", "2")
                client.endheaders(b"{}")
                response = client.getresponse()
                assert response.status == 207
                assert response.getheaders() == [("x-repeat", "first"), ("x-repeat", "second")], response.getheaders()
                body = json.loads(response.read())
                assert body["method"] == method and body["body"] == "{}"
                assert [value for name, value in body["headers"] if name == "Cookie"] == ["first=1", "second=2"]
                assert [value for name, value in body["headers"] if name == "Origin"] == ["http://origin.test"]
            finally:
                client.close()
        process.stdin.close()
        process.wait(timeout=15)
        assert process.returncode == 0, process.stderr.read().decode()
        assert json.loads(Path(report).read_text())["measurement"]["complete"] is True
    finally:
        if process.poll() is None:
            process.kill()
            process.wait(timeout=10)
print("raw bridge: request/response repeats preserved; OPTIONS routed; no response headers added")
