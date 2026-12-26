"""A consumer-owned Stripe protocol adapter; only its HTTP boundary is fake."""
import json
from types import SimpleNamespace
from urllib.error import HTTPError
from urllib.parse import quote, urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener


class _NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *_):
        raise RuntimeError("The local Stripe stand-in must not redirect")


class _Service:
    def __init__(self, parent, path):
        self.parent, self.path = parent, path

    def create(self, params, options=None):
        return self.parent.request("POST", self.path, params)

    def update(self, identifier, params=None, options=None):
        return self.parent.request("POST", self.path + "/" + quote(identifier, safe=""), params or {})

    def retrieve(self, identifier, params=None, options=None):
        return self.parent.request("GET", self.path + "/" + quote(identifier, safe=""), params or {})

    def list(self, params=None, options=None):
        return self.parent.request("GET", self.path, params or {})


class StripeHttp:
    def __init__(self, base_url, *, timeout, max_body_bytes=2 * 1024 * 1024):
        target = urlsplit(base_url)
        if (target.scheme != "http" or target.hostname != "127.0.0.1" or not target.port
                or target.username is not None or target.password is not None
                or target.path not in ("", "/") or target.query or target.fragment):
            raise ValueError("Stripe test requests require a plain owned loopback origin")
        if timeout <= 0 or max_body_bytes < 1:
            raise ValueError("Stripe transport bounds must be positive")
        self.base_url, self.timeout, self.max_body_bytes = base_url.rstrip("/"), timeout, max_body_bytes
        self.opener = build_opener(ProxyHandler({}), _NoRedirect())
        self.products = _Service(self, "/v1/products")
        self.prices = _Service(self, "/v1/prices")
        self.checkout = SimpleNamespace(sessions=_Service(self, "/v1/checkout/sessions"))

    def request(self, method, path, params):
        data = json.dumps(params, allow_nan=False).encode() if method == "POST" else None
        url = self.base_url + path + (("?" + urlencode(params)) if method == "GET" and params else "")
        request = Request(url, data=data, method=method, headers={"Content-Type": "application/json"})
        try:
            with self.opener.open(request, timeout=self.timeout) as response:
                body = response.read(self.max_body_bytes + 1)
        except HTTPError as error:
            raise RuntimeError(f"Local Stripe HTTP {error.code}") from None
        if len(body) > self.max_body_bytes:
            raise RuntimeError("Stripe response exceeded its configured byte bound")
        return json.loads(body)
