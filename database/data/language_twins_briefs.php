<?php

declare(strict_types=1);

/*
 * The `language-twins` tests, one per family, so one family failing does not
 * block another's release. The cases themselves are committed in
 * lanes/language-twins/<family>/{input,expected}.json.
 */
$semantic = 'Not applicable: scripted drivers over committed cases, with no semantic verdict and no paid judge.';
$structural = 'PASS only when every case has the expected answer in every language that has it, including the documented refusals and the documented differences, and when the package files that ran are proven to be the installed candidate\'s. '
    .'The expected answers were worked out by hand from the documentation and the formats\' own rules, so languages that agree on a wrong answer still FAIL. '
    .'A language that did not run, a case that was not answered, and an answer nobody asked for each FAIL.';

$brief = static fn (string $family, string $title, string $packages, string $job): array => [
    'slug' => "language-twins-{$family}-v1",
    'family' => $family,
    'title' => $title,
    'brief' => "Do the same small job through the public API of {$packages}, each in its own runtime as a consumer would use it, and hold every one to the same expected answers.\n\n{$job}\n\n"
        .'The originals run at their newest release unless a candidate is installed. Nothing is fetched while the drivers run, and no model is called.',
    'structural' => $structural,
    'semantic' => $semantic,
];

return [
    $brief('x-files', 'Well-known files: the same robots.txt, security.txt, llms.txt and sitemap in PHP, Node and Python',
        'fancy-x-files (PHP), fancy-x-files-js and fancy-x-files-py',
        'Build robots.txt fluently and from config, protect private paths from every spelling of an Allow, decide what a crawler may fetch, and write and check security.txt, llms.txt, humans.txt, sitemap.xml and the agents manifest, with hostile text in each.'),
    $brief('mlm', 'Referral commissions: the same payouts and sponsors in PHP, Node and Python',
        'fancy-mlm (PHP), fancy-mlm-js and fancy-mlm-py',
        'Pay commissions up unilevel, binary and matrix trees with tiers, compression and a loop in the data, to exact amounts and whole points; then follow referral codes from scan to sign-up, with permanent sponsors, audited corrections and stats.'),
    $brief('seo', 'Search metadata: the same head tags, structured data and sitemap in PHP and Node',
        'fancy-seo (PHP, in Laravel) and fancy-seo-js',
        'Render a page\'s head tags, Open Graph and structured data, build the sitemap, and refuse to let hostile text break out of an attribute, a script or an XML element.'),
    $brief('git', 'Git: the same reads and proposals of a real repository in PHP, Node and Python',
        'fancy-git (PHP), fancy-git-js and fancy-git-py',
        'Read the status, history, branches and diffs of a real temporary repository, propose changes without making them, refuse arguments that are really options, keep credentials out of output, and serve recorded provider answers through a registered provider.'),
    $brief('git-github', 'GitHub adapter: the same repository, reviews and refusals in PHP, Node and Python',
        'fancy-git-github-php, fancy-git-github-js and fancy-git-github-py',
        'Against a stand-in for GitHub on loopback, with a made-up token: identify a repository from its address, read it, list its pull requests in every state and with none given, walk a list page by page, compare, read checks, open a review and a draft, and answer a rate limit, a refused sign-in, an outage that passes and one during a write with the documented codes. The token goes only to the server it was given for, over https, and is in no error, in full or in part.'),
    $brief('git-gitlab', 'GitLab adapter: the same repository, reviews and refusals in PHP, Node and Python',
        'fancy-git-gitlab-php, fancy-git-gitlab-js and fancy-git-gitlab-py',
        'Against a stand-in for GitLab on loopback, with a made-up token: identify a repository from its address, read it, list its merge requests in every state and with none given, walk a list page by page, compare, read checks, open a review and a draft, and answer a rate limit, a refused sign-in, an outage that passes and one during a write with the documented codes. The token goes only to the server it was given for, over https, and is in no error, in full or in part.'),
    $brief('git-bitbucket', 'Bitbucket adapter: the same repository, reviews and refusals in PHP, Node and Python',
        'fancy-git-bitbucket-php, fancy-git-bitbucket-js and fancy-git-bitbucket-py',
        'Against a stand-in for Bitbucket on loopback, with a made-up token: identify a repository from its address, read it, list its pull requests in every state and with none given, walk a list page by page, compare, read checks, open a review and a draft, and answer a rate limit, a refused sign-in, an outage that passes and one during a write with the documented codes. The token goes only to the server it was given for, over https, and is in no error, in full or in part.'),
    $brief('formula', 'Spreadsheet formulas: the same results, refusals and traces in PHP and Node',
        'fancy-formula in both its languages',
        'Price a quote from a table of breaks with a trace that says why, then evaluate a shared set of operators, rounding, coercion, dates, lookups and error values, and refuse broken formulas, inputs, limits and functions with their documented codes.'),
];
