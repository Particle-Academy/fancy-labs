# Devtools consumer test

`devtools-panel-v1` installs the selected fancy-devtools tarball into an isolated
React consumer and drives it with one headless browser. It is independent of the
whole-kit test website and calls no model. The test definition requests agent
approval and names only its own zero-paid reference lane.

The panel is intentionally dark, as documented in the 0.2.0 changelog. Both light
and dark **host** themes are exercised, with distinct root dark-role tokens.
Computed colours must follow those tokens, an explicit `--fdt-bg` must win, a
wrapper token must not change root-resolved values, and removing tokens must
restore the documented original fallback. No visual design approval is needed.

The browser opens the real launcher and panel, reports and acknowledges a
structured problem, shows Human+ activity, isolates an adapter exception, checks
the Query adapter and bounded timeline, and unregisters an adapter. Agent and
store exports must agree and omit manufactured credential canaries. Clear must
reach the shared store. Browser error/rejection events are recorded, listener
cleanup is exercised, and a real React render exception must preserve the host
fallback and become a structured problem. The expected render exception is
retained in console evidence; every unrelated error or external request fails.

The installer builds a private source copy explicitly and packs it without
lifecycle scripts. Fixture installation also ignores scripts. The retained
artifact, tar integrity, manifest, every installed dist file, and every built
browser file are verified again when usage is credited. A missing or changed
file, a nonzero driver exit or incomplete observations earns no package credit.
No unselected peer package receives credit from the dependency list.

All run bounds are under `lab.devtools` or the existing kit build timeout.
Temporary HTTP serving is loopback-only and owned by the finite driver; browser
and server are closed in its finalizer. Run files retain the fixture, job,
observations and native exit log, and are classified on the run page.
