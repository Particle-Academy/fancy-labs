<?php

declare(strict_types=1);

namespace App\Lab\InertiaServer;

/**
 * The npm package's verdicts: every protocol check the Python package answers
 * to, and the Inertia 3 props only this one has. Expectations are written out
 * here from Inertia's documented page object, never taken from a capture.
 *
 * The host (lanes/inertia-server/host.mjs) counts how often each prop's
 * function ran, so "not sent" and "not computed" are told apart.
 */
final class InertiaServerJsChecks
{
    public const OWN = ['page-escaping', 'props-first', 'optional', 'always', 'defer', 'merge', 'deep-merge', 'once', 'scroll', 'stale-default'];

    private const FEED = [['id' => 1, 'text' => 'one'], ['id' => 2, 'text' => 'two']];

    private const FEED_NEXT = [['id' => 2, 'text' => 'two, edited'], ['id' => 3, 'text' => 'three']];

    private const CHAT = ['meta' => ['room' => 'lobby'], 'messages' => ['first']];

    private const CHAT_NEXT = ['meta' => ['unread' => 1], 'messages' => ['second']];

    /** `node:http` names a 409 itself, so Chrome prints its reason phrase. */
    private const CONFLICT = 'Conflict';

    public static function evaluate(array $capture): array
    {
        $http = self::http($capture);
        $browser = self::browser($capture);

        return InertiaServerChecks::evaluate($capture, self::CONFLICT,
            array_combine(self::OWN, array_map(static fn (string $id): bool => $http[$id] && ($browser[$id] ?? true), self::OWN)));
    }

    public static function evaluateHttp(array $capture): array
    {
        return InertiaServerChecks::evaluateHttp($capture, self::http($capture));
    }

    /** @return array<string,bool> */
    private static function http(array $capture): array
    {
        $rows = (array) ($capture['http']['props'] ?? []);
        $page = static fn (string $row): array => (array) ($rows[$row]['data'] ?? []);
        $props = static fn (string $row): array => (array) ($rows[$row]['data']['props'] ?? []);
        $ran = static fn (string $row, string $prop): ?int => is_array($rows[$row]['calls'] ?? null) ? (int) ($rows[$row]['calls'][$prop] ?? 0) : null;
        $ok = static fn (string $row): bool => ($rows[$row]['status'] ?? null) === 200 && ($rows[$row]['headers']['x-inertia'] ?? null) === 'true';
        $only = static function (string $row, array $names) use ($props): bool {
            return self::same(array_fill_keys(array_keys($props($row)), true), array_fill_keys($names, true));
        };

        $first = $page('first');
        $announced = static fn (array $page): bool => self::same($page['deferredProps'] ?? null, ['default' => ['stats'], 'charts' => ['chart']])
            && ($page['mergeProps'] ?? null) === ['feed'] && ($page['matchPropsOn'] ?? null) === ['feed.id'] && ($page['deepMergeProps'] ?? null) === ['chat'];
        $sent = ['title', 'lazy', 'flash', 'feed', 'chat', 'plans'];
        $html = (array) ($rows['html']['page'] ?? []);

        // `always`: on every answer from this page, and computed again each time.
        $flashes = array_map(static fn (string $row): mixed => $props($row)['flash'] ?? null, ['first', 'optional', 'stats', 'chart', 'merge', 'deep']);
        $always = array_filter($flashes, 'is_int') === $flashes && $flashes === array_values(array_unique($flashes)) && $flashes[0] < $flashes[5];

        $expires = $first['onceProps']['plans']['expiresAt'] ?? null;
        $at = $rows['first']['at'] ?? null;
        $known = $page('once_known');
        $scroll = static fn (string $row, ?int $previous, int $current, ?int $next, bool $reset = false): bool => $ok($row)
            && self::same($page($row)['scrollProps'] ?? null, ['posts' => ['pageName' => 'page', 'previousPage' => $previous,
                'currentPage' => $current, 'nextPage' => $next, 'reset' => $reset]])
            && ($props($row)['posts']['data'] ?? null) === self::posts($current);

        // This package prints the page object in a JSON script element, where an
        // apostrophe is ordinary text. The Python one prints it in a quoted
        // attribute, so only there must it be escaped too.
        $home = (array) ($capture['http']['first'] ?? []);
        $source = is_string($home['page_source'] ?? null) ? $home['page_source'] : '';
        $escaped = $source !== '' && strpbrk($source, '<>&') === false && ($home['page']['props']['unsafe'] ?? null) === InertiaServerChecks::UNSAFE
            && str_contains((string) ($home['body'] ?? ''), '<script data-page="app" type="application/json">'.$source.'</script>');

        $unversioned = (array) ($rows['unversioned'] ?? []);
        $write = (array) ($rows['stale_write'] ?? []);

        return [
            'page-escaping' => $escaped,
            'props-first' => $ok('first') && $only('first', $sent) && ($props('first')['lazy'] ?? null) === 'computed'
                && ($props('first')['feed'] ?? null) === self::FEED && self::same($props('first')['chat'] ?? null, self::CHAT) && $announced($first)
                && $ran('first', 'audit') === 0 && $ran('first', 'stats') === 0 && $ran('first', 'chart') === 0
                && ($rows['html']['status'] ?? null) === 200 && self::same(array_fill_keys(array_keys((array) ($html['props'] ?? [])), true), array_fill_keys($sent, true))
                && $announced($html),
            'optional' => $ok('optional') && $only('optional', ['audit', 'flash']) && ($props('optional')['audit'] ?? null) === 'audit log'
                && $ran('optional', 'audit') === 1 && $ran('optional', 'lazy') === 0 && ! isset($page('optional')['deferredProps']),
            'always' => $always,
            'defer' => $ok('stats') && $only('stats', ['stats', 'flash']) && ($props('stats')['stats'] ?? null) === '42 users' && $ran('stats', 'chart') === 0
                && $ok('chart') && $only('chart', ['chart', 'flash']) && ($props('chart')['chart'] ?? null) === [3, 1, 2] && $ran('chart', 'stats') === 0,
            'merge' => $ok('merge') && $only('merge', ['feed', 'flash']) && ($props('merge')['feed'] ?? null) === self::FEED_NEXT
                && ($page('merge')['mergeProps'] ?? null) === ['feed'] && ($page('merge')['matchPropsOn'] ?? null) === ['feed.id'] && ! isset($page('merge')['deepMergeProps'])
                && $ok('merge_reset') && ($props('merge_reset')['feed'] ?? null) === self::FEED
                && ! isset($page('merge_reset')['mergeProps']) && ! isset($page('merge_reset')['matchPropsOn']),
            'deep-merge' => $ok('deep') && $only('deep', ['chat', 'flash']) && self::same($props('deep')['chat'] ?? null, self::CHAT_NEXT)
                && ($page('deep')['deepMergeProps'] ?? null) === ['chat'] && ! isset($page('deep')['mergeProps']),
            'once' => $ran('first', 'plans') === 1 && is_int($props('first')['plans']['issue'] ?? null)
                && ($first['onceProps']['plans']['prop'] ?? null) === 'plans' && is_int($expires) && is_int($at) && abs($expires - $at - 3_600_000) < 60_000
                && $ok('once_known') && ! array_key_exists('plans', $props('once_known')) && $ran('once_known', 'plans') === 0
                && ($known['onceProps']['plans']['prop'] ?? null) === 'plans',
            'scroll' => $scroll('scroll_first', null, 1, 2) && $scroll('scroll_next', 1, 2, 3) && $scroll('scroll_previous', null, 1, 2) && $scroll('scroll_reset', null, 1, 2, true)
                && ($page('scroll_next')['mergeProps'] ?? null) === ['posts.data'] && ! isset($page('scroll_next')['prependProps'])
                && ($page('scroll_previous')['prependProps'] ?? null) === ['posts.data'] && ! isset($page('scroll_previous')['mergeProps'])
                && ! isset($page('scroll_reset')['mergeProps']) && ! isset($page('scroll_reset')['prependProps']),
            // A client that names no version is on an old build too, and only a
            // GET may be answered with a reload: a write would be lost.
            'stale-default' => ($unversioned['status'] ?? null) === 409 && ($unversioned['headers']['x-inertia-location'] ?? null) === '/users?tab=2'
                && ($unversioned['headers']['x-inertia-version'] ?? null) === 'build-one' && ($unversioned['handler_delta'] ?? null) === 0
                && ($unversioned['body'] ?? null) === '' && ($write['status'] ?? null) === 200 && ($write['data']['component'] ?? null) === 'Form',
        ];
    }

    /** What the real client did with it. @return array<string,bool> */
    private static function browser(array $capture): array
    {
        $rows = (array) ($capture['browser']['props'] ?? []);
        $props = static fn (string $row): array => (array) ($rows[$row]['props'] ?? []);
        $asked = array_column((array) ($rows['deferred_requests'] ?? []), 'partial_data');
        sort($asked);
        $issue = $props('deferred')['plans']['issue'] ?? null;
        $scrolled = array_map(static fn ($r): array => [$r['page'] ?? null, $r['intent'] ?? null], (array) ($rows['scroll_requests'] ?? []));
        $flash = $props('deferred')['flash'] ?? null;

        return [
            // The hostile text reached a real page and did not run.
            'page-escaping' => array_key_exists('injected', $rows) && $rows['injected'] === null
                && ($capture['browser']['first']['props']['unsafe'] ?? null) === InertiaServerChecks::UNSAFE,
            'optional' => ! array_key_exists('audit', $props('deferred')) && ($props('optional')['audit'] ?? null) === 'audit log'
                && ($props('optional')['stats'] ?? null) === '42 users',
            'always' => is_int($flash) && is_int($props('optional')['flash'] ?? null) && $props('optional')['flash'] > $flash,
            // The client fetches each group by itself, after a page that had neither.
            'defer' => $asked === ['chart', 'stats'] && ($props('deferred')['stats'] ?? null) === '42 users' && ($props('deferred')['chart'] ?? null) === [3, 1, 2],
            'merge' => ($props('merge')['feed'] ?? null) === [self::FEED[0], ...self::FEED_NEXT],
            'deep-merge' => self::same($props('deep')['chat'] ?? null, ['meta' => ['room' => 'lobby', 'unread' => 1], 'messages' => ['first', 'second']]),
            'once' => is_int($issue) && ($rows['once']['component'] ?? null) === 'Plans' && ($props('once')['plans']['issue'] ?? null) === $issue
                && ($rows['once']['except_once'] ?? null) === 'plans' && ($rows['once']['plans_delta'] ?? null) === 0,
            'scroll' => ($props('scroll_start')['posts']['data'] ?? null) === self::posts(2)
                && ($props('scroll_all')['posts']['data'] ?? null) === [...self::posts(1), ...self::posts(2), ...self::posts(3)]
                && $scrolled === [['1', 'prepend'], ['3', 'append']],
        ];
    }

    /** @return list<array{id:int}> two posts to a page */
    private static function posts(int $page): array
    {
        return [['id' => $page * 2 - 1], ['id' => $page * 2]];
    }

    /** Equal, whatever order an object's members are in. A list keeps its order. */
    private static function same(mixed $a, mixed $b): bool
    {
        if (! is_array($a) || ! is_array($b)) {
            return $a === $b;
        }
        if (array_is_list($a) !== array_is_list($b) || count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $key => $value) {
            if (! array_key_exists($key, $b) || ! self::same($value, $b[$key])) {
                return false;
            }
        }

        return true;
    }
}
