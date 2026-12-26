# Ledgerline premium reference

The premium reference is hand-authored with the same published native CMS
vocabulary available to the site builder. It must earn the existing quality
bar. Structural tests and local renders do not establish its paid review score.

Calibration 129 scored the previous reference 82.3 overall with 0.8 spread and
visual design 74; all six controls passed. These document refinements address
the remaining composition and copy findings:

- The exact brief positioning is the sole H1. A larger, single-column hero
  carries it without a card that repeats features or plan prices.
- A compact header trial CTA accompanies the pricing link. The phone hero CTA
  remains above the fold.
- Solo and Studio use factual "For one" and "For teams" cues. The brief does
  not support a popularity claim.
- The 12,000 figure and larger attributed quote form one dark proof band.
- Trial and footer text use a stronger 16px secondary scale.

The shared 1120px axis, three-up tablet features, equal plan cards and aligned
CTAs remain. The plain control, supplied facts, reviewer, rubric and quality
bar are unchanged. Each specimen still introduces one conceptual defect.
This change adds no icon node, package dependency, renderer override or asset.

Run `npm run test:site-reference-browser -- <label>` for local PHP/React renders
at 375/768/1280 and matching geometry/CSS. The browser regression checks actual
header/hero targets, exact H1 text, visible brief facts, one occurrence of each
plan price, readable secondary text, anchor scrolling and real overflow in the
overflow specimen. The PHP contracts also validate every document and replay
the premium through the native CMS tool boundary.

Claude reviewed the actual cardless phone/desktop captures and approved this
document direction before calibration. Capture files live in the ignored
`storage/framework/testing/site-reference/run129-doc/` directory. Full suite
results and the pinned delivery SHA accompany the implementation handoff.

## Calibration 130 refinements

Calibration 130 measured 83.9 overall with 0.3 spread, with visual design 72
still below the bar. All six controls passed. The next document-only changes
improve the hero's CTA spacing, give header pricing a real 44px target and a
roomy two-row phone header, align the stat/quote's last display baselines,
strengthen attribution, reduce phone pricing padding, and add the exact trial
facts to the footer. Large typographic quotation marks use native text styles;
the published vocabulary has no hanging-punctuation property.

Browser regressions produced 30 failures against the previous reference, then
passed at all three widths in both renderers. Actual headline-to-CTA gaps are
40px on phone and 48px at tablet/desktop; the proof last-line difference is 0px
at tablet/desktop. The quote is 40/48px with a 20px attribution. Phone plan
content starts 25px inside its border (24px padding plus the border).

Claude approved the actual phone and desktop captures before this commit.
The local review set is `storage/framework/testing/site-reference/run130-a/`.
This change includes no icons or decorative hero artwork; those remain a
separate package capability and composition iteration. Paid calibration is
held until those visuals are available. Facts, plain, controls and reviewer
criteria remain unchanged.

## Native icon composition after the CMS release

CMS 0.6.0 / UI 0.11.0 supply the full Fancy Lucide catalogue, native icon leaves
and guarded decorative frame/shape subtrees. The reference uses only those
published primitives. From 1024px its hero has two columns: the exact brief H1
at 56px and an abstract 360px composition of a pale circle, rotated rounded
tiles and file-text/receipt-text/calculator glyphs. It contains no product UI,
numbers, screenshots, external assets or additional factual claim. The entire
artwork is hidden from assistive technology and omitted visually below 1024px.

Each feature marker is its matching decorative icon, and the proof quote has a
decorative quote glyph. The text is the exact `I stopped dreading April.` without
typographic quote marks, so the icon supplies the single quotation treatment.
The A spacing, targets, factual copy and proof baseline
alignment remain. All seven documents retain their structural/tool-replay and
single-defect contracts. Plain, brief, reviewer, quality bar and budget caps are
unchanged.

`cms_icons` is a bounded read-only search over the package catalogue. The premium
can discover every chosen name and replay through the same tools as a builder.
The generic live editor receives only its document's selected published glyphs
in the UI snapshot; no reference-only registry/renderer or full client icon
catalogue is used. Offline React captures independently preload the published
UI glyphs before synchronous rendering, then compare markup/CSS with PHP.

New regressions were verified red first: 8 PHP failures, missing native visuals
in both reference renderers, and an arbitrary catalogue icon absent from the
live editor. The local B review set is
`storage/framework/testing/site-reference/run130-b-quote/` at 375/768/1280, with PHP
and React PNGs, HTML and metrics. The browser checks decorative semantics,
three-glyph artwork bounds, responsive visibility, four visible glyphs below
1024px/seven above, exact facts, spacing, targets and PHP/React geometry. No paid
calibration runs as part of these offline checks.

Claude approved B in inbox1218 and requested the single quotation treatment.
The brief/semantic contract requires the exact words and attribution, not the
literal punctuation delimiters; the quote content has its own exact assertion.

## Calibration 131 regressions

Calibration 131 measured 82.4 overall, 0.4 spread and visual design 72; all six
controls passed. Claude approved the following fixes from actual offline
phone, tablet and desktop renders. These are not a new paid calibration result.

At 768px the hero is one column with the native artwork below its CTAs; the
footer deliberately stacks until 1024px. Feature icons sit in 64px tinted
tiles. The primary hero CTA uses 18px text and a target over 56px high. Pricing
keeps the same exact monthly values with adjacent native amount and smaller
`/month` text, and reduces plan spacing to 24px. The quote icon, 28/36px quote
and left-aligned attribution form one group; the 48/56px stat remains dominant
and the two proof groups align vertically at their centers.

The regression checks were verified red before the implementation and now
measure those associations, hierarchy and responsive arrangements, replacing
the superseded quote-size and last-display-line-baseline assertions. All seven
documents retain PHP/React markup/CSS parity and their single-defect contracts.
The review set is `storage/framework/testing/site-reference/run131-fixes/`.
Facts, plain, reviewer, rubric, quality bar and budget policy remain unchanged.
