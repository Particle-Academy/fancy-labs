"""The Documents lab's PYTHON lane: the four operations, by the Python ports.

    python lanes/python/doc_writer.py <kind> schema
    python lanes/python/doc_writer.py <kind> version
    python lanes/python/doc_writer.py <kind> validate <document.json>
    python lanes/python/doc_writer.py <kind> write <document.json> <out-path>
    python lanes/python/doc_writer.py <kind> read <path>

Prints one JSON value on stdout. Exits 1 with a message on stderr when the
operation itself could not be carried out; a document that fails validation is
an answer, not a crash.

The same contract as lanes/node/doc-writer.mjs; App\\Lab\\Lanes\\ProcessDocRuntime
drives both. Run it with the lanes virtualenv's interpreter
(`php artisan lab:lanes-install` creates it), never a system Python whose
packages nobody pinned.
"""

from __future__ import annotations

import json
import sys
import traceback
from importlib.metadata import version as installed_version
from pathlib import Path

# -I ignores ambient Python paths; only this trusted directory supplies the
# first-party provenance helper. -B keeps both retained and shared venvs intact.
sys.path.insert(0, str(Path(__file__).resolve().parent))

from installed_commit import installed_commit

import dark_slide
import holy_sheet
import last_word

PACKAGES = {
    "workbook": (holy_sheet, "fancy-holy-sheet"),
    "deck": (dark_slide, "fancy-dark-slide"),
    "document": (last_word, "fancy-last-word"),
}


def main(argv: list[str]) -> int:
    kind, op, *rest = argv
    if kind not in PACKAGES:
        print(f"unknown kind: {kind}", file=sys.stderr)
        return 1

    module, distribution = PACKAGES[kind]
    source = getattr(module, "__file__", None)
    if not source or not Path(source).resolve().is_relative_to(Path(sys.prefix).resolve()):
        raise RuntimeError("Document writer loaded outside the selected Python environment")

    def load(path: str):
        with open(path, encoding="utf-8") as handle:
            return json.load(handle)

    if op == "schema":
        result = module.tool_definition() if kind == "workbook" else module.json_schema()
    elif op == "version":
        result = {"name": distribution, "version": installed_version(distribution), "commit": installed_commit(distribution)}
    elif op == "validate":
        result = module.validate(load(rest[0]))
    elif op == "write":
        doc = load(rest[0])
        errors = module.validate(doc)
        if errors:
            result = {"written": False, "errors": errors}
        else:
            written = module.write(doc, rest[1])
            result = {"written": True, "bytes": (written or {}).get("bytes"), "errors": []}
    elif op == "read":
        # The workbook port reads a PATH through describe(), the same call the
        # PHP lane makes; the deck and document ports read bytes or a path.
        result = module.describe(rest[0]) if kind == "workbook" else module.read(rest[0])
    else:
        print(f"unknown operation: {op}", file=sys.stderr)
        return 1

    # UTF-8 bytes, not `sys.stdout.write`: a piped stdout on Windows encodes as
    # cp1252, which cannot carry the arrows and quotes the schemas contain — the
    # write fails, or a validation message arrives as mojibake.
    sys.stdout.buffer.write(json.dumps(result, ensure_ascii=False).encode("utf-8"))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main(sys.argv[1:]))
    except Exception:  # noqa: BLE001 - reported to the lane, never swallowed
        traceback.print_exc(file=sys.stderr)
        sys.exit(1)
