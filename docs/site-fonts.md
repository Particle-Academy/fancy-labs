# Site fonts

Documents may retain legacy font strings or use structured references under
`theme.font`. A structured reference names an admitted family, source, weights
and optional normal/italic styles. The renderer resolves it synchronously to
same-origin immutable WOFF2 files; opening, editing or capturing never imports
from Google.

```json
{"family":"Inter","source":"bundled","weights":[400,600,700],"styles":["normal"]}
```

The operator stages the installed Inter 4.1 bundle or the retained Source Serif 4
upright 400 corpus without network access:

```sh
php artisan sites:fonts bundle
php artisan sites:fonts seed
```

Each prints its candidate manifest SHA256. Staging does not activate a family.
Run bundle, seed and admit in every deployed environment before selecting v3;
an environment without those admissions deliberately returns font_unavailable.
Use the existing configured Prism Browser capture sidecar to admit each printed
digest; its declared capture origins must include the host's `APP_URL`.

```sh
php artisan sites:fonts admit <manifest-sha256>
```

Admission serves signed, script-free probes through the published CMS and SDK.
Candidate files use manifest/object-bound path signatures expiring after ten
minutes and private, no-store delivery. Ordinary font/licence/NOTICE URLs serve
only objects linked to an admitted manifest; staged or refused objects stay private.
Every unique imported file receives its own probe alias and must decode and
render custom glyphs before the active pointer changes. The whole admission is
bounded to five minutes. A failure leaves the previous active family intact.
Keep the existing sidecar configuration and secrets in operator-managed settings.

An optional Google import starts with an explicit catalogue refresh. An exact
OFL directory scope is labelled incomplete; omitting it requests the full OFL
catalogue under a fifteen-minute budget. Import accepts an exact catalogue family,
weights and styles, with no URL or credential argument:

```sh
php artisan sites:fonts catalogue --directory=ofl/sourceserif4
php artisan sites:fonts import "Source Serif 4" --weights=400 --styles=normal
```

Import retains the pinned official metadata/licence, fixed CSS2 request profile,
response CSS hash and UTC date, all subset descriptors, and unchanged font bytes.
It allows only the closed HTTPS provider endpoints, with no redirects, retries,
local fonts or raw provider CSS in rendered pages. Bounds are 1 MiB CSS, 4 MiB per
font file, 32 MiB per family and a two-minute import budget. The current licence
policy accepts OFL 1.1. Native decode remains necessary after header validation.

The included serif corpus came from the single approved import on
2026-10-26T19:24:53Z, Google Fonts revision
`e7db6ca603fd4862010383ff17ffd6cc4ffac1c0`. Its manifest is
`c3f45e06ee1550cd92701d036d93bd7d33db9f102b1dbb6e1dc99df59ea0cd3f`.
`resources/site-fonts/source-serif-4` keeps the six original WOFF2 files, OFL,
NOTICE, metadata, provider CSS and catalogue/manifests. These are data; provider
CSS is retained for provenance and offline validation and has no public route.
Normal CI uses this corpus and never imports from Google.

Saved revisions retain their manifest pins across registry refreshes and ordinary
human edits. A frozen review keeps its original pins after later live changes.
Unavailable pins stop capture and display an operator-visible live error. Restore
the exact pinned bytes before using **Reload view**. A full document reload
clears the browser's retained failed-font resource; ordinary live refreshes keep
their existing behavior. No read repairs a pin by choosing the latest registry
entry.

Live rendering uses swap; inert capture uses block, `font-src 'self'` and native
`requireFonts` aliases derived from the pinned manifest SHA256. A site may request
at most eight families and sixteen distinct family/weight/style requirements.
Capture records keep the binding hash, loaded-face/custom-glyph facts and bounded
failed-font diagnostics. Synthetic test flags and images are contract fixtures;
the separate browser suite proves real decoding and unchanged geometry.

Ordinary live reads validate manifest metadata, database records and file paths
without reading every font body. Admission and capture rehash all pinned bytes;
each public or signed candidate response verifies its exact content address.
