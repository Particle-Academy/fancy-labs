# Run history and lane links

The test page, `lab:run`, and `SiteReviewerProof::queue()` all use `LabRuns`.
Requested configurations resolve to defined test lanes by the exact same test,
runtime, builder, model and reference. Missing definitions use `TestLanes::add`;
an ambiguous configuration refuses before creating a run. Repeats share one
definition while retaining separate results. Approval and the brief digest are
checked before creating definitions or runs. Lane configuration does not change
the approved brief.

Use the normal test-page run/queue controls or `php artisan lab:run` for future
runs. Calibration uses `SiteReviewerProof::queue()` and the same queue; do not
insert private run rows or execute a separate model loop.

Older results without a defined-lane relationship remain visible in the history
banner, with a link to the latest run and its actual results. The banner counts
unlinked runs. Only genuinely unrun tests say “never run”. Scores appear only
when the stored site review says it was judged, including a recorded zero.

## Repair historical relationships

First inspect a read-only plan, optionally scoped to a test:

```sh
php artisan lab:link-runs --json
php artisan lab:link-runs --test=39 --json
```

The report contains each lane's exact identity, candidate definition IDs, and
matched, ambiguous and unmatched counts. It never creates definitions, runs,
jobs or model calls. Create any required current definitions through the normal
configuration API before making the final plan. Do not guess historical matches
or move results between revisions.

Apply the inspected plan using its SHA-256:

```sh
php artisan lab:link-runs --apply --expect=<planHash> --json
```

Use the same `--test` scope when applying a scoped plan. A changed plan refuses
atomically. Only NULL `test_lane_id` values with one exact candidate are updated;
ambiguous and unmatched rows stay unlinked. Scores, reports, captures, spend,
timestamps and existing relationships are preserved. A second dry run reports
the remaining gaps without repeating completed links. During an operational
repair, pause workers and test-configuration writes and retain the before/after
report with the deployment receipt.
