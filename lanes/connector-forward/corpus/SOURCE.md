# Where this corpus came from

A neutralized copy of fancy-connector-core's authored forward corpus,
`fixtures/forward/` at commit `a88620de78a856ed82d0bd86d17b68921b842fa5`
(release 0.16.0). Deployment labels have been replaced with invented names at
reserved example domains. MIME structure, delimiters, folded headers, Unicode,
attachment structure and all expected parser behavior remain unchanged.
`ConnectorForwardBenchmarkTest` checks that each attribution
expectation in `../scenarios.json` agrees with the `expected.json` beside it,
and that each scenario's envelope is the message's own outer header.

The package owner wrote `expected.json` by hand; the lab retains its contract so a later
candidate cannot move the expectations it is judged against. A new case is
copied in deliberately, never fetched at run time.

The captured fixtures are derived from the original good and planted-defect
captures with the same address substitution. Their canonical value hashes and
byte counts were regenerated; timings and the planted defects remain intact.
These transformed files are not claimed to be byte copies of the upstream data.

`.gitattributes` keeps these bytes: `lanes/connector-forward/corpus/** -text`.
