"""The `passkeys` benchmark's PYTHON host (passkeys-python-v1): fancy-passkeys the way
its guide tells a consumer to use it, on the standard library's HTTP server
(lanes/python/json_host.py) and the package's SQLite stores.

    PK_RP_ID=lab.localhost PK_ORIGINS=http://lab.localhost:5001 PK_DB=host.sqlite
    PK_PYTHON_REPORT=loaded.json python -I -B python-host.py

Prints {"listening": <port>} once it accepts connections, or {"refused": "<message>"}
and exits 3 when the package refuses the configuration (an IP-literal RP ID, say).

The application half, which the package leaves to its consumer:
    GET  /lab/session               sign the account holder in (an enrolment needs a signed-in user)
    GET  /lab/logout                sign out
    GET  /lab/me                    who is signed in
    GET  /lab/passkeys              the signed-in user's passkeys
    POST /lab/passkeys/{id}/revoke  delete one of them
    POST /passkeys/*                the package's four browser routes

Two cookies. `lab_sid` is the sign-in and is new at every sign-in. `lab_browser` names
the browser, before and after sign-in, and is the package's `session`: a used sign-in
sent again from the same browser is then refused because it was used, and for no other
reason.
"""

import importlib.util
import json
import os
import re
import secrets
import sys
import threading
import time
from http.cookies import CookieError, SimpleCookie
from pathlib import Path
from urllib.parse import unquote

from fancy_passkeys import (
    ConfigurationError,
    PasskeyHandlers,
    PasskeyServer,
    PasskeyUser,
    RelyingParty,
    SqliteChallengeStore,
    SqliteCredentialStore,
    to_base64url,
)

ENV = os.environ
REVOKE = re.compile(r"/lab/passkeys/([^/]+)/revoke")
_LOG = threading.Lock()

# One account holder, as an app's users table would have.
USER = PasskeyUser(to_base64url(secrets.token_bytes(32)), "ada@example.test", "Ada")
SIGNED_IN = set()


def log(**event):
    if ENV.get("PK_EVENTS"):
        line = json.dumps({"at": time.time_ns() // 1_000_000, "backend": "python", **event})
        with _LOG, open(ENV["PK_EVENTS"], "a", encoding="utf-8") as file:
            file.write(line + "\n")


def cookie(request, name):
    try:
        found = SimpleCookie(request.headers.get("Cookie", "")).get(name)
    except CookieError:
        return None
    return found.value if found else None


def set_cookie(request, name):
    value = secrets.token_urlsafe(24)
    request.cookies.append(f"{name}={value}; Path=/; HttpOnly; SameSite=Lax")
    return value


def browser(request):
    return cookie(request, "lab_browser") or set_cookie(request, "lab_browser")


def sign_in(request):
    SIGNED_IN.add(set_cookie(request, "lab_sid"))


def current_user(request):
    return USER if cookie(request, "lab_sid") in SIGNED_IN else None


def on_authenticated(result, request):
    if result.user_handle != USER.handle:
        return None
    sign_in(request)
    return {"email": USER.name}


def build():
    server = PasskeyServer(
        RelyingParty(ENV["PK_RP_ID"], "Fancy Passkeys Lab", [o for o in ENV["PK_ORIGINS"].split(",") if o]),
        challenges=SqliteChallengeStore(ENV["PK_DB"]),
        credentials=SqliteCredentialStore(ENV["PK_DB"]),
    )
    return PasskeyHandlers(
        server,
        session=browser,
        current_user=current_user,
        on_authenticated=on_authenticated,
        resolve_user_by_email=lambda email, request: USER if email == USER.name else None,
    )


def router(passkeys):
    ceremonies = {
        "/passkeys/register/options": passkeys.register_options,
        "/passkeys/register": passkeys.register,
        "/passkeys/login/options": passkeys.login_options,
        "/passkeys/login": passkeys.login,
    }

    def handle(request):
        if request.method == "POST":
            if request.path in ceremonies:
                return ceremonies[request.path](request, request.raw)
            revoke = REVOKE.fullmatch(request.path)
            return passkeys.delete_passkey(request, {"id": unquote(revoke[1])}) if revoke else None
        if request.path == "/lab/passkeys":
            return passkeys.list_passkeys(request)
        if request.path == "/lab/session":
            sign_in(request)
            return {"user": {"email": USER.name}}
        if request.path == "/lab/logout":
            SIGNED_IN.discard(cookie(request, "lab_sid"))
            return {"user": None}
        if request.path == "/lab/me":
            return {"user": {"email": USER.name} if current_user(request) else None}
        return None

    def route(request):
        answer = handle(request)
        if answer is None:
            status, body, headers = 404, {"error": {"code": "not_found"}}, {}
        elif isinstance(answer, dict):
            status, body, headers = 200, answer, {"Cache-Control": "no-store"}
        else:
            status, body, headers = answer.status, answer.body, answer.headers
        log(
            type="request",
            method=request.method,
            path=request.path,
            status=status,
            code=body.get("error", {}).get("code"),
        )
        return status, body, headers

    return route


def json_host():
    path = Path(__file__).parents[1] / "python" / "json_host.py"
    spec = importlib.util.spec_from_file_location("flabs_json_host", path)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module  # its dataclass looks itself up
    spec.loader.exec_module(module)
    return module


def main():
    try:
        passkeys = build()
    except ConfigurationError as error:
        message = f"{type(error).__name__}: {error}"
        log(type="boot_refused", error=message)
        print(json.dumps({"refused": message}), flush=True)
        return 3
    # The IP-literal phase asks for no report. A package that accepts that configuration must
    # still serve, so the test says it was accepted and not that the host crashed.
    json_host().serve(router(passkeys), ENV.get("PK_PYTHON_REPORT", os.devnull))
    return 0


sys.exit(main())
