<?php

declare(strict_types=1);

/*
| The `map` benchmark (App\Lab\Map): a consumer page using the candidate
| fancy-map with Leaflet. The structural text is what App\Lab\Map\MapChecks
| checks; keep the two in step.
*/

return [[
    'slug' => 'map-consumer-v1',
    'title' => 'Map: themed pins, a controlled camera, markers, live tracking and server render',
    'brief' => 'A small React page shows an island map with made-up places through fancy-map and Leaflet, and owns the camera, the markers and the selection. A visitor pans, zooms, clicks, hovers and drags; the site switches theme; positions arrive live; the map is removed, brought back and given another provider; and the same map is rendered on a server and hydrated. Every tile is drawn on loopback and nothing else is requested. Leaflet is installed in the test\'s own project only. Not covered: the Google Maps provider (it needs Google\'s network and a key) and the agent-integrations map bridge (another package). A scripted zero-paid reference; no model.',
    'structural' => <<<'TXT'
Judged from facts read off the page (computed colours, positions inside the 800 x 480 px map, DOM handles, callbacks received). Positions are worked out by hand: at zoom 4, 11.25 degrees of longitude is 128 px.
- Native browser coverage saw fancy-map run, from the selected commit's packed bytes; otherwise the run is credited with nothing.
- One labelled map region marked data-fancy-map="leaflet"; exactly the eight tiles the view needs, each in its place; each marker's pin over its position with its id as data-map-marker-id, its icon and its label.
- Pins are #2563eb and white with no token set; follow --fancy-p-info-600 and --fancy-focus; prefer --fancy-map-pin, --fancy-map-pin-on and --fancy-map-pin-selected; keep a marker's own colour; and repaint light to dark in place, with no marker update.
- A drag and the zoom button report the new camera; the map follows a camera the consumer sets, after a drag, and a camera, a fit or a followed position that arrives while it is still zooming.
- A click on a pin reports its id and whole marker and rings that pin only; the consumer can move and clear the selection; a click on the background reports its position; a draggable pin reports where it was dropped; a new marker list changes exactly what it names; a pin's label shows on hover, also after it is changed.
- follow recentres on a moving marker, also in a burst; useGeolocationTrack reports position, accuracy and refusal, and stops on unmount; fitTo encloses its points once; the onReady handle drives the same camera.
- Markup in a label, icon or id stays text and runs nothing.
- Unmounting, also before the engine has loaded or in the middle of a zoom, leaves nothing on the page or listening; another provider, also before the first has loaded, ends in one working map.
- The ES module and the CommonJS build render an empty labelled placeholder with no window and no engine, and React hydrates it without a mismatch.
- No request left loopback, no error was logged, and the browser and servers closed.
TXT,
    'semantic' => 'A scripted page in a headless browser: no semantic verdict applies. The structural checks are the whole judgement.',
]];
