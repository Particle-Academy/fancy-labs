# Node Flow execution evidence

The graph process starts precise V8 coverage after its static imports, graph
import and host setup, immediately before calling the engine. It reads coverage
from its inspector session. Files in `NODE_V8_COVERAGE` are never inputs. A
version probe reports identity only; the new Flow path replaces the engine's
root-probe compatibility record with measured own-function evidence.
Flow version probes themselves earn no root credit. The three document writer
roots retain their existing completed-write compatibility rule.

Each positive function belongs to the nearest package manifest around its
physical source file. That exact installation path selects the npm lock entry.
A nested copy does not borrow a top-level version, commit or selected artifact.
Conflicting executed copies refuse credit. Source bytes and selected runtime
identity are checked again after the call.

A file whose module body first evaluates during the measurement window is
excluded entirely, including any initialization functions. Precise coverage
cannot distinguish its import side effects from subsequent calls in the same
window. The exclusion is recorded. This can under-credit dynamically imported
packages; it must never substitute installed-package or dependency-closure
credit for them.

A failed graph process or collector records an attempted, unmeasured engine at
its selected identity. That attempt earns no execution credit. A collector
fault produces an unknown structural verdict naming the lab fault, never a
claim that the authored graph is defective. Certification refuses a matching
unmeasured attempt even beside a passing sibling or other observed packages.
Historical records are unchanged, including unmarked legacy records and the
other three writer roots' completed-operation compatibility rule.

Native evidence is available to lane settlement through `RunReport`'s separate
property. It is absent from `toArray()` and from the semantic review request.
The stack stores each distinct observation once; the measurement header only
summarizes it. Identical successive observations share one payload and retain
an execution count.
Settlement also checks the current lane's in-memory measurement scope. A
measurement from a different lane or an earlier preflight cannot be replayed
as this lane's use record.

## Trust limit

This is execution instrumentation, not a sandbox or an unforgeable attestation
against hostile package code. Candidate code shares the graph process, its OS
identity, inspector APIs, stdout and writable files. The new path closes planted
coverage-JSON credit, checks exact paths and bytes, and excludes import-time
activity. It does not claim to defeat arbitrary process-level tampering, a
malicious replacement collector or forged stdout from code with those powers.
That stronger guarantee needs an independently isolated measurement boundary.
