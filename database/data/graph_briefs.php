<?php

declare(strict_types=1);

/*
| The `graph` benchmark (App\Lab\Graph): every built-in fancy-graph view, 2D and
| 3D, mounted in a real browser through the candidate @particle-academy/fancy-graph
| as a consumer's frontend installs it, on the graph in lanes/graph/app/data.json.
| The structural text is what App\Lab\Graph\GraphChecks checks, step by step;
| keep the two in step.
*/

$structural = <<<'TXT'
A consumer's frontend renders the graph in lanes/graph/app/data.json (40 nodes of five types, 45 links) with every built-in view of the candidate @particle-academy/fancy-graph, installed as a consumer installs it with @particle-academy/fancy-3d-three at the version the candidate builds against, in a real headless browser.
- The run records the fancy-graph version it loaded, and the browser ran fancy-graph's and fancy-3d-three's own code.
- The package lists exactly four 2D presets (clustered, hierarchy, network, radial) and three 3D presets (cosmos, layered, network).
- Every preset mounts with its renderer and preset id on the root, counts 40 nodes and 45 links, says the theme it was given, paints that theme's background and draws over it.
- Every preset paints each of the five types in its own colour: read off the canvas at the nodes' centres, no two types within 12 degrees of hue.
- A real mouse click on node n4 selects it, and onSelectedChange reports n4 from the user.
- The selected node n7's label reads exactly its markup-looking text, as text: no element is created from it.
- neighbors(n4) lists its real input neighbours in input order, followed by any synthetic core neighbours flagged synthetic. stepFocus('next') reaches the first real neighbour, stepFocus('previous') then wraps to the last real neighbour, and data-fancy-graph-focused follows.
- In neighbourhood mode with n4 focused, n4 is labelled and nothing outside n4 and its neighbours is.
- In 2D, orbit() returns false and zoom(2) doubles the zoom; in 3D, orbit(0.3, 0) turns the camera 0.3 rad and zoom(2) halves its distance.
- Each preset lays the graph out in its own shape: the force network spreads its nodes, the 3D network uses depth, the radial view centres the selected node, the hierarchy puts each parent above its child, the clustered view makes one cluster per type, and the layered view puts each type on one plane.
- In the default cosmos, grouped data forms galaxies by default: one galaxy per input type, containing exactly its input members and one marked synthetic core with a finite position. Every real or synthetic system centre also resolves as a node with a finite position. The root and handle still count 40 input nodes and 45 input links, with the five synthetic cores and 40 synthetic gravity links counted separately. The augmented graph retains the input links in input order and marks synthetic galaxy gravity links separately. Cores never appear in search results, stepFocus or neighbourhood labels; the neighbours API exposes them only after the real input neighbours, flagged synthetic.
- With cosmos galaxies: false, no galaxy clusters are formed.
- With cosmos galaxies.by.field = type, one galaxy contains exactly the input members of each of the five types.
- Configured constellations expose Projects with exactly the project nodes, a visible text name and working selection. A recency comet lens on at, within 1d and fixed now twelve hours after n39, gives only n39 a positioned tail. Toggling each of the constellations and comets layers changes real canvas pixels; unchanged control frames remain identical.
- The other theme paints its own documented background (light #f8fafc, dark #0b1020).
- No page error and no console error.
TXT;

$semantic = 'A scripted browser session over a package\'s public API: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'graph-views-v1',
        'title' => 'fancy-graph: every built-in 2D and 3D view in a real browser, with picking, focus stepping, camera, labels, neighbourhood mode and both themes',
        'brief' => 'A consumer renders a small knowledge graph (people, projects, topics, places and events, linked as a tree with a few cross links) with fancy-graph, trying every built-in view: the force network, the radial and hierarchy views and the clustered-by-type view in 2D, and the 3D network, the cosmos and the layered view in 3D, each in the light and the dark theme. A person clicks a node to select it; a gamepad steps the focus along its links and orbits and zooms the camera; neighbourhood mode shows only the focus and its neighbours. Check every view renders the whole graph in its own shape, the interactions do exactly what the API says, labels stay text, and nothing errors.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
];
