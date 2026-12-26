"""Finite HTTP consumer app using the selected installed feature manager."""
import asyncio
from datetime import datetime, timezone
from http.client import HTTPConnection
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import json
from pathlib import Path
import socket
import sys
import threading


def main():
    job_file, result_file = map(Path, sys.argv[1:])
    job = json.loads(job_file.read_text(encoding="utf-8"))
    execution_file = result_file.with_name("features-python-execution.json")
    if result_file.exists() or execution_file.exists():
        raise RuntimeError("Existing features evidence is preserved")
    for key in ["http_timeout", "max_body_bytes", "max_requests"]:
        if type(job.get(key)) is not int or job[key] < 1:
            raise RuntimeError("Invalid features host bound: " + key)
    source = Path(__file__).resolve().parents[1] / "python/behaviour_coverage.py"
    spec = importlib.util.spec_from_file_location("flabs_features_measure", source)
    instrument = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(instrument)
    from fancy_features import BillingPeriod, FeatureAccessDeniedError, create_features, require_feature

    period = BillingPeriod(start=datetime(2030, 1, 1, tzinfo=timezone.utc), end=datetime(2030, 2, 1, tzinfo=timezone.utc))
    other_period = BillingPeriod(start=datetime(2030, 2, 1, tzinfo=timezone.utc), end=datetime(2030, 3, 1, tzinfo=timezone.utc))
    manager = create_features(features={"tokens": {"type": "resource", "limit": 5}, "enabled": {"enabled": True}, "unlimited": {"type": "resource"}})
    coverage = instrument.BehaviourCoverage(kind="judged-requests")
    result = {"schema": "flabs.features-python.v1", "calls": {}, "refusals": {}, "errors": []}
    request_count = [0]

    class Handler(BaseHTTPRequestHandler):
        timeout = job["http_timeout"]

        def do_POST(self):
            try:
                request_count[0] += 1
                length = int(self.headers.get("Content-Length", "0"))
                if length < 0 or length > job["max_body_bytes"] or request_count[0] > job["max_requests"]:
                    raise RuntimeError("Features HTTP fixture exceeded its configured bound")
                payload = json.loads(self.rfile.read(length))
                with coverage.request():
                    status, body = self.dispatch(payload)
            except FeatureAccessDeniedError as error:
                status, body = error.status, {"features": error.features, "error": type(error).__name__}
            except (TypeError, ValueError) as error:
                status, body = 422, {"error": type(error).__name__}
            except Exception as error:
                result["errors"].append(type(error).__name__ + ": " + str(error))
                status, body = 500, {"error": "local host failed"}
            raw = json.dumps(body, allow_nan=False).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(raw)))
            self.end_headers()
            self.wfile.write(raw)

        def dispatch(self, data):
            action = data["action"]
            user = data.get("user", "user-a")
            window = other_period if data.get("period") == "other" else period
            if action == "guard":
                require_feature(manager, data["keys"], user, period=window)
                return 200, {"allowed": True}
            if action == "callback":
                old = create_features(features={"old": {"enabled": lambda key, subject, context: True}})
                old.can_access("old", user)
                return 200, {"error": None}
            if action == "reset":
                manager.reset_period(user, window)
                return 200, {"used": manager.usage_for("tokens", user, window), "remaining": manager.remaining("tokens", user, period=window),
                             "other_used": manager.usage_for("tokens", "user-b", window), "other_period_used": manager.usage_for("tokens", user, other_period)}
            key = data.get("key", "tokens")
            consumed = manager.try_consume(key, user, data["amount"], period=window) if action == "consume" else False
            return 200, {"consumed": consumed, "used": manager.usage_for(key, user, window), "remaining": manager.remaining(key, user, period=window),
                         "entitled": manager.can_access(key, user, period=window), "can_consume": manager.can_consume(key, user, 1, period=window)}

        def log_message(self, *_):
            pass

    server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    coverage.start()
    thread = threading.Thread(target=server.serve_forever)
    thread.start()

    def call(label, payload):
        connection = HTTPConnection("127.0.0.1", server.server_address[1], timeout=job["http_timeout"])
        try:
            connection.request("POST", "/features", json.dumps(payload), {"Content-Type": "application/json"})
            response = connection.getresponse()
            raw = response.read(job["max_body_bytes"] + 1)
            if len(raw) > job["max_body_bytes"]:
                raise RuntimeError("Features response exceeded its configured bound")
            observed = {"status": response.status, "body": json.loads(raw)}
            result["calls"][label] = observed
            return observed
        finally:
            connection.close()

    async def async_control():
        model = create_features(features={"tokens": {"type": "resource", "limit": 2}})
        with coverage.request():
            return {"first": await model.atry_consume("tokens", "async-user", 1), "second": await model.atry_consume("tokens", "async-user", 1),
                    "third": await model.atry_consume("tokens", "async-user", 1), "remaining": await model.aremaining("tokens", "async-user"),
                    "used": await model.ausage_for("tokens", "async-user"), "entitled": await model.acan_access("tokens", "async-user")}

    try:
        for label, payload in [
            ("read", {"action": "read"}), ("consume", {"action": "consume", "amount": 3}),
            ("at-limit", {"action": "consume", "amount": 2}), ("exhausted", {"action": "consume", "amount": 1}),
            ("other-user", {"action": "consume", "user": "user-b", "amount": 1}),
            ("other-period", {"action": "consume", "period": "other", "amount": 2}), ("reset", {"action": "reset"}),
            ("unlimited", {"action": "consume", "key": "unlimited", "amount": 100}),
            ("guard-denied", {"action": "guard", "keys": ["missing"]}), ("guard-or", {"action": "guard", "keys": ["missing", "enabled"]}),
        ]:
            call(label, payload)
        for label, value in [("float", 1.5), ("bool", True), ("negative", -1)]:
            result["refusals"][label] = call("refuse-" + label, {"action": "consume", "amount": value})["body"].get("error")
        result["refusals"]["callback"] = call("refuse-callback", {"action": "callback"})["body"].get("error")
        call("after-refusals", {"action": "read"})
        result["async"] = asyncio.run(async_control())
    except Exception as error:
        result["errors"].append(type(error).__name__ + ": " + str(error))
    finally:
        server.shutdown()
        server.server_close()
        thread.join()
        coverage.stop()
    with socket.socket() as probe:
        probe.settimeout(job["http_timeout"])
        result["host_stopped"] = probe.connect_ex(("127.0.0.1", server.server_address[1])) != 0
    with execution_file.open("x", encoding="utf-8") as output:
        json.dump(coverage.report(), output, indent=2)
    with result_file.open("x", encoding="utf-8") as output:
        json.dump(result, output, indent=2)
    return 1 if result["errors"] else 0


if __name__ == "__main__":
    sys.exit(main())
