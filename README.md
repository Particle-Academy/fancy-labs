# OCR trial

A trial, not a package: how well does a small text reader of our own (Rust, standard library only,
running as WebAssembly) read scanned pages, compared with Tesseract 5.5.6? Everything on the pages is
invented and drawn by the code here, so the figures say nothing certain about real scans.

- `src/page.rs` lighting, skew, lines · `src/nn.rs` the network and its trainer · `src/docs.rs` the pages
- `test-set.sha256` freezes the test pages; `src/text.rs` and `text/` hold what they say
- `tesseract.sh` builds Tesseract from its release sources, on the runner only
