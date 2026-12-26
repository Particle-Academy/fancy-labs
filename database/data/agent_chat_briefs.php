<?php

declare(strict_types=1);

/*
 * Briefs for the `agent-chat` benchmark (App\Lab\AgentChat\AgentChatRunner).
 *
 * The use case the agent chat framework's packages exist for (CC-fancy-0042): a
 * person and an agent share one chat surface, the agent streams its work into
 * it, and only the person decides. A Laravel host (the starter kit with
 * particle-academy/fancy-chat-php and particle-academy/fancy-chat-prism-php)
 * runs a browser app built with @particle-academy/fancy-chat-ui and
 * @particle-academy/fancy-chat-js, in a headless browser.
 *
 * Zero paid: no model is called. The agent is a SCRIPTED Prism Harness session
 * (a real Harness Session subclass yielding real g282.1 RunSteps and real run
 * events, with only the model replaced), behind the real HarnessBackend, and
 * for the question form fancy-chat-php's own scripted NullBackend. The one lane
 * is the scripted reference `agent-chat-v1`, run with --review-policy=checks.
 * The words are what is approved, and they are written before anything runs.
 */

$structural = <<<'TXT'
Every scenario runs in a real headless browser against a real Laravel host (the starter kit with particle-academy/fancy-chat-php and particle-academy/fancy-chat-prism-php, turns run by a real queue worker), on a browser app built with @particle-academy/fancy-chat-ui and @particle-academy/fancy-chat-js. The agent is scripted: a Prism Harness session that yields real g282.1 RunSteps and run events (only the model is replaced) behind fancy-chat-prism-php's HarnessBackend, and fancy-chat-php's NullBackend for the question. No model is called. It is judged from what the page showed, what the server answered and logged, and what the host's listeners recorded.
- streamed turn in order: a turn of thinking, a tool call, its result and an assistant reply renders in that order (thinking row, tool row, reply), the tool row shows the tool's output inline once expanded, the event log holds them in the same order, and the turn completes.
- resumable replay: the page disconnects mid-turn, the turn goes on without it, and on reconnect the client asks for the events after the last seq it applied (not from 0), receives every missed event exactly once with no gap, and shows the whole reply; the SSE route resumed from Last-Event-ID replays exactly the events after it, numbered without a gap.
- approval card, human only: the parked approval renders as a card; a decision from an agent actor is refused 403, even when the request body names a human, and leaves the approval pending; the human's click decides it, the decider recorded is that human, Harness resumes with that human as the actor, and the turn completes.
- question form: a scripted question renders as a form whose Answer stays disabled until its required field is filled; an agent actor's answer is refused 403; the human's answer is accepted, reaches the backend on resume, and the turn completes.
- undo window: an action opens two undo windows shown with their time remaining; the human reverts one inside its window and the host's revert runs exactly once; an agent actor's revert is refused 403; a revert after the deadline is refused 409 undo.expired; committing runs the host's commit exactly once for the expired window (a second commit pass commits nothing), and neither window both reverts and commits.
- retry re-sends the original input: a turn that fails shows Retry; clicking it posts the retry of THAT turn, the agent receives the original message's text again, and the new turn completes.
- a non-success finish settles as failed: a root run that finishes with `length` settles the turn failed with reason output_limit, its partial text stays visible, and the page shows the failure.
- an approval is not published before the park: while the run that raised an approval is still streaming, the approval is in no snapshot, a human decision on its id is refused 404 approval.unknown, and no card shows; once the stream ends, ChatTurnParking fires before the approval is published, and the approval is published before the park.
- a decision made pre-park resumes: an approval decided by the human after it is published but before the turn parks is kept, and the turn resumes on its own the moment it parks, with that decision, exactly once, and completes with no second human action.
- a collapsed timeline still shows failure text: once a run with one ok and one failed tool settles, its activity timeline collapses to a summary naming 2 tool calls and 1 failed, the failed tool's failure text is visible without expanding, and the ok tool's output is not.
- ChatTurnSettled fires once: across every thread, each settled turn fired ChatTurnSettled exactly once with the outcome and reason it settled with, a turn still parked fired none, and a second settle of a settled turn fires nothing.
- safe markup: an image part whose ref is protocol-relative (//host) or backslash-relative is refused and shows its alt text, while a same-origin image renders (the check's control); script, iframe and event-handler markup the agent writes is stripped, no javascript: link survives, nothing it carried ran, and the browser made no request to the foreign host; the reply's own markdown (bold) still renders.
- knowledge bridge: fancy-chat-prism-php's KnowledgeBridge, over a prism-graph store the lab seeds, answers sources, search and facts as g282.1 listings scoped by the host to the signed-in human; another owner's data never appears even when the request names that owner; with no actor it answers 403; the knowledge explorer shows the human's hits; and a listing carrying an unknown contract version is refused by the explorer, which names the version and shows none of its data.
- the run records the commit of each agent chat package it loaded.
TXT;

return [
    [
        'slug' => 'agent-chat-laravel-v1',
        'backend' => 'laravel',
        'title' => 'Agent chat: a scripted agent streams, asks and waits on a human, in a real browser over Laravel',
        'brief' => 'Run the agent chat framework end to end: a Laravel host with fancy-chat-php and fancy-chat-prism-php, a browser app built with fancy-chat-ui and fancy-chat-js, and a scripted Prism Harness agent that makes no model call. Stream a turn, replay it across a disconnect, park on approvals and a question that only a human can decide, open undo windows, retry a failed turn, settle a length finish as failed, hold approvals until the park, resume on an early decision, collapse a timeline, render agent markup safely, and serve the knowledge explorer through the bridge.',
        'structural' => $structural,
        'semantic' => 'None: a scripted browser and a scripted agent. The structural checks are the whole judgement.',
    ],
];
