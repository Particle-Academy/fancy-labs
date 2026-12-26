<?php

declare(strict_types=1);

namespace App\Lab\Navigation;

use Illuminate\Http\Request;

/**
 * "What this page is": one plain paragraph per page, drawn under its title
 * (owner, 2026-11-15: he could not tell "from the flabs lab pages what they
 * mean"). No codes, no statistics, no lab vocabulary a newcomer would not know:
 * what the page is for and when you would open it.
 *
 * Keyed by route name. EveryPageExplainsItselfTest fails a page route that has
 * no entry here, so a new page cannot ship without one.
 *
 * `placement: layout` also supports a page whose introduction is drawn by
 * the shared layout rather than by the page component.
 */
final class PageGuide
{
    /** @var array<string, array{intro: string, placement?: string}> */
    public const PAGES = [
        'home' => ['intro' => 'The flow lab. Each test here describes a workflow an agent should be able to build with the kit\'s workflow engine, and the lab has agents (and hand-made reference builds) attempt it, then checks what they built. Open it to see which workflow tests pass, to start a run, or to approve a test an agent has drafted.'],
        'docs' => ['intro' => 'The documents lab. Each test asks an agent to produce a real document (a spreadsheet, a slide deck or a Word file) with the kit\'s document writers, and a reviewer checks the file it produced. Open it to see which document tests pass, to start a run, or to approve a test an agent has drafted.'],
        'sites' => ['intro' => 'The websites lab. Each test is a brief for a website, and agents build the site from the kit\'s components while the lab checks and scores the result. Open it to see the website tests, start or watch a build, and follow the passes that try to improve a finished site.'],
        'tests.show' => ['intro' => 'One test: what it asks for, how the result is checked, who attempts it, and every time it has run. Open it to approve a test an agent drafted, choose who attempts it, start a run, or read why the latest run passed or failed.'],
        'runs.show' => ['intro' => 'One run of a test. Each attempt is shown side by side with what it built and whether it passed, and a run still in progress updates as you watch. Open it to follow a run, read why an attempt failed, or cancel one that is stuck.'],
        'sites.live' => ['intro' => 'A website being built while you watch. The agent and you edit the same page together, and every change it makes appears here as it happens. Open it when you want to see a build in progress or take over part of it yourself.'],
        'sites.rsi' => ['intro' => 'A series of improvement passes on a finished website. Each pass proposes a change, rebuilds the site with it, and keeps the change only if the site scores better. Open it to see what was tried, what was kept, and why.'],
        'sites.findings' => ['intro' => 'Problems the lab found in the kit while building websites: a missing component, a broken behaviour, a rough edge. Each finding links to the build where it showed up. Open it to see what the kit still needs fixing, and to dismiss findings that are noise.'],
        'sites.saved' => ['intro' => 'Every website a build has saved, listed so you can open it again later. Open it to browse finished sites and pick one to look at page by page.'],
        'sites.saved.show' => ['intro' => 'One saved website, shown page by page as a visitor would see it, beside how it was built. Open it to look at a finished site properly, at desktop, tablet and phone widths.'],
        'records' => ['intro' => 'Everything the lab\'s command-line tools have done, and where to read each result here. Open it when an agent says it ran something from the command line and you want to see what came of it.'],
        'records.certificates' => ['intro' => 'Release certificates. A package may only be released once the lab has signed a certificate saying every test that covers it passed on the exact version being released. Open it to see which packages are certified, which are blocked, and why.'],
        'records.kit-host' => ['intro' => 'The test app the lab installs packages into, and the not-yet-released package versions it tried there. Open it when a build failed to install a package and you want the install log.'],
        'records.storage' => ['intro' => 'How much disk the lab is using, and its daily clean-up: what the next clean-up would remove, what it keeps and why, and what every past clean-up removed. Open it when the drive is filling up, or when you want to know where a file the lab made has gone.'],
        'records.deletions' => ['intro' => 'A record of every run that was deleted, by whom, and which files went with it. Open it when a run you expected is missing and you want to know what happened to it.'],
        'judging' => ['intro' => 'Website judging. The lab scores each built website with a panel of AI judges, and it keeps testing whether a single cheaper judge would score as reliably as the full panel. Open it to see the current answer, how each test of the judges went, and what it cost.'],
        'spend' => ['intro' => 'What the lab has spent on AI models, call by call, for websites, documents, judging and Charlotte. Open it to set a budget that stops runs before they overspend, to add an alert that tells you when spending reaches a level, or to see which runs cost the most.'],
        'judging.lane' => ['intro' => 'The quality scores for one built website, before and after each round of change requests. Open it to see how the site scored, and to ask for changes on its behalf.'],
        'judging.points' => ['intro' => 'Every website the judges have been asked to score: built sites, clean reference sites, and copies with a flaw planted on purpose to see whether the judges notice. Open it to find one site\'s scores.'],
        'judging.point' => ['intro' => 'One scored website: the automatic checks it passed or failed, and every score the judges gave it. Open it to see why a site scored the way it did.'],
        'judging.score' => ['intro' => 'One judge\'s answer about one website: the score, the reasoning, and the passages it quoted as evidence. Open it to check whether a judge\'s score was fair.'],
        'judging.catalog' => ['intro' => 'The rules the judges score against: what each quality means, the checklists, and the flaws the lab plants to test the judges. Open it to read exactly what a score is measuring.'],
        'owner.passkeys' => ['intro' => 'The passkeys that prove an action really came from you. Council decisions ask for one before they take effect. Open it to add a passkey, remove an old one, or see when each was last used.'],
    ];

    /**
     * Paragraphs for a named section inside a page, by route.
     *
     * @var array<string, array<string, string>>
     */
    public const SECTIONS = [
        'records.certificates' => [
            'benchmarks' => 'Benchmarks are named groups of tests that together stand for a package. A benchmark only counts when every test in it passes, so one failing test blocks the release of every package the benchmark names.',
        ],
    ];

    /** @return array{intro: ?string, placement: string, sections: array<string, string>} */
    public static function present(Request $request): array
    {
        $name = $request->route()?->getName();
        $page = $name === null ? null : (self::PAGES[$name] ?? null);

        return ['intro' => $page['intro'] ?? null, 'placement' => $page['placement'] ?? 'page', 'sections' => $name === null ? [] : (self::SECTIONS[$name] ?? [])];
    }
}
