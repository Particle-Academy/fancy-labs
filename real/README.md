# Real scans

180 pages from English Wikisource: 120 of White House memos from the 1970s and 60 of letters and memos from
the 1940s, all written by the US government and all marked "Validated" there (proofread by two people).

- `candidates.csv` every page that was looked at, with its Wikisource page number and revision. Credit: the
  contributors of `https://en.wikisource.org/?curid=<page number>`. The scans are in the public domain; the
  text in `published/` and `checked/` is under CC BY-SA 4.0, not under the licence of the code.
- `left-out.csv` the pages left out, and why; `choose.mjs` made `split.csv` from the rest.
- `split.csv` 60 pages for tuning and 120 frozen, by whole document; `pages.sha256` fixes the pictures.
  Both were committed before any engine had read a page.
- `list.mjs` and `fetch.mjs` ran once, one request at a time; later runs use the kept copy.
- `practice.csv` splits the tuning part once more: 43 pages were used as practice lines, 17 only to compare models.

## Fixed before the 120 frozen pages were read

- Our engine: `round3-small` with the layout steps of this commit. It practised on 43 tuning pages and on drawn
  typewriter lines. Also shown: `round3-medium`, `round3-small-typed` (the same practice without any real page),
  and `untuned` (code and model from before any real page was read).
- Tesseract: the best of its settings on the tuning pages, which is its "best" data, page mode 4, on pages with our
  lighting and skew clean-up (`best`). Also shown: the "fast" data, the same without our clean-up (`best-raw`), and
  Tesseract as it comes (`as-it-comes`).
- One run, one score.
