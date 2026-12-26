<?php

declare(strict_types=1);

/*
 * Briefs for the `human-plus-copilot` benchmark
 * (.ai/plans/lab-full-kit-site-benchmark.md, section 6).
 *
 * An MCP client drives a kit site's surfaces through agent-integrations
 * bridges, over the package's own relay (`@particle-academy/agent-integrations/
 * relay-server`), into the browser page that mounts the bridges, which is how a
 * consumer's external agent reaches a page. The client is the lab's scripted
 * client (lanes/node/kit-site/copilot.mjs), not a model: zero paid.
 *
 * Each brief names a `-kit-v1` brief whose committed reference site is served,
 * the `page` the client drives, the `bridges` the host mounts on it
 * (resources/kit-site/host/resources/js/kit/copilot.ts), and its `steps`.
 *
 * A step is ONE of:
 * - `call`: a tool (or `tools/list`) with `args`. `ok` (default true) is whether
 *   the result must succeed. `result` maps a dotted path in the result's
 *   structuredContent to the value it must hold (`a.*.b` collects a list).
 *   `tools` lists tool names `tools/list` must include.
 * - `human`: what a person does in the page (`click` a selector, `press` a key),
 *   so the next call can show the agent sees it.
 * and checks some of:
 * - `activity`: null means NO AgentActivity may fire; a target
 *   (`kind`, `elementId`) means one must, seen both by the client (the relay's
 *   `notifications/agent_activity`) and in the page's own activity stream.
 * - `dom`: selectors on the rendered page, each with `attr` + `equals`, or `count`.
 *
 * Adding a bridge: add it to CopilotBriefs::BRIDGES, mount it in copilot.ts,
 * write a brief. Nothing else in the runner is per-bridge.
 */

$post = '[data-kit-reaction-content="post-winter-layering"] [data-react-fancy-content-reaction]';
$priya = '[data-kit-reaction-content="comment-priya"] [data-react-fancy-content-reaction]';
$postActivity = ['kind' => 'reaction', 'elementId' => 'post-winter-layering'];
$priyaActivity = ['kind' => 'reaction', 'elementId' => 'comment-priya'];

return [
    [
        'slug' => 'copilot-content-reaction-v1',
        'title' => 'Human+ copilot: an agent reacts to a post and a comment over MCP',
        'brief' => <<<'TXT'
An agent connected to a community blog over MCP reacts to what it reads, through
the same reaction controls the readers use. On the post "Layering for winter walks"
it lists what it can react to, reads the post's reactions, adds Insightful, then
sets its reactions on the post to Love and Insightful. On Priya Shah's comment,
where a reader has one reaction, it reacts Like and then changes it to Funny. A
reader then removes Love from the post in the page, and the agent sees that.

Every reaction the agent makes shows on the page as the reader would see it, with
the counts updated, and is announced as agent activity. A reaction the control
cannot take (two on a comment, or one that does not exist) is refused, changes
nothing and announces nothing.
TXT,
        'structural' => 'The page loads with no page error, no console error and no request outside the site and its relay; the client connects through the relay and every step passes: each call succeeds or is refused as stated, its result holds the stated values, the rendered reaction controls show the stated state, and agent activity fires exactly where stated.',
        'semantic' => 'An agent reads and changes reactions only through the bridge, never by opening the picker; the page and the agent agree on the state after every write, from either side.',
        'site' => 'community-blog-kit-v1',
        'page' => '/posts/winter-layering',
        'bridges' => ['content-reaction'],
        'steps' => [
            ['call' => 'tools/list', 'tools' => ['reaction_list', 'reaction_read', 'reaction_toggle', 'reaction_set']],
            ['call' => 'reaction_list', 'args' => [], 'result' => ['contents.*.id' => ['post-winter-layering', 'comment-priya', 'comment-tom']], 'activity' => null],
            ['call' => 'reaction_read', 'args' => ['content' => 'post-winter-layering'],
                'result' => ['value' => [], 'mode' => 'multi', 'counts.like' => 18, 'counts.insightful' => 7], 'activity' => null],
            ['call' => 'reaction_toggle', 'args' => ['content' => 'post-winter-layering', 'key' => 'insightful'],
                'result' => ['on' => true, 'value' => ['insightful']], 'activity' => $postActivity,
                'dom' => [
                    ['selector' => $post, 'attr' => 'data-value', 'equals' => 'insightful'],
                    ['selector' => $post.' [data-react-fancy-content-reaction-chip][data-reaction-key="insightful"][data-mine="true"]', 'count' => 1],
                    // The count the reader sees includes the agent's reaction: 7 others + 1.
                    ['selector' => $post.' [data-react-fancy-content-reaction-trigger]', 'attr' => 'aria-label', 'contains' => 'Insightful 8'],
                ]],
            ['call' => 'reaction_set', 'args' => ['content' => 'post-winter-layering', 'value' => ['love', 'insightful']],
                'result' => ['changed' => true, 'value' => ['love', 'insightful']], 'activity' => $postActivity,
                'dom' => [
                    ['selector' => $post, 'attr' => 'data-value', 'equals' => 'love,insightful'],
                    ['selector' => $post.' [data-react-fancy-content-reaction-trigger]', 'attr' => 'aria-label', 'contains' => 'Love 5'],
                ]],
            // A write that changes nothing is not activity.
            ['call' => 'reaction_set', 'args' => ['content' => 'post-winter-layering', 'value' => ['love', 'insightful']],
                'result' => ['changed' => false], 'activity' => null,
                'dom' => [['selector' => $post, 'attr' => 'data-value', 'equals' => 'love,insightful']]],
            // Single mode takes at most one: refused, nothing changes, nothing is announced.
            ['call' => 'reaction_set', 'args' => ['content' => 'comment-priya', 'value' => ['like', 'funny']], 'ok' => false, 'activity' => null,
                'dom' => [['selector' => $priya, 'attr' => 'data-value', 'equals' => '']]],
            ['call' => 'reaction_toggle', 'args' => ['content' => 'comment-priya', 'key' => 'like'],
                'result' => ['on' => true, 'value' => ['like']], 'activity' => $priyaActivity,
                'dom' => [
                    ['selector' => $priya, 'attr' => 'data-value', 'equals' => 'like'],
                    ['selector' => $priya.' [data-react-fancy-content-reaction-trigger]', 'attr' => 'aria-label', 'contains' => 'Like 4'],
                ]],
            ['call' => 'reaction_toggle', 'args' => ['content' => 'comment-priya', 'key' => 'funny'],
                'result' => ['on' => true, 'value' => ['funny']], 'activity' => $priyaActivity,
                'dom' => [['selector' => $priya, 'attr' => 'data-value', 'equals' => 'funny']]],
            ['call' => 'reaction_toggle', 'args' => ['content' => 'comment-priya', 'key' => 'shrug'], 'ok' => false, 'activity' => null,
                'dom' => [['selector' => $priya, 'attr' => 'data-value', 'equals' => 'funny']]],
            // The reader takes control: removes Love in the picker, closes it.
            ['human' => [
                ['click' => $post.' [data-react-fancy-content-reaction-trigger]'],
                ['click' => '[data-react-fancy-content-reaction-menu] [data-reaction-key="love"]'],
                ['press' => 'Escape'],
            ], 'dom' => [['selector' => $post, 'attr' => 'data-value', 'equals' => 'insightful'], ['selector' => '[data-react-fancy-content-reaction-menu]', 'count' => 0]]],
            ['call' => 'reaction_read', 'args' => ['content' => 'post-winter-layering'], 'result' => ['value' => ['insightful'], 'counts.love' => 4], 'activity' => null],
        ],
    ],
];
