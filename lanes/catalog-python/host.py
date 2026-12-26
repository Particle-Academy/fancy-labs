"""Finite consumer of the installed catalog; the Stripe stand-in is reached over HTTP."""
import importlib.util
import json
from pathlib import Path
import socket
import sys
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit


def load(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def consume(client, phase):
    from fancy_catalog import create_catalog, currency_exponent, format_minor_units, to_minor_units

    capture = {"money": {"usd": to_minor_units("19.99", 2), "jpy": to_minor_units("1000", currency_exponent("JPY")),
                         "kwd": to_minor_units("1.005", currency_exponent("KWD")), "negative": format_minor_units(-7, 2)}}
    for key, value in [("float_error", 19.99), ("precision_error", "0.005")]:
        try:
            to_minor_units(value, 2)
            capture["money"][key] = None
        except (TypeError, ValueError) as error:
            capture["money"][key] = type(error).__name__
    catalog = create_catalog(stripe=client)
    product = catalog.create_product("Example plan", id="local-product")
    price = catalog.create_price(product.id, id="local-price", currency="USD", amount="19.99", recurring_interval="month", lookup_key="example-monthly")
    phase[0] = "initial"
    product = catalog.sync_product_and_prices(product)
    capture["product"] = {"external_id": product.external_id, "synced": product.last_synced_at is not None}
    capture["price"] = {"initial": price.external_id}
    phase[0] = "reprice"
    price.unit_amount = 2999
    catalog.sync_price(price)
    capture["price"]["replacement"] = price.external_id
    phase[0] = "metadata"
    price.metadata = {"note": "edited"}
    catalog.sync_price(price)
    capture["price"]["after_metadata"] = price.external_id
    phase[0] = "subscription"
    subscription_url = catalog.subscription_checkout_url(price, customer="cus_example", success_url="https://shop.example.com/success", cancel_url="https://shop.example.com/cancel")
    phase[0] = "one-time-setup"
    single = catalog.create_price(product.id, id="local-one-time", currency="USD", amount="9.99", type="one_time")
    catalog.sync_price(single)
    phase[0] = "one-time"
    one_time_url = catalog.one_time_checkout_url(single, quantity=2, success_url="https://shop.example.com/success", cancel_url="https://shop.example.com/cancel")
    capture["checkout"] = {"subscription_url": subscription_url, "one_time_url": one_time_url}
    phase[0] = "tiered"
    tiered = catalog.create_price(product.id, id="local-tiered", currency="USD", type="one_time", billing_scheme="tiered", tiers_mode="graduated", tiers=[{"up_to": "inf", "unit_amount": 80}])
    catalog.sync_price(tiered)
    capture["tiered"] = {"unit_amount": tiered.unit_amount}
    phase[0] = "refusals"
    unsynced = catalog.create_price(product.id, currency="USD", amount="1.00")
    capture["refusals"] = {}
    for name, item in [("unsynced", unsynced), ("wrong_checkout_type", single)]:
        try:
            catalog.subscription_checkout_url(item, success_url="https://shop.example.com/success", cancel_url="https://shop.example.com/cancel")
            capture["refusals"][name] = None
        except ValueError as error:
            capture["refusals"][name] = type(error).__name__
    return capture


def main():
    job_file, result_file = map(Path, sys.argv[1:])
    job = json.loads(job_file.read_text(encoding="utf-8"))
    measurement_file = result_file.with_name("catalog-python-execution.json")
    if result_file.exists() or measurement_file.exists():
        raise RuntimeError("Existing catalog evidence is preserved")
    for key in ["http_timeout", "max_body_bytes", "max_requests"]:
        if not isinstance(job.get(key), int) or job[key] < 1:
            raise RuntimeError("Invalid catalog host bound: " + key)
    transport = load("flabs_catalog_http", Path(__file__).with_name("stripe_http.py"))
    instrument = load("flabs_catalog_measure", Path(__file__).resolve().parents[1] / "python/behaviour_coverage.py")
    coverage = instrument.BehaviourCoverage(kind="judged-steps")
    requests, products, prices, phase = {}, {}, {}, ["setup"]
    counters = {"product": 0, "price": 0, "session": 0}
    result = {"schema": "flabs.catalog-python.v1", "errors": []}

    class Handler(BaseHTTPRequestHandler):
        timeout = job["http_timeout"]

        def route(self):
            path = urlsplit(self.path).path
            length = int(self.headers.get("Content-Length", "0"))
            if length > job["max_body_bytes"] or sum(map(len, requests.values())) >= job["max_requests"]:
                raise RuntimeError("Stripe fixture exceeded its configured request bound")
            body = json.loads(self.rfile.read(length)) if length else {}
            requests.setdefault(phase[0], []).append({"method": self.command, "path": path, "body": body})
            if path == "/v1/products" and self.command == "POST":
                counters["product"] += 1
                identifier = "prod_" + str(counters["product"])
                products[identifier] = {**body, "id": identifier}
                return products[identifier]
            if path == "/v1/products" and self.command == "GET":
                return {"data": list(products.values())}
            if path.startswith("/v1/products/") and self.command == "POST":
                row = products[path.rsplit("/", 1)[1]]
                row.update(body)
                return row
            if path == "/v1/prices" and self.command == "POST":
                counters["price"] += 1
                identifier = "price_" + str(counters["price"])
                prices[identifier] = {**body, "id": identifier}
                return prices[identifier]
            if path.startswith("/v1/prices/"):
                row = prices[path.rsplit("/", 1)[1]]
                if self.command == "POST":
                    row.update(body)
                return row
            if path == "/v1/checkout/sessions" and self.command == "POST":
                counters["session"] += 1
                return {"id": "session_" + str(counters["session"]), "url": "https://checkout.example.com/session_" + str(counters["session"])}
            raise RuntimeError("Unexpected Stripe HTTP request")

        def do_GET(self):
            try:
                body = json.dumps(self.route(), allow_nan=False).encode()
                self.send_response(200)
            except Exception as error:
                result["errors"].append(str(error))
                body = b'{"error":"local fixture refused"}'
                self.send_response(500)
            self.send_header("Content-Length", str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        do_POST = do_GET

        def log_message(self, *_):
            pass

    server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    thread = threading.Thread(target=server.serve_forever)
    thread.start()
    coverage.start()
    try:
        client = transport.StripeHttp(f"http://127.0.0.1:{server.server_address[1]}", timeout=job["http_timeout"], max_body_bytes=job["max_body_bytes"])
        with coverage.request():
            result.update(consume(client, phase))
    except Exception as error:
        result["errors"].append(type(error).__name__ + ": " + str(error))
    finally:
        server.shutdown()
        server.server_close()
        thread.join()
        coverage.stop()
    with socket.socket() as probe:
        probe.settimeout(job["http_timeout"])
        result["stripe_stopped"] = probe.connect_ex(("127.0.0.1", server.server_address[1])) != 0
    result["requests"] = requests
    with measurement_file.open("x", encoding="utf-8") as output:
        json.dump(coverage.report(), output, indent=2)
    with result_file.open("x", encoding="utf-8") as output:
        json.dump(result, output, indent=2)
    return 1 if result["errors"] else 0


if __name__ == "__main__":
    sys.exit(main())
