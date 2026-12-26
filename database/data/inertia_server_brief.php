<?php

declare(strict_types=1);

return [
    'slug' => 'fancy-inertia-server-v1',
    'title' => 'Inertia server: a real ASGI host and browser client',
    'brief' => 'Drive a real FastAPI application using the selected fancy-inertia-server package with the installed Inertia React client in a headless browser. Use independent HTTP observations as well as browser state. No model is called.',
    'structural' => 'First HTML load and a client visit render the expected page and props. The HTML title and embedded page JSON escape hostile text, and HTML and JSON responses vary on X-Inertia. Partial reloads return only the requested properties; partial headers on a plain request still produce the full page. Form errors reach the client as flat strings. PUT and DELETE redirects continue as GET. An old asset version is rejected before the handler and makes the client reload. back() uses a same-origin path and falls back for a foreign Referer or a different port on the same host. location() accepts documented destinations and refuses invalid targets on both Inertia and plain requests. HTTP observations are retained and independently judged before browser build or startup. All processes exit successfully, console diagnostics are clean, the loopback port closes, and measured request-time package code matches the selected commit and installed bytes.',
    'semantic' => 'A scripted zero-paid protocol test; structural observations are the whole judgement.',
];
