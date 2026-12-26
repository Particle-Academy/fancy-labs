"""The consumer's injected Stripe client must cross a real loopback HTTP boundary."""
import importlib.util
import json
from pathlib import Path
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer

spec = importlib.util.spec_from_file_location("catalog_transport", Path(__file__).resolve().parents[2] / "lanes/catalog-python/stripe_http.py")
transport = importlib.util.module_from_spec(spec)
spec.loader.exec_module(transport)


class CatalogTransportTest(unittest.TestCase):
    def test_the_injected_protocol_sends_real_request_bytes_and_returns_the_reply(self):
        observed = []

        class Handler(BaseHTTPRequestHandler):
            def do_POST(self):
                observed.append((self.command, self.path, json.loads(self.rfile.read(int(self.headers["Content-Length"])))))
                body = json.dumps({"id": "prod_example"}).encode()
                self.send_response(200)
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *_):
                pass

        server = HTTPServer(("127.0.0.1", 0), Handler)
        thread = threading.Thread(target=server.serve_forever)
        thread.start()
        try:
            client = transport.StripeHttp(f"http://127.0.0.1:{server.server_address[1]}", timeout=2)
            self.assertEqual({"id": "prod_example"}, client.products.create({"name": "Example plan", "metadata": {"product_id": "local"}}))
            self.assertEqual([("POST", "/v1/products", {"name": "Example plan", "metadata": {"product_id": "local"}})], observed)
        finally:
            server.shutdown()
            server.server_close()
            thread.join()

    def test_non_loopback_and_credential_bearing_targets_are_refused_before_http(self):
        for url in ["https://api.stripe.com", "http://example.com", "http://user:password@127.0.0.1:1234", "http://127.0.0.1:1234/other"]:
            with self.subTest(url=url), self.assertRaises(ValueError):
                transport.StripeHttp(url, timeout=2)


if __name__ == "__main__":
    unittest.main()
