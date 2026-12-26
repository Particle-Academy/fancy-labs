# Supplied website brief images

Images are prepared and reviewed outside builder runs. `cms_assets()` is a
read-only catalogue, not a generation or upload tool. An empty set is valid for
legacy briefs. The separately reviewed v1 corpus now supplies 48 generated
masters and 144 GD derivatives for twelve new image-version briefs;
each versioned manifest records reviewed provenance and approval.
No generation happens during import or builder runs.

The operator stores reviewed originals, provenance and deterministic derivatives
beside a versioned brief manifest in the repository, then runs:

```sh
php artisan sites:assets-import path/to/reviewed/manifest.json
```

The command reads only that bounded JSON and its sibling content-addressed files.
It never reads a model credential, downloads an image or invokes a model. PHP's
existing GD extension must be available for full raster decoding; absence fails
explicitly as `asset_decoder_unavailable`. CI enables that native PHP extension.
No new Composer/npm library is installed for import or resizing.

The v1 manifest has this shape (angle-bracketed values below are placeholders):

```json
{
  "version": 1,
  "brief": {"slug": "<approved-slug>", "digest": "<approved-TestSpec-SHA256>"},
  "assetSetVersion": 1,
  "assets": [{
    "handle": "receipt-hero",
    "role": "hero",
    "alt": "A visible, descriptive alternative for the supplied illustration",
    "synthetic": true,
    "master": {
      "file": "<sha256>.png", "sha256": "<sha256>", "bytes": 12345,
      "mime": "image/png", "width": 1536, "height": 1024
    },
    "variants": [{
      "file": "<variant-sha256>.png", "sha256": "<variant-sha256>", "bytes": 2345,
      "mime": "image/png", "width": 480, "height": 320
    }],
    "sizes": "(max-width: 767px) 100vw, 50vw",
    "provenance": {
      "tool": "image_gen.imagegen", "model": null, "cost": null,
      "modelExplanation": "not exposed by the tool", "costExplanation": "not exposed",
      "prompt": "<exact approved prompt>", "promptSha256": "<sha256>",
      "sourceFactIds": [], "generatedAt": "<UTC timestamp>",
      "callId": "<durable admitted-call identity>",
      "termsUrl": "<applicable terms URL>", "termsDate": "<date>",
      "cropPolicy": "preserve aspect ratio"
    }
  }]
}
```

Preserve the native original and its output metadata. Record the exact prompt,
source facts, generation admission/provenance and terms when real masters are
generated; a nullable undisclosed model/cost is not zero cost or exact-model
provenance. The importer preserves that host-only provenance, but it cannot
verify a provider identity that the native tool did not expose. No secret belongs
in this manifest. Neither the builder catalogue nor live image metadata exposes
prompts, provenance or filesystem paths.

Import requires a matching, still-valid approved sites TestSpec and slug. The
serialized JSON stored by the importer is hashed as the asset-set identity.
One digest can register one set: importing the same bytes is idempotent, changing
the set is refused as `asset_set_immutable`. New masters or metadata require a
new approved brief digest and an incremented asset-set version. Existing pages
pin their set on initialization, including a null/empty set; later imports do
not change them. RSI datasets also pin the manifest hash and refuse a changed
pool before queuing or making a model call. References and model lanes for the
same approved brief use that same set.

Bounds are four masters, three variants per master, 8 MiB per unique file,
4096 pixels on either edge, 16 million pixels and 64 MiB per unique set. File
names must be their exact lowercase SHA256 plus `.png`, `.jpg` or `.webp` matching
the MIME. Variants cannot exceed the master and retain its aspect ratio. Import
checks file sizes, hashes, measured MIME/dimensions and full raster decoding
before registration. Paths cannot escape the import directory via traversal or
symlinks. The original content-addressed private files are never overwritten.

Responsive `sizes` has a deliberately closed grammar: at most three optional
`(min-width: Npx)` or `(max-width: Npx)` clauses, followed by a mandatory plain
fallback, each yielding positive `px` or `vw`. Pixel slots are at most 4096;
viewport slots are at most 100vw; media boundaries are at most 16384px. Examples
are `100vw`, `640px`, and `(max-width: 767px) 100vw, 50vw`. `auto`, `calc()`, em,
orientation and unknown expressions are refused instead of predicted. At DPR 1,
select the first declared variant at least as wide as the resolved slot, or the
largest available variant; a nonresponsive asset uses its master. Actual
Chromium `currentSrc` is checked by the test harness at 375/768/1280.

Only host resolvers mint relative signed image URLs. The narrow asset route
requires the set hash, a listed hashed filename and a valid 30-minute signature;
it uses no editor session cookie, redirects or off-origin source. It verifies
and serves the same bounded byte buffer with measured MIME, `nosniff`, an ETag,
private immutable caching and same-origin resource policy. A missing or changed
file is refused rather than replaced. Capture lasts seconds within this window;
live snapshots refresh the expiring metadata through the existing query spine.

The closed whole-candidate policy applies at initialize, read, apply, finish and
frozen review/render. Authored nonempty `src`, srcset/sizes/width/height metadata,
CSS fetches and foreign or unknown handles are refused before persistence or
activity events. The generic CMS library's legacy URL mode remains available to
other consumers; flabs intentionally does not admit it. Alt text remains authored
page content so accessibility checks can detect an omission; it is not a source
authorization mechanism. A page can contain at most 100 image nodes, matching
the published SDK's bounded image measurement list.

Capture keeps `script-src 'none'`, `img-src 'self'` and nonce-only styles. Its
temporary render projection makes all images eager without changing saved
intent. The SDK retains its declared-origin/DNS/network protection and owns
readiness. No page script or decode receipt endpoint is introduced. Published
`prism-browser` 0.3.0 is required, with `requireImages: true` on every site capture:
the SDK settles and decodes each image over DevTools before any screenshot.
It refuses a failed image as `capture_images_failed`, so the lane remains
unjudged and the reviewer is never called. Bounded failed-source diagnostics are
retained with query capabilities/credentials removed.

Each returned image source must have the operator's origin, a valid relative
signature and the exact computed variant path. Missing/truncated/zero-sized,
foreign-origin, forged or wrong-variant SDK measurements are refused before
storage/review. Capture records include `manifest-sizes-dpr-1` predictions plus
`selectionVerified`, `sdk-page-facts` measurements, and master/selected hashes.
Thus the server computation is verified against actual production SDK measurements;
the regression harness's `currentSrc` read is an independent second witness.

The shared reviewer is told supplied assets are synthetic illustrations. They
are not proof of real people, premises or results; added claims, captions, brands
or invented products still trigger the existing `invented_fact` gate. No paid
calibration or reviewer call is part of these import/browser checks.

CI installs the published SDK sidecar's existing locked Playwright/Chromium and
runs these same healthy, media-size, premium-CSP and failed-image checks after
the PHP suite exports its real response fixtures. The failed-image gate has no
skip or version-pinned incomplete exception on SDK 0.3.0 or later.
