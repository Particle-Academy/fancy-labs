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
