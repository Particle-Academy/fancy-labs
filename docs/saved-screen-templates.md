# Saved screen templates

The `screens-template-v1` zero-paid reference consumes `fancy-template` as an
application does: one saved JSON template, one data set, PHP and built Node
runtimes, then real `fancy-screens` schemas rendered by the kit in Chromium.
Its migration requests approval; it never approves or runs itself.

Install the exact template commit with `lab:install-candidate fancy-template
<commit>`. The existing host-path candidate is retained unchanged. The reference
copies it into a private fixture, installs its PHP dependency, builds its Node
entry explicitly after a script-free install, and verifies the installed source
and the runtime files actually loaded. The canonical package checkouts and the
lab's own dependencies are unchanged. Only `fancy-template` receives coverage;
the released renderer peers are supporting instruments.

After approval, run its test key with `--review-policy=checks --no-learnings`.
Set `FLABS_REPORT_LAB_ERRORS=false` and `FLABS_FILE_LEARNINGS=false` in an owned
worktree. No model, reviewer or external service is called by this reference.

The authored corpus is `lanes/screens-template/saved.json`, included by hash in
the brief. All six checks are mandatory:

- Both runtimes produce the authored tree, including types and the missing
  measurement sentinel. A changed Node tree fails independently.
- Filled text is visible.
- Authored markdown is rendered, while filled angle brackets and emphasis
  characters remain literal data.
- The chart keeps four labels, draws three finite points including a real zero,
  and has no line across the missing slot. The owned chart wrapper maps the
  template's `"-"` sentinel to `null`, as recommended by the kit. SVG samples
  and accessibility text distinguish that gap from zero. An isolated value
  may be a dot without a zero-length SVG path.
- Both template runtimes refuse a token in an unsafe field before any unsafe
  tree reaches the browser.
- Missing observations, a non-zero child exit, console errors and external
  browser requests fail closed.

Bounds use `lab.screens_template` configuration and matching
`FLABS_SCREENS_TEMPLATE_*` overrides. Run artifacts, original job/result files
and screenshots live under the existing kit-site run directory. Existing
evidence is preserved. Candidate credit is recomputed from those receipts and
withheld when either loaded runtime or retained bytes differ.

For native negative controls, use `php lanes/screens-template/controls.php
<owned-fixture-json> <new-output-directory>` from an owned worktree. Each
planted defect must finish normally and fail only its named check. These
controls change private copies of the browser host or driver, preserve the
original selected candidate and bundles, and leave their receipts for review.
No temporary site, kept process or flow is registered.
