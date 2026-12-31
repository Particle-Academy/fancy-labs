"""Finite upload-processing consumer; expectations stay in the PHP checker."""
from contextlib import contextmanager
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import sys


def main():
    job_file, output = map(Path, sys.argv[1:])
    job = json.loads(job_file.read_text(encoding="utf-8"))
    execution = output.with_name("pdf-reader-execution.json")
    if output.exists() or execution.exists():
        raise RuntimeError("Existing PDF consumer evidence is preserved")
    bound = job["max_file_bytes"]
    if type(bound) is not int or bound < 1:
        raise RuntimeError("Invalid upload byte bound")
    paths = {name: Path(path).resolve(strict=True) for name, path in job["inputs"].items()}
    uploads = {}
    for name, path in paths.items():
        if path.stat().st_size > bound:
            raise RuntimeError("Upload fixture exceeds the configured byte bound")
        uploads[name] = path.read_bytes()
    source = Path(__file__).resolve().parents[1] / "python/behaviour_coverage.py"
    spec = importlib.util.spec_from_file_location("flabs_pdf_measure", source)
    measure = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(measure)
    import fine_print

    result = {"schema": "flabs.pdf-reader-python.v1", "completed": False,
              "calls": {}, "input_sha256": {k: hashlib.sha256(v).hexdigest() for k, v in uploads.items()},
              "opens": {}, "network": [], "errors": []}
    coverage = measure.BehaviourCoverage()
    active = [None]
    watched = os.path.normcase(str(paths["plain"]))

    def audit(event, args):
        label = active[0]
        if label is None:
            return
        if event == "open" and isinstance(args[0], (str, bytes, os.PathLike)):
            filename = os.fsdecode(args[0])
            if "://" in filename or os.path.normcase(os.path.abspath(filename)) == watched:
                result["opens"][label].append(filename)
        if event in ("socket.connect", "socket.getaddrinfo"):
            result["network"].append(event)
            raise RuntimeError("The PDF reader attempted network access")

    sys.addaudithook(audit)

    @contextmanager
    def request(label):
        result["opens"][label] = []
        active[0] = label
        try:
            with coverage.request():
                yield
        finally:
            active[0] = None

    def attempt(callback):
        try:
            return callback()
        except fine_print.RefusedException as error:
            return {"error": type(error).__name__, "reason": error.reason}
        except RuntimeError as error:
            return {"error": type(error).__name__, "message": str(error)}

    def APIs(data, source):
        options = {} if source is None else {"source": source}
        return {
            "read": attempt(lambda: fine_print.read(data, words=True, **options)),
            "unredacted": attempt(lambda: fine_print.read_unredacted(data, words=True, **options)),
            "page_count": attempt(lambda: {"value": fine_print.page_count(data, **options)}),
        }

    coverage.start()
    try:
        for name, payload in uploads.items():
            with request(name):
                result["calls"][name] = fine_print.read(payload, words=True, source="bytes")
        with request("literal"):
            result["calls"]["literal"] = APIs(str(paths["plain"]), "bytes")
        with request("path"):
            result["calls"]["path"] = APIs(str(paths["plain"]), "path")
        with request("missing"):
            result["calls"]["missing"] = APIs(str(output.parent / "absent.pdf"), "path")
        with request("schemes"):
            result["calls"]["schemes"] = {
                label: {mode: APIs(address, source) for mode, source in [("bytes", "bytes"), ("path", "path"), ("legacy", None)]}
                for label, address in [("https", "https://example.com/fixture.pdf"), ("file", paths["plain"].as_uri())]
            }
        result["completed"] = True
    except Exception as error:
        result["errors"].append(type(error).__name__ + ": " + str(error))
    finally:
        coverage.stop()
    with execution.open("x", encoding="utf-8") as stream:
        json.dump(coverage.report(), stream, indent=2, allow_nan=False)
    with output.open("x", encoding="utf-8") as stream:
        json.dump(result, stream, indent=2, allow_nan=False)
    return 1 if result["errors"] else 0


if __name__ == "__main__":
    sys.exit(main())
