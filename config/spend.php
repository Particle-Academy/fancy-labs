<?php

/*
| The lab's spend tracker, budgets and alerts (App\Lab\Spend). Every number is a
| setting (owner, 2026-11-07: "every limit is configurable"); the budgets and
| alerts themselves live in the database, added from `lab:budget` / `lab:alert`
| or the Spend page, and audited there.
*/
return [
    // What a document build is held to before it runs, when its model family has
    // no lab.budget.per_document_usd ceiling. The build is a stream whose cost is
    // only known afterwards, so the budget check uses its ceiling as the estimate.
    'document_build_estimate_usd' => (float) env('FLABS_SPEND_DOC_BUILD_ESTIMATE', 1.50),

    // The same, for one document review call (the semantic review and the rubric).
    'document_review_estimate_usd' => (float) env('FLABS_SPEND_DOC_REVIEW_ESTIMATE', 0.25),

    // How many recent paid calls the Spend page lists.
    'recent_calls' => (int) env('FLABS_SPEND_RECENT_CALLS', 100),

    // How many days the Spend page charts.
    'chart_days' => (int) env('FLABS_SPEND_CHART_DAYS', 30),
];
