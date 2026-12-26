<?php

declare(strict_types=1);

namespace App\Lab\InertiaServer;

/** Judge observations independently of any verdict supplied by a driver. */
final class InertiaServerChecks
{
    /** The hostile text both hosts put in the first page's props. */
    public const UNSAFE = '</script><script data-lab-page>globalThis.__page_injected=1</script>&\'"';

    /**
     * @param  string  $conflict  the reason phrase this host gives a 409, as Chrome prints it
     * @param  array<string,bool>  $also  verdicts one package adds, or judges by its own contract
     */
    public static function evaluate(array $capture, string $conflict = 'X', array $also = []): array
    {
        $http = (array) ($capture['http'] ?? []);
        $browser = (array) ($capture['browser'] ?? []);
        $first = (array) ($browser['first'] ?? []);
        $visit = (array) ($browser['visit'] ?? []);
        $props = (array) ($browser['partial_http']['data']['props'] ?? []);
        $nonce = $first['nonce'] ?? null;
        $reload = (array) ($browser['stale'] ?? []);
        $independent = self::httpVerdicts($capture);
        $redirects = $independent['redirects'];
        foreach (['PUT', 'DELETE'] as $method) {
            $row = (array) ($browser['redirects'][$method] ?? []);
            $redirects = $redirects && ($row['status'] ?? null) === 303 && ($row['location'] ?? null) === '/users'
                && ($row['final_method'] ?? null) === 'GET' && ($row['client']['component'] ?? null) === 'Users';
        }
        $verdicts = [
            'first-load' => $independent['first-load'] && ($capture['schema'] ?? null) === 'flabs.inertia-server.v1'
                && ($first['component'] ?? null) === 'Home' && ($first['props']['title'] ?? null) === 'Start' && ($first['text'] ?? null) === 'Start'
                && ($first['url'] ?? null) === '/' && ($first['version'] ?? null) === 'build-one' && is_string($nonce) && $nonce !== '',
            'visit' => $independent['visit'] && ($visit['component'] ?? null) === 'Users' && ($visit['text'] ?? null) === 'Users'
                && ($visit['request_inertia'] ?? null) === 'true' && is_string($nonce) && ($visit['nonce'] ?? null) === $nonce,
            'partial' => $independent['partial'] && ($browser['partial']['props']['counter'] ?? null) === ($props['counter'] ?? null)
                && ($browser['partial']['props']['title'] ?? null) === 'Users',
            'form-errors' => $independent['form-errors'] && ($browser['form']['component'] ?? null) === 'Form'
                && ($browser['form']['errors'] ?? null) === ['name' => 'Name required', 'address.city' => 'City required'],
            'redirects' => $redirects,
            'stale-version' => $independent['stale-version'] && ($reload['version'] ?? null) === 'build-two'
                && is_string($reload['nonce'] ?? null) && $reload['nonce'] !== ''
                && is_string($reload['previous_nonce'] ?? null) && $reload['nonce'] !== $reload['previous_nonce']
                && in_array(409, (array) ($reload['statuses'] ?? []), true) && in_array(200, (array) ($reload['statuses'] ?? []), true),
            'back' => $independent['back'],
            'location' => $independent['location'],
            'infrastructure' => $independent['http-infrastructure'] && ($capture['driver_exit'] ?? null) === 0
                && ($capture['errors'] ?? null) === [] && self::consoleIsExpected($capture, $conflict) && ($capture['page_errors'] ?? null) === [],
        ];
        foreach (['title-escaping', 'page-escaping', 'vary', 'plain-partial', 'plain-location', 'back-port'] as $id) {
            $verdicts[$id] = $independent[$id];
        }

        return self::judge(array_replace($verdicts, $also));
    }

    /** HTTP observations survive a missing or failed browser, without a client shim. */
    public static function evaluateHttp(array $capture, array $also = []): array
    {
        return self::judge(array_replace(self::httpVerdicts($capture), $also));
    }

    private static function httpVerdicts(array $capture): array
    {
        $http = (array) ($capture['http'] ?? []);
        $first = (array) ($http['first'] ?? []);
        $visit = (array) ($http['visit'] ?? []);
        $partial = (array) ($http['partial'] ?? []);
        $stale = (array) ($http['stale'] ?? []);
        $plain = (array) ($http['plain_partial'] ?? []);
        $errors = ['name' => 'Name required', 'address.city' => 'City required'];
        $redirects = true;
        foreach (['PUT', 'DELETE'] as $method) {
            $redirects = $redirects && ($http['redirects'][$method]['status'] ?? null) === 303
                && ($http['redirects'][$method]['location'] ?? null) === '/users';
        }
        $pageSource = $first['page_source'] ?? null;
        $escapedPage = is_string($pageSource);
        foreach (['\\u003c', '\\u003e', '\\u0026', '\\u0027'] as $escape) {
            $escapedPage = $escapedPage && str_contains(strtolower((string) $pageSource), $escape);
        }
        $escapedPage = $escapedPage && ! str_contains((string) $pageSource, '<') && ! str_contains((string) $pageSource, '>')
            && ! str_contains((string) $pageSource, '&') && ! str_contains((string) $pageSource, "'")
            && ($first['page']['props']['unsafe'] ?? null) === self::UNSAFE;
        $origin = parse_url((string) ($capture['origin'] ?? ''));
        $referer = parse_url((string) ($http['back']['port']['referer'] ?? ''));
        $portBound = is_array($origin) && is_array($referer) && ($origin['scheme'] ?? null) === 'http'
            && ($origin['host'] ?? null) === '127.0.0.1' && ($referer['scheme'] ?? null) === 'http'
            && ($referer['host'] ?? null) === '127.0.0.1' && is_int($origin['port'] ?? null) && is_int($referer['port'] ?? null)
            && $origin['port'] !== $referer['port'];

        return [
            'first-load' => ($first['status'] ?? null) === 200 && str_contains((string) ($first['headers']['content-type'] ?? ''), 'text/html')
                && ($first['page']['component'] ?? null) === 'Home' && ($first['page']['props']['title'] ?? null) === 'Start',
            'visit' => ($visit['status'] ?? null) === 200 && ($visit['headers']['x-inertia'] ?? null) === 'true'
                && ($visit['data']['component'] ?? null) === 'Users',
            'partial' => ($partial['status'] ?? null) === 200 && ($partial['headers']['x-inertia'] ?? null) === 'true'
                && array_keys((array) ($partial['data']['props'] ?? [])) === ['counter'] && is_int($partial['data']['props']['counter'] ?? null) && $partial['data']['props']['counter'] > 1,
            'form-errors' => ($http['form']['status'] ?? null) === 200 && ($http['form']['data']['props']['errors'] ?? null) === $errors,
            'redirects' => $redirects,
            'stale-version' => ($stale['status'] ?? null) === 409 && ($stale['headers']['x-inertia-location'] ?? null) === '/users'
                && ($stale['headers']['x-inertia-version'] ?? null) === 'build-one' && ($stale['handler_delta'] ?? null) === 0,
            'back' => ($http['back']['same']['status'] ?? null) === 303 && ($http['back']['same']['location'] ?? null) === '/form?x=1'
                && ($http['back']['foreign']['status'] ?? null) === 303 && ($http['back']['foreign']['location'] ?? null) === '/fallback',
            'location' => self::locations((array) ($http['location'] ?? []), 409),
            'title-escaping' => str_contains((string) ($first['body'] ?? ''), '<title>Protocol &lt;&amp;&gt; fixture</title>'),
            'page-escaping' => $escapedPage,
            'vary' => self::varies($first) && self::varies($visit),
            'plain-partial' => ($plain['status'] ?? null) === 200 && str_contains((string) ($plain['headers']['content-type'] ?? ''), 'text/html')
                && ! isset($plain['headers']['x-inertia']) && ($plain['page']['component'] ?? null) === 'Users'
                && ($plain['page']['props']['title'] ?? null) === 'Users' && is_int($plain['page']['props']['counter'] ?? null)
                && ($plain['page']['props']['omitted'] ?? null) === 'not requested',
            'plain-location' => self::locations((array) ($http['plain_location'] ?? []), 302),
            'back-port' => $portBound && ($http['back']['port']['status'] ?? null) === 303 && ($http['back']['port']['location'] ?? null) === '/fallback',
            'http-infrastructure' => ($capture['schema'] ?? null) === 'flabs.inertia-server.v1' && ($capture['http_complete'] ?? null) === true
                && ($capture['http_errors'] ?? null) === [] && ($capture['host_exit'] ?? null) === 0 && ($capture['port_closed'] ?? null) === true
                && ($capture['host_errors'] ?? null) === [],
        ];
    }

    private static function varies(array $response): bool
    {
        return in_array('x-inertia', array_map('trim', explode(',', strtolower((string) ($response['headers']['vary'] ?? '')))), true);
    }

    private static function locations(array $rows, int $validStatus): bool
    {
        $indexed = array_column($rows, null, 'id');
        if (count($rows) !== 9 || count($indexed) !== 9) {
            return false;
        }
        foreach (['external' => 'https://example.invalid/guide', 'relative' => '/users'] as $id => $target) {
            if (($indexed[$id]['status'] ?? null) !== $validStatus || ($indexed[$id]['location'] ?? null) !== $target) {
                return false;
            }
        }
        foreach (['script', 'data', 'vbs', 'cr', 'lf', 'tab', 'nul'] as $id) {
            if (($indexed[$id]['status'] ?? null) !== 422 || ! array_key_exists('location', $indexed[$id] ?? []) || $indexed[$id]['location'] !== null) {
                return false;
            }
        }

        return true;
    }

    private static function judge(array $verdicts): array
    {
        $steps = $failures = [];
        foreach ($verdicts as $id => $pass) {
            $steps[] = ['id' => $id, 'index' => count($steps), 'call' => $id, 'by' => 'lab', 'pass' => $pass,
                'problems' => $pass ? [] : ['Required independent observations are missing or disagree.'],
                'text' => $pass ? 'Observed protocol contract satisfied.' : 'Missing or disagreeing evidence.'];
            if (! $pass) {
                $failures[] = ['check' => $id, 'step' => null, 'detail' => 'Required independent observations are missing or disagree.'];
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    private static function consoleIsExpected(array $capture, string $conflict): bool
    {
        $raw = $capture['console_errors'] ?? null;
        $events = $capture['console_events'] ?? null;
        if (! is_array($raw) || ! is_array($events) || $raw !== array_column($events, 'text')) {
            return false;
        }
        if ($raw === []) {
            return true;
        }
        // Retain Chrome's intentional HTTP 409 diagnostic. It counts as
        // expected only when bound to the tested transaction and completed
        // hard reload; no JavaScript error or unrelated HTTP failure is hidden.
        if (count($events) !== 1 || $raw !== ['Failed to load resource: the server responded with a status of 409 ('.$conflict.')']) {
            return false;
        }
        $stale = (array) ($capture['browser']['stale'] ?? []);
        $url = $stale['request_url'] ?? null;
        if (! is_string($url) || preg_match('#^http://127\\.0\\.0\\.1:[1-9][0-9]{0,4}/users$#', $url) !== 1
            || ($events[0]['url'] ?? null) !== $url || ($stale['version'] ?? null) !== 'build-two'
            || ($stale['statuses'] ?? null) !== [409, 200]) {
            return false;
        }
        foreach ((array) ($stale['responses'] ?? []) as $response) {
            if (($response['url'] ?? null) === $url && ($response['status'] ?? null) === 409
                && ($response['method'] ?? null) === 'GET' && ($response['location'] ?? null) === '/users'
                && ($response['version'] ?? null) === 'build-two') {
                return true;
            }
        }

        return false;
    }
}
