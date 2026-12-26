# Python heuristics browser control

`heuristics-python-v1` is a zero-paid sites test. Its own brief must be approved
before it runs; the migration only requests that approval. The lane is
`php:reference:heuristics-python-v1` with checks review. No model is called.

Install the exact Python commit using the normal candidate path:

```sh
php artisan lab:install-candidate fancy-heuristics-py <commit>
php artisan lab:run heuristics-python-v1 --lane=php:reference:heuristics-python-v1 --review-policy=checks --no-learnings
php artisan lab:certify fancy-heuristics-py <version> <commit> --plan
```

The candidate gets its own verified Python environment and the usual exact
restore history. Nothing modifies the lab's shared Python environment. The
runner checks its installed bytes before and after execution, and credits only
its own functions measured during judged requests at that exact commit. An
import, a dependency closure or an incomplete measurement earns no credit.

The browser installs released fancy-heuristics-js 0.4.0 and fancy-pixel 0.6.0
from npm in its fresh run directory, with scripts disabled. Their versions,
lock integrity and entry hashes are recorded as fixtures; this test does not
certify those JavaScript packages.

The real candidate ASGIApp and SQLiteStore run through the lab's small
standard-library HTTP **test bridge**, not a production ASGI server. It passes
request headers, repeated values and OPTIONS to ASGIApp, then forwards the
response headers unchanged without adding CORS, Vary, Server or Date. A native
bridge regression checks repeated headers in both directions.

The page is served on a different loopback origin. It uses the SDK's real
JSON sendBeacon transport, then replays the serialized batch with credentialed
fetch. The released pixel mounts and its public beacon API also sends a path
containing query/fragment sentinels. Checks read the stored events, session,
heatmap and pings. The SQLite file and existing WAL/SHM files are checked for raw
loopback IP text, and persisted pixel hashes must be present.

Playwright routing is forbidden: interception can answer preflights itself and
therefore cannot prove browser CORS. DNS resolver rules restrict hostname
resolution; passive events record network observations. The server's ledger
must contain the allowed and denied OPTIONS requests. The denied origin must
have no grant and no POST. Aborted requests remain visible in diagnostics.

Closing the driver's child stdin drains the Python host and writes its
measurement and final state. Browser, frontend server and host shutdown are
required evidence. An exit failure, missing file or incomplete teardown fails
the instrument. All temporary services are ordinary owned child processes.

Run artifacts live in the normal per-lane kit run directory and are registered
in CliSurfaces. Candidate environments live under `lab.heuristics_python.root`.
Preparation, run, readiness, polling and shutdown limits are configurable via
the `FLABS_HEURISTICS_PYTHON_*` keys in config/lab.php.
