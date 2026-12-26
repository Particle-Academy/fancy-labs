<?php

declare(strict_types=1);

namespace App\Lab\Navigation;

use Closure;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;

/**
 * Can every page the lab serves be reached by clicking from the home page?
 *
 * /owner/passkeys shipped with a route, a page and a browser test, and the
 * owner could not find it (2026-11-13: "stop building pages without updating
 * the menu"). An orphan breaks nothing, so nothing reported it. This makes
 * reachability a claim the suite checks:
 *
 *  - a page route is linked from LabMenu (an item or a section), or
 *  - LINKED_FROM names the page that links to it, the file that draws the link
 *    (the page itself, or a component it imports) and the text of the link,
 *    and that file must contain it, or
 *  - EXEMPT says why nobody can click to it.
 *
 * "Page route" means a GET route whose action renders an Inertia page, found by
 * reading the action's source, so a new page is covered the moment it exists.
 */
final class PageReachability
{
    /**
     * Pages reached through another page rather than the menu: usually a detail
     * page reached from its list.
     *
     * @var array<string, array{from: string, file: string, link: string}>
     */
    public const LINKED_FROM = [
        'tests.show' => ['from' => 'home', 'file' => 'resources/js/lab/TestList.tsx', 'link' => 'href={test.url}'],
        'runs.show' => ['from' => 'tests.show', 'file' => 'resources/js/lab/RunHistory.tsx', 'link' => 'href={latest.url}'],
        'sites.live' => ['from' => 'runs.show', 'file' => 'resources/js/lab/LaneInspector.tsx', 'link' => 'href={`/sites/${lane.id}/live`}'],
        'sites.saved.show' => ['from' => 'sites.saved', 'file' => 'resources/js/Pages/SitesSaved.tsx', 'link' => 'href={site.url}'],
        'sites.rsi' => ['from' => 'sites', 'file' => 'resources/js/Pages/Lab.tsx', 'link' => 'href={`/sites/rsi/${session.id}`}'],
        'judging.lane' => ['from' => 'judging', 'file' => 'resources/js/Pages/JudgingIndex.tsx', 'link' => 'href={`/judging/lanes/${p.lane_id}`}'],
        'judging.point' => ['from' => 'judging.points', 'file' => 'resources/js/Pages/Judging/Points.tsx', 'link' => 'href={`/judging/points/${p.id}`}'],
        'judging.score' => ['from' => 'judging.point', 'file' => 'resources/js/Pages/Judging/Point.tsx', 'link' => 'href={`/judging/scores/${s.id}`}'],
    ];

    /**
     * Page routes nobody can click to, each with the reason. Empty today; an
     * entry here is a decision made in the open, never a way to quiet the test.
     *
     * @var array<string, string>
     */
    public const EXEMPT = [];

    /** @var array<string, array{from: string, file: string, link: string}> */
    private array $linkedFrom;

    /** @param array<string, array{from: string, file: string, link: string}> $extra more LINKED_FROM entries (tests) */
    public function __construct(array $extra = [])
    {
        $this->linkedFrom = array_merge(self::LINKED_FROM, $extra);
    }

    /**
     * Every GET route whose action renders an Inertia page, by name (or URI).
     *
     * @return list<string>
     */
    public function pageRoutes(): array
    {
        return array_keys($this->pages());
    }

    /**
     * The reachable page routes, each with how it is reached.
     *
     * @return array<string, string>
     */
    public function reachable(): array
    {
        $pages = $this->pages();
        $reached = [];
        foreach (LabMenu::linkedRoutes() as $name) {
            if (isset($pages[$name])) {
                $reached[$name] = 'the menu';
            }
        }

        do {
            $grew = false;
            foreach ($this->linkedFrom as $name => $edge) {
                if (! isset($reached[$name]) && isset($pages[$name]) && isset($reached[$edge['from']])) {
                    $reached[$name] = 'a link on '.$edge['from'];
                    $grew = true;
                }
            }
        } while ($grew);

        return $reached;
    }

    /** @return list<string> page routes nobody can click to, sorted */
    public function orphans(): array
    {
        $orphans = array_values(array_diff($this->pageRoutes(), array_keys($this->reachable()), array_keys(self::EXEMPT)));
        sort($orphans);

        return $orphans;
    }

    /**
     * LINKED_FROM entries whose link is not where they say: the file is missing,
     * does not contain the link, or is a component the linking page never imports.
     *
     * @return list<string>
     */
    public function brokenLinks(): array
    {
        $pages = $this->pages();
        $broken = [];
        foreach ($this->linkedFrom as $name => $edge) {
            $path = base_path($edge['file']);
            if (! is_file($path) || ! str_contains((string) file_get_contents($path), $edge['link'])) {
                $broken[] = "{$name}: {$edge['file']} does not contain {$edge['link']}";

                continue;
            }

            $component = $pages[$edge['from']] ?? null;
            if ($component === null) {
                continue; // reported by staleEntries()
            }
            $pageFile = 'resources/js/Pages/'.$component.'.tsx';
            if ($edge['file'] === $pageFile) {
                continue;
            }
            $module = pathinfo($edge['file'], PATHINFO_FILENAME);
            $page = (string) @file_get_contents(base_path($pageFile));
            if (preg_match('#from \'[^\']*/'.preg_quote($module, '#').'\'#', $page) !== 1) {
                $broken[] = "{$name}: {$edge['from']} renders {$component}, which does not import {$module}";
            }
        }

        return $broken;
    }

    /** @return list<string> entries that name a route that is not a page */
    public function staleEntries(): array
    {
        $pages = $this->pages();
        $stale = [];
        foreach ($this->linkedFrom as $name => $edge) {
            foreach ([$name, $edge['from']] as $route) {
                if (! isset($pages[$route])) {
                    $stale[] = "LINKED_FROM {$name}: {$route} is not a page route";
                }
            }
        }
        foreach (array_keys(self::EXEMPT) as $name) {
            if (! isset($pages[$name])) {
                $stale[] = "EXEMPT {$name} is not a page route";
            }
        }
        foreach (LabMenu::linkedRoutes() as $name) {
            if (! isset($pages[$name])) {
                $stale[] = "LabMenu links {$name}, which is not a page route";
            }
        }

        return $stale;
    }

    /** @return array<string, string> page route => the component it renders */
    private function pages(): array
    {
        $pages = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $source = $this->actionSource($route);
            if ($source === null) {
                continue;
            }
            if (preg_match('/(?:Inertia::render|->renderer->render)\(\s*(?:\$request,\s*)?\'([^\']+)\'/', $source, $m) === 1) {
                $pages[$route->getName() ?? $route->uri()] = $m[1];
            }
        }
        ksort($pages);

        return $pages;
    }

    private function actionSource(RoutingRoute $route): ?string
    {
        $uses = $route->getAction('uses');
        try {
            if ($uses instanceof Closure) {
                return $this->source(new ReflectionFunction($uses));
            }
            if (is_string($uses) && str_contains($uses, '@')) {
                [$class, $method] = explode('@', $uses, 2);

                if (! class_exists($class) || ! method_exists($class, $method)) {
                    return null;
                }
                // One level of `$this->helper(...)` too: the three labs render
                // through LabController::lab(), not in their own actions.
                $source = (string) $this->source(new ReflectionMethod($class, $method));
                preg_match_all('/\$this->(\w+)\(/', $source, $calls);
                foreach (array_unique($calls[1]) as $helper) {
                    if ($helper !== $method && method_exists($class, $helper)) {
                        $source .= (string) $this->source(new ReflectionMethod($class, $helper));
                    }
                }

                return $source;
            }
        } catch (\ReflectionException) {
            return null;
        }

        return null;
    }

    private function source(ReflectionFunctionAbstract $fn): ?string
    {
        $file = $fn->getFileName();
        if ($file === false || ! is_file($file)) {
            return null;
        }
        $lines = file($file) ?: [];

        return implode('', array_slice($lines, $fn->getStartLine() - 1, $fn->getEndLine() - $fn->getStartLine() + 1));
    }
}
