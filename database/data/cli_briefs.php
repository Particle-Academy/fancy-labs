<?php

declare(strict_types=1);

/*
 * Briefs for the `cli` benchmark (App\Lab\Cli\CliRunner).
 *
 * The use case fancy-cli exists for: a consumer vendors Fancy component and
 * node source into their own project with `npx fancy-cli add`, and the project
 * builds. The candidate CLI, packed from its commit, runs in a scratch Vite +
 * React project against a loopback registry served from the committed snapshot
 * lanes/cli/registry (lanes/cli/driver.mjs). Zero paid: no model is called, so
 * the one lane is the scripted reference `cli-v1`, run with
 * --review-policy=checks.
 *
 * The words are what is approved, and they are written before anything runs.
 */

$structural = <<<'TXT'
Every step runs the candidate CLI (the file its packed tarball installed) in a scratch Vite + React project, and is judged from what the CLI printed beside what the registry snapshot and the disk say.
- `--help` names the Fancy Dev Kit, and `--version` prints the candidate's own version.
- `init --yes` writes a readable fancy.json with a components directory.
- `add` for a simple component (skip-link), one whose closure shares lib files (select), one with npm dependencies (button) and a media Channel component (channel-guide), in that order on one project: each exits 0; every file of the item's whole registryDependencies closure is on disk with the registry's bytes; the files it lists as written are exactly the closure files that were not on disk before the call, the count it prints agrees with its list, and the files it lists as skipped are exactly the ones that were, each once; a skipped file is unchanged; the install command it prints names exactly the closure's npm dependencies, and none is printed when there are none.
- `add node ui_effect --backend js` vendors exactly the node's ui and js files, with the registry's bytes, and no PHP file.
- a re-run of an add over a locally edited file keeps the edit, writes nothing and says so; the same add with --overwrite restores the registry's bytes and lists every file as written.
- an unknown slug exits non-zero, names the slug, says it was not found, prints no stack trace and changes no file.
- the project, with an entry that imports every vendored component and the node, builds with Vite, and the bundle holds each of them.
- the run records the commit of the fancy-cli it ran, read back from the installed tarball's integrity.
TXT;

$semantic = 'A scripted CLI run: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'cli-vendor-v1',
        'title' => 'fancy-cli: vendor components and a flow node into a Vite + React app, and build it',
        'brief' => 'A consumer vendors Fancy source with fancy-cli into a scratch Vite + React project: init, then add a simple component, one with shared lib files, one with npm dependencies, a media Channel component and a flow node, from a loopback registry. Check the files land with the registry\'s bytes, the summary counts and the install command are right, a local edit survives a re-run and --overwrite restores it, an unknown slug fails cleanly, and the app builds from what was vendored.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
];
