<?php

declare(strict_types=1);

return [
    'slug' => 'fancy-inertia-server-js-v1',
    'title' => 'Inertia server for Node: a real node:http host and browser client',
    'brief' => 'Drive a real Node HTTP application using the selected @particle-academy/fancy-inertia-server package with the installed Inertia React client in a headless browser. The application serves through the package\'s Fetch core over node:http. Use independent HTTP observations as well as browser state. No model is called. Not covered: the Express and Fastify shims, because neither framework is a lab dependency, and the CommonJS build, asset tags and manifest version, shared props, error bags, rescued props and history encryption.',
    'structural' => 'Everything the Python package\'s protocol test requires holds here too: first load and visits, escaping, Vary, partial reloads, flat form errors, redirects after PUT and DELETE, a stale version refused before the handler, back() and location(). '
        .'In addition, optional props are sent and computed only when asked for. Always props are on every answer. Deferred props are announced, not computed, on the first page, and the client then fetches each group in a request of its own. Merge props add to the list the client has and update matching items, until a reset. Deep merge props merge at every depth. A once prop is not computed or sent again to a client that has it, and the client keeps its value on the next page. Scroll props carry their page numbers, and the client\'s InfiniteScroll joins the previous and next pages in order. By default an old build, or a client that names no version, gets a 409 with the location and the current version, and a write is not refused. '
        .'HTTP observations are retained and independently judged before browser build or startup. All processes exit successfully, console diagnostics are clean, the loopback port closes, and the package functions that ran while requests were served match the selected commit and installed bytes.',
    'semantic' => 'A scripted zero-paid protocol test; structural observations are the whole judgement.',
];
