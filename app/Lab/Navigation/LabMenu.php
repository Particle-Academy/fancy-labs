<?php

declare(strict_types=1);

namespace App\Lab\Navigation;

use Illuminate\Http\Request;

/**
 * The lab's ONE menu (owner, 2026-11-13: "please unify the flabs menu. it's
 * different on every page", and "stop building pages without updating the
 * menu").
 *
 * Every page used to decide its own header: the labs passed a `current` key
 * into LabNav, the Websites and Records pages drew their own section strips,
 * the Change Council pages drew a third menu of their own with a back-link, and
 * /owner/passkeys was reachable only from a strip on the Records pages. So the
 * menu is now data, defined here, shared to every page as the `labMenu` prop
 * and drawn by one layout (resources/js/layouts/LabLayout.tsx). A page cannot
 * have a different menu, because it never draws one.
 *
 * A NEW PAGE goes in here (as an item or a section) or in
 * PageReachability::LINKED_FROM, naming the page that links to it.
 * PageReachabilityTest fails until it does.
 */
final class LabMenu
{
    /** Set by a controller whose page belongs to whichever lab its test is in. */
    public const LAB_ATTRIBUTE = 'lab.menu.lab';

    /**
     * The top level, in order. `owner` items are drawn only for the owner
     * (display only: each route refuses on its own when nobody is the owner).
     *
     * @var list<array{key: string, label: string, href: string, owner?: bool, routes?: list<string>}>
     */
    public const ITEMS = [
        ['key' => 'flow', 'label' => 'Flow', 'href' => '/', 'routes' => ['home']],
        ['key' => 'docs', 'label' => 'Documents', 'href' => '/docs', 'routes' => ['docs']],
        ['key' => 'sites', 'label' => 'Websites', 'href' => '/sites'],
        ['key' => 'records', 'label' => 'Records', 'href' => '/records'],
        ['key' => 'judging', 'label' => 'Judging', 'href' => '/judging'],
        ['key' => 'spend', 'label' => 'Spend', 'href' => '/spend', 'routes' => ['spend']],
        ['key' => 'owner-passkeys', 'label' => 'Owner passkeys', 'href' => '/owner/passkeys', 'owner' => true, 'routes' => ['owner.passkeys']],
    ];

    /**
     * The sub-sections drawn beneath a top-level item, and the routes that make
     * each one current. A route listed here belongs to its item too.
     *
     * @var array<string, list<array{key: string, label: string, href: string, routes: list<string>}>>
     */
    public const SECTIONS = [
        'sites' => [
            ['key' => 'runs', 'label' => 'Runs', 'href' => '/sites', 'routes' => ['sites', 'sites.live', 'sites.rsi']],
            ['key' => 'findings', 'label' => 'Findings', 'href' => '/sites/findings', 'routes' => ['sites.findings']],
            ['key' => 'saved', 'label' => 'Saved sites', 'href' => '/sites/saved', 'routes' => ['sites.saved', 'sites.saved.show']],
        ],
        'records' => [
            ['key' => 'index', 'label' => 'Commands', 'href' => '/records', 'routes' => ['records']],
            ['key' => 'certificates', 'label' => 'Certificates', 'href' => '/records/certificates', 'routes' => ['records.certificates']],
            ['key' => 'kit-host', 'label' => 'Kit host', 'href' => '/records/kit-host', 'routes' => ['records.kit-host']],
            ['key' => 'deletions', 'label' => 'Run deletions', 'href' => '/records/deletions', 'routes' => ['records.deletions']],
            ['key' => 'storage', 'label' => 'Storage', 'href' => '/records/storage', 'routes' => ['records.storage']],
        ],
        'judging' => [
            ['key' => 'overview', 'label' => 'Overview', 'href' => '/judging', 'routes' => ['judging', 'judging.lane']],
            ['key' => 'points', 'label' => 'Scoring points', 'href' => '/judging/points', 'routes' => ['judging.points', 'judging.point', 'judging.score']],
            ['key' => 'catalog', 'label' => 'Catalog', 'href' => '/judging/catalog', 'routes' => ['judging.catalog']],
        ],
    ];

    /** A test's or a run's lab name, as the item it belongs under. */
    private const LAB_ITEMS = ['flow' => 'flow', 'documents' => 'docs', 'sites' => 'sites'];

    /**
     * The menu for this request, as the layout draws it.
     *
     * @return array{items: list<array{key: string, label: string, href: string, active: bool}>, sections: list<array{key: string, label: string, href: string, active: bool}>}
     */
    public static function present(Request $request): array
    {
        $owner = $request->user()?->can('council-owner') === true;
        [$current, $section] = self::locate($request);

        $items = [];
        foreach (self::ITEMS as $item) {
            if (($item['owner'] ?? false) && ! $owner) {
                continue;
            }
            $items[] = ['key' => $item['key'], 'label' => $item['label'], 'href' => $item['href'], 'active' => $item['key'] === $current];
        }

        $visible = in_array($current, array_column($items, 'key'), true);
        $sections = [];
        foreach ($visible ? (self::SECTIONS[$current] ?? []) : [] as $s) {
            $sections[] = ['key' => $s['key'], 'label' => $s['label'], 'href' => $s['href'], 'active' => $s['key'] === $section];
        }

        return ['items' => $items, 'sections' => $sections];
    }

    /**
     * Every route the menu links to directly, by route name.
     *
     * @return list<string>
     */
    public static function linkedRoutes(): array
    {
        $names = [];
        foreach (self::ITEMS as $item) {
            array_push($names, ...($item['routes'] ?? []));
            foreach (self::SECTIONS[$item['key']] ?? [] as $s) {
                $names[] = $s['routes'][0];
            }
        }

        return array_values(array_unique($names));
    }

    /** @return array{0: ?string, 1: ?string} the current item and section */
    private static function locate(Request $request): array
    {
        $lab = $request->attributes->get(self::LAB_ATTRIBUTE);
        if (is_string($lab)) {
            $item = self::LAB_ITEMS[$lab] ?? 'flow';

            return [$item, $item === 'sites' ? 'runs' : null];
        }

        $name = $request->route()?->getName();
        if ($name === null) {
            return [null, null];
        }
        foreach (self::ITEMS as $item) {
            if (in_array($name, $item['routes'] ?? [], true)) {
                return [$item['key'], null];
            }
            foreach (self::SECTIONS[$item['key']] ?? [] as $s) {
                if (in_array($name, $s['routes'], true)) {
                    return [$item['key'], $s['key']];
                }
            }
        }

        return [null, null];
    }
}
