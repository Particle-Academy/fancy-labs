"""The commit of an installed distribution, or None when there is none to report.

A lab-run certificate names a COMMIT (lab:certify), so a lane has to say which
commit it loaded. A PyPI install carries none. A VCS install
(`pip install git+https://...@<sha>`) records it in the distribution's
`direct_url.json` (PEP 610), under `vcs_info.commit_id`, which is how a
pre-release commit is put in front of the lab before it is tagged.

Anything that is not a full 40-character SHA is None. Never guessed.
"""

from __future__ import annotations

import json
import re
from importlib.metadata import PackageNotFoundError, distribution

_SHA = re.compile(r"^[0-9a-f]{40}$")


def installed_commit(name: str) -> str | None:
    try:
        text = distribution(name).read_text("direct_url.json")
    except PackageNotFoundError:
        return None
    if not text:
        return None
    try:
        commit = str(json.loads(text).get("vcs_info", {}).get("commit_id", "")).lower()
    except (ValueError, AttributeError):
        return None
    return commit if _SHA.match(commit) else None
