<?php

declare(strict_types=1);

/*
 * The wider document briefs: three per kind, each carrying REAL content.
 *
 * The three built-in briefs are short and share one data set (three regions),
 * so a skill tuned on them can learn the brief instead of the craft. These
 * differ in purpose, length and audience, and each states its numbers in
 * full, so a reviewer can check every figure against the source.
 *
 * Inserted by 2026_10_19_100000_add_wider_document_briefs.php as approved
 * built-ins, the way builtin_tests.php is.
 */

return [
    [
        'slug' => 'saas-metrics-workbook',
        'kind' => 'workbook',
        'title' => 'SaaS metrics for a year, as a workbook',
        'brief' => <<<'TXT'
Build a workbook the head of finance at a SaaS company sends to the board each
quarter: twelve months of subscription metrics for fiscal 2026 (Jan-Dec), in USD.

Month  New MRR  Expansion  Churned MRR  Customers at month end
Jan    18,400    4,200      6,100        412
Feb    21,900    3,800      5,400        431
Mar    24,300    5,100      7,900        447
Apr    19,800    4,600      6,300        459
May    26,700    6,200      5,800        480
Jun    28,100    5,900      8,400        496
Jul    22,500    4,400      7,100        505
Aug    25,900    6,800      6,600        521
Sep    31,200    7,300      9,200        540
Oct    29,400    6,900      7,700        556
Nov    33,800    8,100      8,300        577
Dec    36,500    9,400      9,900        598

Opening MRR on 1 January was 412,000. The board wants ending MRR for each month,
net new MRR, the monthly churn rate (churned MRR over opening MRR), and ARR at
year end, with the year's totals. They also want to see the MRR trend at a glance.
TXT,
        'structural' => 'A readable .xlsx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
Ending MRR chains month to month by FORMULA (opening + new + expansion - churned,
each month opening on the previous month's end), so changing one month's figure
flows through the rest of the year; typed results fail this brief. Money is money,
rates are percentages, the year totals are formulas, and the header stays visible
while scrolling. The trend is visible without reading twelve numbers (a line chart
of ending MRR, or an equivalent). Dec ending MRR must be 714,500 and ARR 8,574,000;
a workbook whose figures do not reconcile to those has NOT met this brief.
TXT,
    ],
    [
        'slug' => 'budget-vs-actual-workbook',
        'kind' => 'workbook',
        'title' => 'Budget against actual by department, as a workbook',
        'brief' => <<<'TXT'
Build the H1 2026 budget-versus-actual sheet an operations director reviews with
department heads. Figures are in GBP.

Department          Budget     Actual
Engineering         1,840,000  1,912,450
Sales                 960,000    901,300
Marketing             620,000    688,900
Customer Success      410,000    398,200
Finance & Legal       285,000    279,650
People                190,000    214,800
Facilities            340,000    336,100
IT & Security         255,000    261,750

Each department needs its variance in money and as a percentage of budget, and
anything more than 5% over budget must stand out so nobody misses it. Give totals,
and say in one line where the overspend is concentrated.
TXT,
        'structural' => 'A readable .xlsx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
Variances and totals are FORMULAS. Over-budget lines beyond 5% (Marketing at 11.1%
and People at 13.1%) are visibly flagged, and an under-budget line is not styled as
a problem. Currency reads as pounds, percentages as percentages, and the header
stays visible. Total budget 4,900,000 and total actual 4,993,150 (1.9% over). The
one-line finding names where the overspend is; a sheet that only lists numbers has
NOT met this brief.
TXT,
    ],
    [
        'slug' => 'sales-pipeline-workbook',
        'kind' => 'workbook',
        'title' => 'A weighted sales pipeline, as a workbook',
        'brief' => <<<'TXT'
Build the Q4 2026 pipeline review a VP of Sales takes into the forecast call. USD.

Deal                    Owner     Stage          Amount    Close date
Northwind renewal       Priya     Commit           84,000   2026-11-14
Contoso platform        Marcus    Proposal        212,000   2026-12-05
Fabrikam expansion      Priya     Negotiation     146,500   2026-11-28
Adventure Works pilot   Lena      Discovery        38,000   2026-12-19
Tailspin multi-year     Marcus    Commit          301,000   2026-12-12
Wingtip analytics       Lena      Proposal         97,250   2026-12-01
Litware migration       Diego     Negotiation     176,800   2026-12-15
Proseware add-on        Diego     Discovery        22,400   2026-12-22

Stage probabilities: Discovery 10%, Proposal 40%, Negotiation 70%, Commit 90%.
The call needs each deal's weighted value, the weighted total, and the pipeline by
stage, and the probabilities must be editable in one place.
TXT,
        'structural' => 'A readable .xlsx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
The stage probabilities live in ONE labelled input block and every weighted value
is a FORMULA that looks its probability up from there, so editing a probability
updates the forecast; probabilities typed into each row fail this brief. The
weighted total is 702,550 against a pipeline of 1,077,950. Dates read as dates and
money as money. A by-stage summary exists (a small table, a chart, or both).
TXT,
    ],
    [
        'slug' => 'investor-update-deck',
        'kind' => 'deck',
        'title' => 'A quarterly investor update, as a deck',
        'brief' => <<<'TXT'
Build a six-slide Q3 2026 investor update for Lumen Health, a seed-stage company.

1. Title: "Lumen Health -- Q3 2026 investor update", October 2026.
2. Headline: ARR reached $1.84M (up from $1.21M in Q2, +52% QoQ); 37 clinics live.
3. Metrics: net revenue retention 118%, gross margin 71%, monthly burn $310K,
   runway 22 months.
4. What went well: two hospital-network pilots signed (Riverside, Halcyon); the
   scheduling module shipped; median clinic onboarding fell from 19 days to 8.
5. What did not: one enterprise deal (Meridian, $240K ARR) slipped to Q1; hiring a
   VP Engineering is taking longer than planned.
6. The ask: introductions to hospital-network CIOs; candidates for VP Engineering.

The investors read it on a phone as often as on a screen.
TXT,
        'structural' => 'A readable .pptx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
Six slides in the given order, each with a title that states its point. Every
number is exactly as given. The metrics are big enough to read on a phone (no body
text under about 18pt equivalent). Nothing overlaps, runs off a slide, or is cut
off. The bad news is stated as plainly as the good. A deck of bullet lists in
default styling has NOT met this brief.
TXT,
    ],
    [
        'slug' => 'product-launch-deck',
        'kind' => 'deck',
        'title' => 'An internal product launch plan, as a deck',
        'brief' => <<<'TXT'
Build a five-slide internal launch plan for "Ledger Sync", a bookkeeping
integration launching on 3 March 2027.

1. Title and launch date.
2. Why it matters: 41% of churned customers in 2026 cited manual reconciliation;
   Ledger Sync automates it for Xero and QuickBooks.
3. Timeline: beta closes 31 Jan; pricing final 7 Feb; sales enablement 17 Feb;
   docs and help centre live 24 Feb; launch 3 Mar; first review 31 Mar.
4. Owners: Product -- Amara Osei; Marketing -- Tom Reyes; Sales -- Jun Park;
   Support -- Fatima Haddad.
5. Success at 90 days: 600 connected accounts, churn from reconciliation below 20%,
   support tickets per account under 0.3.

Use a clean, light style; the audience is every team in the company.
TXT,
        'structural' => 'A readable .pptx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
Five slides in order. The timeline reads as a timeline (dates in sequence, visibly
spaced or connected), not a bullet list. Owners are paired with their area at a
glance. The three success measures are each stated with their number. Every date
and figure is exactly as given; no element overlaps another or leaves the slide.
TXT,
    ],
    [
        'slug' => 'ops-review-deck',
        'kind' => 'deck',
        'title' => 'A monthly operations review, as a deck',
        'brief' => <<<'TXT'
Build a four-slide September 2026 operations review for a regional logistics firm.

KPIs (target in brackets): on-time delivery 94.2% (95%), damage rate 0.6% (under
0.8%), cost per parcel GBP 3.18 (GBP 3.25), driver retention 88% (90%).

Depots, on-time delivery: Leeds 96.1%, Bristol 95.4%, Glasgow 93.8%, Norwich 90.7%.
Norwich missed because two vans were off the road for 9 days.

Actions: lease two replacement vans for Norwich by 10 Oct; route-planning trial in
Glasgow from 14 Oct; retention interviews with all drivers leaving in Q4.

Slides: a title, the KPI scorecard against target, the depot comparison, the actions.
TXT,
        'structural' => 'A readable .pptx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
The scorecard shows each KPI against its target and makes the two misses (on-time
delivery and driver retention) distinguishable from the two hits. The depot slide
lets a reader see Norwich is the outlier without reading four numbers, and gives
the reason. Figures exactly as given; nothing overlaps or leaves a slide.
TXT,
    ],
    [
        'slug' => 'incident-postmortem-document',
        'kind' => 'document',
        'title' => 'An incident postmortem, as a document',
        'brief' => <<<'TXT'
Write the blameless postmortem for incident INC-2291: checkout failures on
14 October 2026.

Timeline (UTC): 13:02 deploy of payments-api v4.18.0; 13:09 error rate on checkout
rises to 23%; 13:14 on-call paged; 13:21 incident declared, SEV-2; 13:38 cause
identified as a connection-pool limit lowered from 200 to 20 in the new config;
13:44 rollback started; 13:51 rollback complete, error rate back under 0.5%;
14:30 incident closed.

Impact: 49 minutes of degraded checkout; 3,412 failed payment attempts; an
estimated GBP 186,000 in delayed (not lost) orders; no data was lost.

Root cause: a configuration default changed in a shared library upgrade and the
service's own setting was not pinned. Contributing: the canary stage checked
latency but not error rate.

Actions, each with an owner and due date: pin pool size in service config (Ana
Ruiz, 21 Oct); add error-rate gate to canary (Ben Cole, 4 Nov); alert on pool
saturation (Ana Ruiz, 28 Oct); document library-upgrade review step (Kai Wong,
11 Nov).
TXT,
        'structural' => 'A readable .docx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
Real headings for summary, impact, timeline, root cause and actions. The timeline
and the actions are TABLES (time and event; action, owner, due date) with a header
row that repeats across a page break. Every time, count and amount is exactly as
given. The tone is blameless: no individual is blamed for the cause. A postmortem
written as continuous prose with no tables has NOT met this brief.
TXT,
    ],
    [
        'slug' => 'consulting-proposal-document',
        'kind' => 'document',
        'title' => 'A consulting proposal with pricing, as a document',
        'brief' => <<<'TXT'
Write a proposal from Harbor & Pike Consulting to Greystone Foods for a supply-chain
data platform assessment, dated 19 October 2026, valid for 30 days.

Scope, in three phases: Discovery (3 weeks) -- stakeholder interviews and a systems
inventory; Assessment (4 weeks) -- data-quality audit of the ERP and WMS, and a gap
analysis; Roadmap (2 weeks) -- a prioritised 18-month plan with costed options.

Team: Elena Marsh (engagement lead, 2 days a week), Raj Patel (data architect, full
time), Sophie Lin (analyst, full time).

Fees (USD): Discovery 42,000; Assessment 68,500; Roadmap 31,000; total 141,500,
plus expenses capped at 6% of fees. Payment: 30% on signature, the rest on each
phase's acceptance. Out of scope: implementation, licences, and data migration.
TXT,
        'structural' => 'A readable .docx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
Opens with who it is from, to whom, the date and the validity. Real headings. The
fees are a TABLE whose total equals the sum of the phases (141,500) and whose
expense cap is stated (8,490 at 6%). Phases read as a sequence with durations
(9 weeks in total). Out-of-scope items are explicit. A proposal a client could not
sign off from without asking a question has NOT met this brief.
TXT,
    ],
    [
        'slug' => 'remote-work-policy-document',
        'kind' => 'document',
        'title' => 'A remote-work policy, as a document',
        'brief' => <<<'TXT'
Write the company remote-work policy for Orbit Analytics (version 2.0, effective
1 January 2027, owner: People team, review annually).

It covers: who is eligible (everyone past probation, which is 3 months; roles that
need on-site equipment are excluded); core hours (10:00-15:00 in the employee's
contracted time zone); office days (at least 6 per month for anyone within 50 km of
an office); equipment (a one-off GBP 600 home-office allowance, plus a laptop and
monitor from IT); security (company devices only, VPN for internal systems, no
public Wi-Fi without the VPN); working abroad (up to 20 working days a year, approved
in advance by the line manager and People); and how to raise a concern.

Staff look things up in it rather than reading it end to end.
TXT,
        'structural' => 'A readable .docx package, every part well-formed, every relationship resolving.',
        'semantic' => <<<'TXT'
Numbered sections with real headings, so a reader can cite "section 4" and jump to
it. The version, effective date, owner and review cycle sit in a document-control
block at the top. Rules that are lists (security, eligibility exclusions) are real
lists. Every number is exactly as given. A policy that is one long block of prose
has NOT met this brief.
TXT,
    ],
];
