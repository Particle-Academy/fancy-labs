<?php

declare(strict_types=1);

/*
| The `laravel-jobs` benchmark (App\Lab\LaravelJobs): particle-academy/laravel-jobs
| in a real Laravel host (the starter kit, the laravel-jobs candidate, and the
| host half a consumer writes, lanes/laravel-jobs/host), with
| @particle-academy/job-board's JobsClient driven at it over HTTP. Moved from
| laravel-jobs-reference (owner, 2026-11-19, q_7a15982f: "it should be a lab,
| not a separate app. The lab is how we test actual use cases of our
| packages"); plan: .ai/plans/laravel-jobs-lab.md in the envelope. The steps
| are what App\Lab\LaravelJobs\LaravelJobsChecks checks; keep the two in step.
|
| The words are what is approved, and they are written before anything runs.
*/

$structural = <<<'TXT'
A real Laravel host is built: the starter kit, particle-academy/laravel-jobs required from the candidate commit, and the host's half of the package a consumer writes (an employer model and table, the AuthorizesEmployers binding with GatesPublishing deliberately left unbound, a listener that notifies the employer of an application and catches its own failure, a notification that carries no contact details, a resume download controller, the published config with employer gating off, and a seeder). In-process scenarios run inside the host, each on a fresh migrated in-memory database with no transaction around it. The host is then served on loopback from a seeded per-run SQLite file, with LARAVEL_JOBS_ALLOW_INPUT_USER_ID=false set explicitly, and @particle-academy/job-board's JobsClient, imported as a consumer imports it, is driven at it. Before any live check counts, the seeded posting must be visible over HTTP; if it is not, the live steps are unknown, never failed or passed. No model is called.
- publish-gate: with gating on, a pending employer loaded through a select() that omits the gate column is refused (the narrowed model must really lack the column, or the step is unknown); a narrowed approved employer is still allowed; fully loaded, pending is refused and approved allowed; the host's own configuration (column null) lets a pending employer publish; and a gate column the table lacks stays forgiving.
- candidate-identity: anonymous, a user_id in the query and an X-Candidate-Id header are not identities (not 200); the unauthenticated response carries none of the application's resume path, email, phone or cover letter; an anonymous withdraw of someone else's application is refused and the application is still submitted; an authenticated candidate reads their own application. Live: the query and the header are each answered 401, the query's response carries no resume_path, and the anonymous 401 does not mention user_id.
- events-wire: submitting through the real ApplicationService with events live notifies the employer and nobody else, the mail carries none of the candidate's email, phone, cover letter or resume path, and the host's listener is registered for ApplicationSubmitted.
- listener-isolation: a dead mail server does not fail the submission and the application persists; a posting whose employer does not exist does not fail it either, the application persists as submitted and nobody is notified; and when a second listener that does NOT catch is registered and throws (its throw must be observed), the candidate's application is still in the database.
- resume-access: the resume path persists and the file is on the private disk; it is not on the public disk and the private disk's storage route does not serve it unsigned (any status but 200); the private disk is routed (serve on, the storage.local route exists) with private visibility; the candidate and the employer it was sent to may download it (200); anyone else, and a missing id, get 404; a guest is redirected to the host's login route; an application with no resume is a 404.
- public-board: listPostings lists the published posting and omits the draft; getPosting returns the published posting by slug; an unknown slug and a draft's slug are each a 404.
- route-agreement: the leg first sees a 404 for a path the package does not serve (if it cannot, the step is unknown); then each of the twelve other JobsClient methods reaches a route the package serves: not 404 and below 500.
- host-boots: the built host answers its health route /up with 200.
- versions: the run records the laravel-jobs and job-board versions it loaded, and both packages are among what the run measurably loaded.
TXT;

$semantic = 'A scripted host and a scripted client: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'laravel-jobs-host-v1',
        'title' => 'laravel-jobs: a real host with job-board\'s client over HTTP (publish gate, candidate identity, events, listener isolation, resumes, routes)',
        'brief' => 'A Laravel app installs particle-academy/laravel-jobs and writes the host half a consumer writes: an employer table, the employer binding, a listener that tells the employer about an application, a resume download, gating off. Check the three defects it has shipped stay fixed (a narrowed select must not switch moderation off; an anonymous caller must not become a candidate by naming one; a listener that throws must not destroy the candidate\'s application), that events reach the employer without leaking contact details, that resumes are served only to the candidate and the employer with a 404 for everyone else, and that @particle-academy/job-board\'s JobsClient, driven over real HTTP, reaches a route the package serves for every method.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
];
