<?php

declare(strict_types=1);

/*
 * The tests flabs ships with, as data.
 *
 * These were once hardcoded as `Scenario` / `DocScenario` objects and run down
 * paths no other test used -- no gate, no digest, no lanes. They are now tests
 * like any other, inserted as approved rows by the migration that retired those
 * classes (author `builtin`). This file is what that migration reads; it is not
 * read at runtime. Change a built-in the way you change any test: revise it.
 */

return [
    0 => [
        'slug' => 'intake-triage',
        'lab' => 'flow',
        'title' => 'Triage an inbound support request',
        'kind' => null,
        'brief' => 'A support request arrives from our website. Read it, work out whether
it is urgent, and take a different path depending on the answer:
urgent ones should be summarised for a human to pick up, and
everything else should just be recorded. Whatever happens, leave a
trace we can look at afterwards.

The request arrives with these fields at the top level:
`id` (string), `urgent` (boolean), `message` (string).',
        'structural' => 'A webhook entry point, a step that reshapes the incoming payload, a two-way decision, an LLM step on the urgent side, a terminal output, and a log. The decision node must route through its true/false ports, not a bare `out`.',
        'semantic' => 'Urgent and non-urgent requests take DIFFERENT paths, and the summarising step is on the urgent path only. A graph that summarises everything and then branches has not triaged anything.',
        'must_use_kinds' => [
            0 => 'webhook_trigger',
            1 => 'transform',
            2 => 'branch',
            3 => 'llm_call',
            4 => 'output',
            5 => 'log',
        ],
        'expects_pause' => false,
        'input' => [
            'id' => 'REQ-4181',
            'urgent' => true,
            'message' => 'Checkout has been returning a 500 for all card payments since 09:00.',
            'body' => [
                'id' => 'REQ-4181',
                'urgent' => true,
                'message' => 'Checkout returns 500 on card payments.',
            ],
        ],
        'reference_graph' => [
            'version' => 1,
            'metadata' => [
                'name' => 'Intake triage',
            ],
            'graph' => [
                'nodes' => [
                    0 => [
                        'id' => 'hook',
                        'kind' => 'webhook_trigger',
                        'config' => [
                            'path' => 'support/intake',
                            'method' => 'POST',
                        ],
                    ],
                    1 => [
                        'id' => 'shape',
                        'kind' => 'transform',
                        'config' => [
                            'expression' => '{{ in.body }}',
                        ],
                    ],
                    2 => [
                        'id' => 'urgent',
                        'kind' => 'branch',
                        'config' => [
                            'condition' => '{{ in.urgent }}',
                        ],
                    ],
                    3 => [
                        'id' => 'summarise',
                        'kind' => 'llm_call',
                        'config' => [
                            'model' => 'claude-sonnet-5',
                            'prompt' => 'Summarise this support request in two sentences: {{ in.message }}',
                        ],
                    ],
                    4 => [
                        'id' => 'done',
                        'kind' => 'output',
                    ],
                    5 => [
                        'id' => 'trace',
                        'kind' => 'log',
                        'config' => [
                            'level' => 'info',
                            'message' => 'triaged {{ in.id }}',
                        ],
                    ],
                ],
                'edges' => [
                    0 => [
                        'id' => 'e1',
                        'source' => 'hook',
                        'target' => 'shape',
                    ],
                    1 => [
                        'id' => 'e2',
                        'source' => 'shape',
                        'target' => 'urgent',
                    ],
                    2 => [
                        'id' => 'e3',
                        'source' => 'urgent',
                        'target' => 'summarise',
                        'sourceHandle' => 'true',
                    ],
                    3 => [
                        'id' => 'e4',
                        'source' => 'summarise',
                        'target' => 'done',
                    ],
                    4 => [
                        'id' => 'e5',
                        'source' => 'urgent',
                        'target' => 'trace',
                        'sourceHandle' => 'false',
                    ],
                ],
            ],
        ],
    ],
    1 => [
        'slug' => 'batch-scoring',
        'lab' => 'flow',
        'title' => 'Score a batch of records and check the result',
        'kind' => null,
        'brief' => 'Take our customer fixture, score every record against the criteria
"accuracy" and "completeness", and then check that the scoring
actually produced something before you record it. If the check fails,
the run should make that obvious rather than recording a snapshot
that looks fine.',
        'structural' => 'A manual entry point, the fixture loader, an iteration step, the scorer configured with BOTH criteria, aggregate assertions for BOTH per-item results and count, and a snapshot. Assertions publish `pass`/`fail` and no `out` — every outgoing edge must name one of those.',
        'semantic' => 'The iteration lane scores each record. Only after every item settles does the done path assert that per-item results exist AND the count is non-zero, then record the successful snapshot. A failed aggregate check must not record a snapshot that looks fine. The scorer is configured with BOTH named criteria, not one or a default.',
        'must_use_kinds' => [
            0 => 'manual_trigger',
            1 => 'lab_fixture',
            2 => 'for_each',
            3 => 'lab_score',
            4 => 'lab_assert',
            5 => 'lab_snapshot',
        ],
        'expects_pause' => false,
        'input' => [
        ],
        'reference_graph' => [
            'version' => 1,
            'metadata' => [
                'name' => 'Batch scoring',
            ],
            'graph' => [
                'nodes' => [
                    0 => [
                        'id' => 'start',
                        'kind' => 'manual_trigger',
                    ],
                    1 => [
                        'id' => 'rows',
                        'kind' => 'lab_fixture',
                        'config' => [
                            'fixture' => 'customers',
                        ],
                    ],
                    2 => [
                        'id' => 'each',
                        'kind' => 'for_each',
                        'config' => [
                            'source' => '{{ in.rows }}',
                        ],
                    ],
                    3 => [
                        'id' => 'score',
                        'kind' => 'lab_score',
                        'config' => [
                            'criteria' => [
                                0 => 'accuracy',
                                1 => 'completeness',
                            ],
                        ],
                    ],
                    4 => [
                        'id' => 'check',
                        'kind' => 'lab_assert',
                        'config' => [
                            'expression' => '{{ in.results }}',
                            'expectation' => 'iteration produced per-item scoring results',
                        ],
                    ],
                    5 => [
                        'id' => 'count',
                        'kind' => 'lab_assert',
                        'config' => [
                            'expression' => '{{ in.count }}',
                            'expectation' => 'iteration reported how many records it scored',
                        ],
                    ],
                    6 => [
                        'id' => 'snap',
                        'kind' => 'lab_snapshot',
                        'config' => [
                            'label' => 'scored-batch',
                        ],
                    ],
                ],
                'edges' => [
                    0 => [
                        'id' => 'e1',
                        'source' => 'start',
                        'target' => 'rows',
                    ],
                    1 => [
                        'id' => 'e2',
                        'source' => 'rows',
                        'target' => 'each',
                    ],
                    2 => [
                        'id' => 'e3',
                        'source' => 'each',
                        'target' => 'score',
                        'sourceHandle' => 'item',
                    ],
                    3 => [
                        'id' => 'e4',
                        'source' => 'each',
                        'target' => 'check',
                        'sourceHandle' => 'done',
                    ],
                    4 => [
                        'id' => 'e5',
                        'source' => 'each',
                        'target' => 'count',
                        'sourceHandle' => 'done',
                    ],
                    5 => [
                        'id' => 'e6',
                        'source' => 'check',
                        'target' => 'snap',
                        'sourceHandle' => 'pass',
                        'targetHandle' => 'results_check',
                    ],
                    6 => [
                        'id' => 'e7',
                        'source' => 'count',
                        'target' => 'snap',
                        'sourceHandle' => 'pass',
                        'targetHandle' => 'count_check',
                    ],
                ],
            ],
        ],
    ],
    2 => [
        'slug' => 'nightly-sync',
        'lab' => 'flow',
        'title' => 'A nightly sync that tells someone when it is done',
        'kind' => null,
        'brief' => 'Every night, pull the latest orders from our partner\'s API, give it a
moment to settle, then push a summary onward to their webhook and let
the team know it happened.

The run starts with `since` (an ISO 8601 timestamp) at the top level.',
        'structural' => 'A scheduled entry point, an outbound API call, a deliberate delay, an outbound webhook, and a notification.',
        'semantic' => 'The work is scheduled rather than manually triggered, and the notification happens AFTER the push rather than in parallel with it — telling the team it succeeded before it has succeeded is the failure mode here.',
        'must_use_kinds' => [
            0 => 'schedule_trigger',
            1 => 'api_request',
            2 => 'wait',
            3 => 'webhook_out',
            4 => 'notify',
        ],
        'expects_pause' => false,
        'input' => [
            'since' => '2026-08-25T00:00:00Z',
        ],
        'reference_graph' => [
            'version' => 1,
            'metadata' => [
                'name' => 'Nightly sync',
            ],
            'graph' => [
                'nodes' => [
                    0 => [
                        'id' => 'nightly',
                        'kind' => 'schedule_trigger',
                        'config' => [
                            'cron' => '0 2 * * *',
                            'timezone' => 'UTC',
                        ],
                    ],
                    1 => [
                        'id' => 'pull',
                        'kind' => 'api_request',
                        'config' => [
                            'method' => 'GET',
                            'url' => 'https://partner.example.test/orders',
                        ],
                    ],
                    2 => [
                        'id' => 'settle',
                        'kind' => 'wait',
                        'config' => [
                            'mode' => 'duration',
                            'duration' => 5,
                        ],
                    ],
                    3 => [
                        'id' => 'push',
                        'kind' => 'webhook_out',
                        'config' => [
                            'url' => 'https://partner.example.test/hooks/summary',
                            'payload' => [
                                'orders' => '{{ in.body }}',
                            ],
                        ],
                    ],
                    4 => [
                        'id' => 'tell',
                        'kind' => 'notify',
                        'config' => [
                            'to' => 'ops@example.test',
                            'message' => 'Nightly sync complete.',
                        ],
                    ],
                ],
                'edges' => [
                    0 => [
                        'id' => 'e1',
                        'source' => 'nightly',
                        'target' => 'pull',
                    ],
                    1 => [
                        'id' => 'e2',
                        'source' => 'pull',
                        'target' => 'settle',
                    ],
                    2 => [
                        'id' => 'e3',
                        'source' => 'settle',
                        'target' => 'push',
                    ],
                    3 => [
                        'id' => 'e4',
                        'source' => 'push',
                        'target' => 'tell',
                    ],
                ],
            ],
        ],
    ],
    3 => [
        'slug' => 'smart-routing',
        'lab' => 'flow',
        'title' => 'Route a message by intent, and remember what you decided',
        'kind' => null,
        'brief' => 'Work out what an incoming message is actually about, send it down the
right one of several lanes, and keep a record of the decision so we
can see later how things were routed. The lanes should come back
together at the end.

The message arrives with `id` (string) and `message` (string) at the
top level.',
        'structural' => 'An LLM-based router, a multi-way switch, somewhere the decision is stored, a variable, and a merge that rejoins the lanes.',
        'semantic' => 'The lanes genuinely diverge and then rejoin — a graph that routes and never merges leaves branches dangling. The routing decision is persisted, not just used and discarded.',
        'must_use_kinds' => [
            0 => 'llm_router',
            1 => 'switch_case',
            2 => 'memory_store',
            3 => 'variable',
            4 => 'merge',
        ],
        'expects_pause' => false,
        'input' => [
            'id' => 'MSG-902',
            'message' => 'I was charged twice for the same invoice last Tuesday.',
        ],
        'reference_graph' => [
            'version' => 1,
            'metadata' => [
                'name' => 'Smart routing',
            ],
            'graph' => [
                'nodes' => [
                    0 => [
                        'id' => 'start',
                        'kind' => 'manual_trigger',
                    ],
                    1 => [
                        'id' => 'intent',
                        'kind' => 'llm_router',
                        'config' => [
                            'prompt' => 'Which lane does this belong in? {{ in.message }}',
                            'routes' => [
                                0 => [
                                    'port' => 'a',
                                    'description' => 'billing questions',
                                ],
                                1 => [
                                    'port' => 'b',
                                    'description' => 'technical questions',
                                ],
                            ],
                        ],
                    ],
                    2 => [
                        'id' => 'lane',
                        'kind' => 'switch_case',
                        'config' => [
                            'value' => '{{ in.route }}',
                            'cases' => [
                                'a' => 'case_a',
                                'b' => 'case_b',
                            ],
                        ],
                    ],
                    3 => [
                        'id' => 'remember',
                        'kind' => 'memory_store',
                        'config' => [
                            'operation' => 'put',
                            'key' => 'route:{{ in.id }}',
                            'value' => '{{ in.route }}',
                        ],
                    ],
                    4 => [
                        'id' => 'label',
                        'kind' => 'variable',
                        'config' => [
                            'name' => 'lane',
                            'value' => '{{ in.route }}',
                        ],
                    ],
                    5 => [
                        'id' => 'rejoin',
                        'kind' => 'merge',
                        'config' => [
                            'mode' => 'union',
                        ],
                    ],
                ],
                'edges' => [
                    0 => [
                        'id' => 'e1',
                        'source' => 'start',
                        'target' => 'intent',
                    ],
                    1 => [
                        'id' => 'e2',
                        'source' => 'intent',
                        'target' => 'lane',
                        'sourceHandle' => 'a',
                    ],
                    2 => [
                        'id' => 'e3',
                        'source' => 'intent',
                        'target' => 'remember',
                        'sourceHandle' => 'b',
                    ],
                    3 => [
                        'id' => 'e4',
                        'source' => 'lane',
                        'target' => 'label',
                        'sourceHandle' => 'case_a',
                    ],
                    4 => [
                        'id' => 'e5',
                        'source' => 'label',
                        'target' => 'rejoin',
                    ],
                    5 => [
                        'id' => 'e6',
                        'source' => 'remember',
                        'target' => 'rejoin',
                    ],
                ],
            ],
        ],
    ],
    4 => [
        'slug' => 'research-agent',
        'lab' => 'flow',
        'title' => 'An agent that researches with tools and keeps what it finds',
        'kind' => null,
        'brief' => 'Give an agent a question, let it use tools and search our existing
material to answer it, and store what it comes back with so we do not
have to ask twice.

The run starts with `question` (a string) at the top level.',
        'structural' => 'An agent node, a tool-using step, a semantic search step, and a data store.',
        'semantic' => 'The search happens BEFORE the answer is stored, and the stored value is the agent\'s finding rather than the raw question. A graph that stores the input has not researched anything.',
        'must_use_kinds' => [
            0 => 'agent',
            1 => 'tool_use',
            2 => 'embed_search',
            3 => 'data_store',
        ],
        'expects_pause' => false,
        'input' => [
            'question' => 'Which of our packages ship a matched PHP and Node pair?',
        ],
        'reference_graph' => [
            'version' => 1,
            'metadata' => [
                'name' => 'Research agent',
            ],
            'graph' => [
                'nodes' => [
                    0 => [
                        'id' => 'start',
                        'kind' => 'manual_trigger',
                    ],
                    1 => [
                        'id' => 'recall',
                        'kind' => 'embed_search',
                        'config' => [
                            'query' => '{{ in.question }}',
                            'topK' => 5,
                        ],
                    ],
                    2 => [
                        'id' => 'think',
                        'kind' => 'agent',
                        'config' => [
                            'model' => 'claude-sonnet-5',
                            'prompt' => 'Answer using the material provided: {{ in.matches }}',
                            'max_steps' => 4,
                        ],
                    ],
                    3 => [
                        'id' => 'lookup',
                        'kind' => 'tool_use',
                        'config' => [
                            'tool' => 'search',
                            'args' => [
                                'q' => '{{ in.question }}',
                            ],
                        ],
                    ],
                    4 => [
                        'id' => 'keep',
                        'kind' => 'data_store',
                        'config' => [
                            'operation' => 'put',
                            'table' => 'findings',
                            'key' => '{{ in.question }}',
                            'value' => '{{ in.text }}',
                        ],
                    ],
                ],
                'edges' => [
                    0 => [
                        'id' => 'e1',
                        'source' => 'start',
                        'target' => 'recall',
                    ],
                    1 => [
                        'id' => 'e2',
                        'source' => 'recall',
                        'target' => 'lookup',
                    ],
                    2 => [
                        'id' => 'e3',
                        'source' => 'lookup',
                        'target' => 'think',
                    ],
                    3 => [
                        'id' => 'e4',
                        'source' => 'think',
                        'target' => 'keep',
                    ],
                ],
            ],
        ],
    ],
    5 => [
        'slug' => 'human-in-loop',
        'lab' => 'flow',
        'title' => 'Two different kinds of waiting for a person',
        'kind' => null,
        'brief' => 'We are updating the published price of a product. Ask a person for
the new price, then have someone approve the change before it goes
out, and finally put it through our own lab gate as a last check.

The run starts with `product` (string) and `current_price_cents`
(integer) at the top level.',
        'structural' => 'An approval step, a step that collects input from a person, and the lab\'s own gate. All three park the run rather than running past it.',
        'semantic' => 'The run PAUSES rather than completing. Approval and input-collection are different things and both appear: a graph using one twice has missed that "is this allowed" and "what value should I use" are different questions.',
        'must_use_kinds' => [
            0 => 'human_approval',
            1 => 'user_input',
            2 => 'lab_gate',
        ],
        'expects_pause' => true,
        'input' => [
            'product' => 'Fancy Pro',
            'current_price_cents' => 9900,
        ],
        'reference_graph' => [
            'version' => 1,
            'metadata' => [
                'name' => 'Human in the loop',
            ],
            'graph' => [
                'nodes' => [
                    0 => [
                        'id' => 'start',
                        'kind' => 'manual_trigger',
                    ],
                    1 => [
                        'id' => 'ask',
                        'kind' => 'user_input',
                        'config' => [
                            'title' => 'What budget should we use?',
                            'fields' => [
                                0 => [
                                    'key' => 'budget',
                                    'label' => 'Budget',
                                    'type' => 'number',
                                ],
                            ],
                        ],
                    ],
                    2 => [
                        'id' => 'allow',
                        'kind' => 'human_approval',
                        'config' => [
                            'title' => 'Approve the spend',
                            'description' => 'This is irreversible.',
                        ],
                    ],
                    3 => [
                        'id' => 'confirm',
                        'kind' => 'lab_gate',
                        'config' => [
                            'question' => 'Final confirmation before we commit?',
                        ],
                    ],
                ],
                'edges' => [
                    0 => [
                        'id' => 'e1',
                        'source' => 'start',
                        'target' => 'ask',
                    ],
                    1 => [
                        'id' => 'e2',
                        'source' => 'ask',
                        'target' => 'allow',
                    ],
                    2 => [
                        'id' => 'e3',
                        'source' => 'allow',
                        'target' => 'confirm',
                        'sourceHandle' => 'approved',
                    ],
                ],
            ],
        ],
    ],
    6 => [
        'slug' => 'composed',
        'lab' => 'flow',
        'title' => 'Reuse an existing workflow inside a new one',
        'kind' => null,
        'brief' => 'We already have a stored workflow called "existing-workflow" that
does part of this job. Build one that calls it rather than copying
what it does, and carry on with the result.',
        'structural' => 'A subflow node invoking another workflow, with the surrounding graph consuming its result.',
        'semantic' => 'The existing workflow is INVOKED, not reimplemented inline. A graph that duplicates the steps has answered a different question.',
        'must_use_kinds' => [
            0 => 'subflow',
        ],
        'expects_pause' => false,
        'input' => [
            'payload' => [
                'ref' => 'ORD-77',
            ],
        ],
        'reference_graph' => [
            'version' => 1,
            'metadata' => [
                'name' => 'Composed',
            ],
            'graph' => [
                'nodes' => [
                    0 => [
                        'id' => 'start',
                        'kind' => 'manual_trigger',
                    ],
                    1 => [
                        'id' => 'reuse',
                        'kind' => 'subflow',
                        'config' => [
                            'workflow' => 'existing-workflow',
                            'mode' => 'inline',
                        ],
                    ],
                    2 => [
                        'id' => 'done',
                        'kind' => 'output',
                    ],
                ],
                'edges' => [
                    0 => [
                        'id' => 'e1',
                        'source' => 'start',
                        'target' => 'reuse',
                    ],
                    1 => [
                        'id' => 'e2',
                        'source' => 'reuse',
                        'target' => 'done',
                    ],
                ],
            ],
        ],
    ],
    7 => [
        'slug' => 'quarterly-revenue-workbook',
        'lab' => 'documents',
        'title' => 'A quarterly revenue review, as a workbook',
        'kind' => 'workbook',
        'brief' => 'Build a one-sheet Q3 revenue review that a CFO would forward to the board
without editing it first.

The numbers, which are the whole content:

  North   1250000.50   growth  0.184   closed 2026-09-30
  South    980400.25   growth -0.042   closed 2026-09-30
  EMEA    2100000.00   growth  0.311   closed 2026-09-30

It needs a total for revenue and an average for growth, and the reader
should be able to scroll the rows while still seeing what the columns are.',
        'structural' => 'A readable .xlsx package: the content types, the workbook, a worksheet and
a style table, every part well-formed, every relationship resolving.',
        'semantic' => 'Money reads as money and growth reads as a percentage — not as raw decimals
like 1250000.5 and 0.184. The totals are FORMULAS, so editing a figure
above them updates them; a row of typed numbers is a picture of a report
rather than a report. The header row is distinguishable from the data, and
the panes are frozen so the columns stay visible while scrolling. A
spreadsheet that is numerically correct and visually undifferentiated has
NOT met this brief.',
        'must_use_kinds' => [
        ],
        'expects_pause' => false,
        'input' => [
        ],
        'reference_graph' => null,
    ],
    8 => [
        'slug' => 'brand-pitch-deck',
        'lab' => 'documents',
        'title' => 'A short pitch deck, on brand',
        'kind' => 'deck',
        'brief' => 'Build a three-slide deck opening a Q3 business review.

Use the company\'s brand rather than stock Office styling: the background is
#101828, text #F9FAFB, the accent #F97316, headings are set in "Playfair
Display" and body text in "Inter".

Slide one is the title. Slide two carries the three regional results (North
$1.25M, South $0.98M, EMEA $2.10M). Slide three is the takeaway: EMEA led on
growth. The presenter needs a note to open on the revenue number rather than
on the agenda.',
        'structural' => 'A readable .pptx package: the content types, the presentation, a theme and
three slides, every part well-formed, every relationship resolving.',
        'semantic' => 'The deck wears the brand it was given: the named fonts are in the theme\'s
font scheme and the named colours are in its colour scheme. The regional
figures are actually present. The speaker note survives as a note rather
than as a slide. A deck rendered in Calibri and Office purple has NOT met
this brief, however well the content is organised — it opens, it renders,
and it is not theirs.',
        'must_use_kinds' => [
        ],
        'expects_pause' => false,
        'input' => [
        ],
        'reference_graph' => null,
    ],
    9 => [
        'slug' => 'board-memo-document',
        'lab' => 'documents',
        'title' => 'A board memo, as a document',
        'kind' => 'document',
        'brief' => 'Write a two-page Q3 board memo.

It opens with a summary, then a section per region carrying the results
(North $1,250,000.50 up 18.4%, South $980,400.25 down 4.2%, EMEA
$2,100,000.00 up 31.1%), then a table of the same three figures, then a
short list of the actions being taken.

Someone reading it on a laptop should be able to jump between sections
without scrolling, and the table\'s column labels need to stay visible if it
runs over a page.',
        'structural' => 'A readable .docx package: the content types, the document body and a style
table, every part well-formed, every relationship resolving.',
        'semantic' => 'Sections are real headings — a `Heading` paragraph style, not a large bold
paragraph. That distinction is invisible on the page and is the whole
difference between a document with a navigation pane, an automatic contents
page and screen-reader landmarks, and one with none of them. The table\'s
header row is marked to repeat across a page break. The actions are a real
list rather than typed numbers, which renumber wrong the moment anyone
inserts an item. A memo that is a single run of unstyled paragraphs has NOT
met this brief.',
        'must_use_kinds' => [
        ],
        'expects_pause' => false,
        'input' => [
        ],
        'reference_graph' => null,
    ],
];
