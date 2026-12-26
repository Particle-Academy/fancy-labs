"""Versioned Python behavior evidence for judged requests, without import credit.

This is an instrument in the trusted lab host, not a sandbox against hostile
Python. It records function entries, not locals, arguments, return values or
request data. Import execution and setup outside request windows are excluded.
RECORD file ownership handles namespace packages without top-level guesses.
"""
from contextlib import contextmanager
import contextvars
import base64
import csv
import hashlib
import io
from importlib.metadata import distributions
import json
import os
from pathlib import Path
import sys
import threading

SCHEMA = "flabs.python-behaviour.v1"


def _key(path):
    return os.path.normcase(os.path.realpath(path))


def _sha(path):
    try:
        return hashlib.sha256(Path(path).read_bytes()).hexdigest()
    except OSError as error:
        raise RuntimeError("Python execution source is missing") from error


class BehaviourCoverage:
    def __init__(self, environment=None, kind="judged-requests"):
        if kind not in ("judged-requests", "judged-steps"):
            raise RuntimeError("Python measurement has an unknown scope")
        self.kind = kind
        self.environment = os.path.realpath(environment or sys.prefix)
        self.identities, self.owners, self.counts, self.code_owners = {}, {}, {}, {}
        self.active, self.requests = 0, 0
        self.windows = set()
        self.started, self.stopped = False, False
        self.errors = []
        self.lock = threading.RLock()
        self.hook = self._profile
        self.scope = contextvars.ContextVar("flabs_judged_request", default=None)
        self.search_path = list(sys.path)
        for dist in distributions():
            name = str(dist.metadata["Name"])
            normalized = name.lower().replace("_", "-").replace(".", "-")
            if normalized in self.identities:
                raise RuntimeError("Python has ambiguous distribution identities")
            meta = Path(dist._path).resolve()
            direct = dist.read_text("direct_url.json")
            try:
                origin = json.loads(direct) if direct else {}
            except (ValueError, TypeError) as error:
                raise RuntimeError("Python has invalid PEP610 metadata") from error
            row = {"name": name, "version": dist.version, "url": origin.get("url"),
                "commit": (origin.get("vcs_info") or {}).get("commit_id"), "metadata_dir": str(meta)}
            signatures = {str(meta / f): _sha(meta / f) for f in ["METADATA", "RECORD", "direct_url.json"] if (meta / f).is_file()}
            self.identities[normalized] = (row, signatures)
            record = dist.read_text("RECORD")
            if record is None:
                raise RuntimeError("Python distribution has no RECORD ownership evidence")
            for file in csv.reader(io.StringIO(record)):
                if file and file[0].endswith(".py"):
                    if len(file) != 3:
                        raise RuntimeError("Python has malformed RECORD ownership evidence")
                    source = os.path.realpath(dist.locate_file(file[0]))
                    self.owners.setdefault(_key(source), []).append((normalized, source, file[1]))

    def start(self):
        if self.started or sys.getprofile() is not None or threading.getprofile() is not None:
            raise RuntimeError("Python execution measurement cannot replace another profiler")
        self.started = True
        threading.setprofile(self.hook)
        sys.setprofile(self.hook)

    @contextmanager
    def request(self):
        if not self.started or self.stopped:
            raise RuntimeError("Python request is outside measurement lifetime")
        window = object()
        with self.lock:
            self.active += 1
            self.requests += 1
            self.windows.add(window)
        token = self.scope.set(window)
        try:
            yield
        finally:
            self.scope.reset(token)
            with self.lock:
                self.active -= 1
                self.windows.remove(window)

    def bind(self, callback):
        """Explicitly propagate a judged context to a raw Thread callback.

        asyncio.to_thread and AnyIO already propagate context. An arbitrary
        background thread must not gain credit merely by overlapping a request.
        """
        context = contextvars.copy_context()

        def bound(*args, **kwargs):
            return context.copy().run(callback, *args, **kwargs)

        return bound

    def _profile(self, frame, event, arg):
        if event != "call" or self.active == 0 or self.scope.get() not in self.windows or frame.f_code.co_name == "<module>" or not (frame.f_code.co_flags & 2):
            return
        filename = frame.f_code.co_filename
        if filename not in self.code_owners:
            self.code_owners[filename] = self.owners.get(_key(filename), [])
        owners = self.code_owners[filename]
        if not owners:
            return
        parent = frame.f_back
        while parent is not None:
            if parent.f_globals.get("__name__") in ("importlib._bootstrap", "importlib._bootstrap_external", "_frozen_importlib", "_frozen_importlib_external"):
                return
            parent = parent.f_back
        if len(owners) != 1:
            if "ambiguous Python source ownership" not in self.errors:
                self.errors.append("ambiguous Python source ownership")
            return
        name, source, _ = owners[0]
        with self.lock:
            self.counts.setdefault(name, {})[source] = self.counts.setdefault(name, {}).get(source, 0) + 1

    def stop(self):
        intact = sys.getprofile() is self.hook and threading.getprofile() is self.hook
        sys.setprofile(None)
        threading.setprofile(None)
        self.stopped = True
        if not self.started or not intact or self.active or self.errors or sys.path != self.search_path:
            raise RuntimeError("Python execution measurement is incomplete or changed")

    def _row(self, name, files, calls=None):
        row, signatures = self.identities[name]
        for path, digest in signatures.items():
            if _sha(path) != digest:
                raise RuntimeError("Python distribution metadata changed during measurement")
        out = {**row, "files": sorted(files), "source_hashes": {}}
        for source in out["files"]:
            digest = _sha(source)
            if calls is not None:
                owners = self.owners.get(_key(source), [])
                if len(owners) != 1 or owners[0][0] != name:
                    raise RuntimeError("Python execution has ambiguous source ownership")
                expected = owners[0][2]
                if expected != "sha256=" + base64.urlsafe_b64encode(bytes.fromhex(digest)).decode().rstrip("="):
                    raise RuntimeError("Python execution source differs from distribution RECORD")
                try:
                    Path(source).resolve().relative_to(Path(self.environment).resolve())
                except ValueError as error:
                    raise RuntimeError("Python execution source is outside its environment") from error
            out["source_hashes"][source] = digest
        if calls is not None:
            out["calls"] = calls
        return out

    def report(self):
        if not self.started or not self.stopped or self.active or self.requests < 1 or self.errors:
            raise RuntimeError("Python execution report is incomplete")
        imported = {}
        for module in list(sys.modules.values()):
            file = getattr(module, "__file__", None)
            if file:
                for name, source, _ in self.owners.get(_key(file), []):
                    imported.setdefault(name, set()).add(source)
        return {"schema": SCHEMA, "python": sys.version.split()[0], "environment": self.environment,
            "measurement": {"scope": self.kind, "complete": True, "requests": self.requests, "active": 0, "errors": []},
            "installed": [self.identities[n][0].copy() for n in sorted(self.identities)],
            "distributions": [self._row(n, imported[n]) for n in sorted(imported)],
            "behaviour": {"distributions": [self._row(n, files, sum(files.values())) for n, files in sorted(self.counts.items())]}}
