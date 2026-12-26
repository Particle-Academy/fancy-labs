<?php

declare(strict_types=1);

/*
| The `git-adapter` benchmark (App\Lab\GitAdapter): the fancy-git provider
| adapters, each provider's TypeScript and PHP twins driven through the same
| scenarios against the lab's own fake provider server (owner ruling
| 2026-11-19: certify the adapters with a lab test instead of exempting them).
| One test per provider, so a certificate covers exactly the pair that loaded
| and one provider's defect never blocks another's release. The scenarios are
| lanes/git-adapter/scenarios.json; the structural text is what
| App\Lab\GitAdapter\GitAdapterChecks checks, step by step; keep the two in step.
|
| The words are what is approved, and they are written before anything runs.
*/

$structural = static fn (string $host): string => <<<TXT
The provider's TypeScript adapter (imported from a consumer's Node project) and its PHP adapter (loaded through a consumer's Composer autoloader) are each driven through the same scenarios against the lab's own HTTPS server, which speaks {$host}'s REST API from a committed script and logs every request it receives. Each twin trusts the server's throwaway certificate the way its runtime does for a consumer. No real provider is contacted and no model is called.
- verdicts: every plain operation (repository, a review, creating a review, compare, checks; issues where the host has them) returns exactly the fancy-git contract's normalized value, with a null member and an absent one the same fact, and sends exactly the requests the scenario allows.
- pagination-completeness: walking a list page by page by the returned cursor collects every item the server holds, in order, on exactly the server's pages; the last page, which is EXACTLY full, reports no next cursor and no request is made for a page past it.
- no-silent-truncation: a page carrying a hostile 100,000-byte Link header, or a well-formed Link with a rel=next padded past the 8 KB parsing cap, ends in an error; it is never returned as the last page of a complete list.
- error-mapping: 401 and 403 are `auth`, 404 is `not_found`, 422 is `invalid_argument` and a 429 is `rate_limited`, each carried as the fancy-git error code (GitError.code in TypeScript, GitException::errorCode in PHP).
- retry-semantics: a transient 503 on a GET is retried and the caller gets the value (exactly two GETs); a 502 on a POST is surfaced and never replayed (exactly one POST, though the server would answer a replay with 201); a 429 asking for 120 seconds is surfaced at once as rate_limited after one request.
- redos-time-bounds: every hostile input (the 100,000-byte Link, the padded Link, a base URL with 100,000 trailing slashes, and one with 100,000 slashes not at the end) finishes inside 1,500 ms.
- base-url-routing: the self-hosted base URL is honoured: a remote on the host is identified with that base URL, 100,000 trailing slashes are stripped and the request still reaches the API root, and every request any scenario makes stays under the configured API root.
- cross-twin-parity: for every scenario both twins return the same normalized value, or throw the same fancy-git code, and send the same requests.
- versions: each twin records the adapter version it loaded, and both adapter repos are among the packages the run measurably loaded.
TXT;

$semantic = 'Scripted scenarios against a scripted server: no semantic verdict applies. The structural checks are the whole judgement.';

$brief = static fn (string $host, string $what): string => "A consumer's Node project and a consumer's PHP project each install the fancy-git {$host} adapter as its guide says and point it at {$what}. Both are driven through the same scenarios against a server that speaks {$host}'s REST API: identify a remote, read the repository, a review, a comparison and the checks on a commit, open a review, and walk the review list page by page to an exactly full last page; then the hostile and the failing: a 100,000-byte Link header, a Link padded past the parsing cap, base URLs with 100,000 slashes, 401, 403, 404, 422, a 429 asking for two minutes, a 503 on a read that clears, and a 502 on a create that a replay would duplicate. Check every answer is the fancy-git contract's, every walk is complete and none is silently cut short, every failure carries its fancy-git code, reads retry and writes never replay, nothing hostile takes longer than the bound, and the two twins answer the same.";

return [
    [
        'slug' => 'git-adapter-github-v1',
        'provider' => 'github',
        'title' => 'fancy-git GitHub adapters: the TypeScript and PHP twins against a GitHub Enterprise Server API',
        'brief' => $brief('GitHub', 'a GitHub Enterprise Server base URL (https://<host>/api/v3); its issue tracker is driven too (an issue list that mixes in pull requests, and creating an issue)'),
        'structural' => str_replace(
            '- error-mapping: 401 and 403 are `auth`, 404 is `not_found`, 422 is `invalid_argument` and a 429 is `rate_limited`, each carried as the fancy-git error code (GitError.code in TypeScript, GitException::errorCode in PHP).',
            '- error-mapping: a plain 401 or 403 is `auth`, 404 is `not_found`, 422 is `invalid_argument` and a 429 is `rate_limited`. For GitHub, a 403 with `x-ratelimit-remaining: 0`, or a secondary-limit 403, is `rate_limited`; these rate-limited 403s surface after exactly one GET within 1,500 ms, without waiting for the future reset or Retry-After. Every failure carries the fancy-git error code (GitError.code in TypeScript, GitException::errorCode in PHP).',
            $structural('GitHub'),
        ),
        'semantic' => $semantic,
    ],
    [
        'slug' => 'git-adapter-gitlab-v1',
        'provider' => 'gitlab',
        'title' => 'fancy-git GitLab adapters: the TypeScript and PHP twins against a GitLab Self-Managed API under a relative URL root',
        'brief' => $brief('GitLab', 'a GitLab Self-Managed instance under a relative URL root (https://<host>/gitlab), with a project in a nested group; the commit checks are walked by keyset Link pagination'),
        'structural' => $structural('GitLab'),
        'semantic' => $semantic,
    ],
    [
        'slug' => 'git-adapter-bitbucket-v1',
        'provider' => 'bitbucket',
        'title' => 'fancy-git Bitbucket adapters: the TypeScript and PHP twins against the Bitbucket Cloud 2.0 API',
        'brief' => $brief('Bitbucket', 'the Bitbucket Cloud 2.0 API (its base URL, here the lab\'s server); Bitbucket paginates by a `next` URL in the body, so the Link scenarios do not apply to it'),
        'structural' => $structural('Bitbucket'),
        'semantic' => $semantic,
    ],
];
