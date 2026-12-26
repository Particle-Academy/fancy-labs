<?php

declare(strict_types=1);

namespace App\Lab\Pixel;

/**
 * Judges a `pixel` run: what the browser showed and the collector received
 * (lanes/pixel/driver.mjs) and what HeuristicsPixelDetector answered
 * (lanes/pixel/detect.php), against what the use case says must happen.
 *
 * The expectations come from the owner's ruling (q_4b32212d: the badge says
 * "Powered by Fancy", and sites carrying "Powered by Fancy UI" keep
 * verifying), from fancy-pixel's documented wire contract (the liveness beacon
 * is exactly siteKey, style, mode, visible, path, ts) and from the host page
 * the driver serves (five pixels, which button is clicked). None is captured
 * from a run of any version: a check whose answer came from the code under test
 * would pass whatever that code did.
 *
 * The published fancy-pixel 0.4.0 fails `wordmark` and `accessible-name` and
 * nothing else; the published fancy-heuristics 0.6.0 fails `detector-current`
 * and nothing else. tests/Feature/PixelBenchmarkTest pins both.
 */
final class PixelChecks
{
    public const STEPS = [
        'candidate-loaded',
        'embed-mounted',
        'wordmark',
        'accessible-name',
        'styles',
        'shown-event',
        'liveness-beacon',
        'analytics-collect',
        'consent-denied',
        'badge-only-silent',
        'detector-current',
        'detector-legacy',
        'detector-discriminates',
    ];

    public const WORDMARK = 'Powered by Fancy';

    public const NAME = 'Fancy';

    public const HREF = 'https://ui.particle.academy';

    /** The site key of the consented script-tag embed (lanes/pixel/driver.mjs). */
    public const SITE = 'lab-site';

    /** The site key of the embed that gives no consent. */
    public const DENIED = 'lab-denied';

    /** The button the visitor clicks on the embed page, by its accessible name. */
    public const CLICKED = 'Start a trial';

    /** Every pixel the host pages mount: [siteKey, style, mode], sorted by site key. */
    public const SHOWN = [
        ['lab-badge', 'badge', 'placed'],
        ['lab-beacon', 'beacon', 'placed'],
        ['lab-denied', 'badge', 'floating'],
        ['lab-mark', 'mark', 'placed'],
        ['lab-site', 'badge', 'floating'],
    ];

    /** The liveness beacon's frozen wire contract. */
    public const BEACON_FIELDS = ['mode', 'path', 'siteKey', 'style', 'ts', 'visible'];

    /** What the detector must answer for each input lanes/pixel/detect.php gives it. */
    public const VERDICTS = [
        'detector-current' => ['current' => true, 'rendered' => true],
        'detector-legacy' => ['legacy' => true],
        'detector-discriminates' => ['other_brand' => false, 'longer_word' => false, 'hyphenated' => false, 'plain' => false, 'page' => true],
    ];

    /**
     * @param  array<string,mixed>  $driver  lanes/pixel/driver.mjs's result
     * @param  array<string,mixed>  $detection  lanes/pixel/detect.php's result
     * @return array{steps: list<array{index:int, call:string, by:string, pass:bool, problems:list<string>, text:string}>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver, array $detection, int $offset = 0): array
    {
        $observed = is_array($driver['observations'] ?? null) ? $driver['observations'] : [];
        $steps = [];
        $failures = [];

        foreach (self::STEPS as $index => $call) {
            $problems = self::problems($call, $observed, $driver, $detection);
            $by = str_starts_with($call, 'detector-') ? 'php' : 'browser';
            $shown = match ($call) {
                'candidate-loaded' => ['fancy-pixel' => $driver['version'] ?? null, 'bundle' => $driver['bundle'] ?? null,
                    'fancy-heuristics' => ['version' => $detection['version'] ?? null, 'reference' => $detection['reference'] ?? null]],
                'embed-mounted' => $observed['embed'] ?? null,
                'accessible-name' => $observed['labels'] ?? null,
                'shown-event' => $observed['shown'] ?? null,
                'liveness-beacon' => self::requests($observed, 'embed', '/heuristics/pixel'),
                'analytics-collect' => array_map(static fn (array $q): array => array_column((array) ($q['body']['events'] ?? []), 'name'), self::requests($observed, 'embed', '/heuristics/collect')),
                'consent-denied' => ['denied' => $observed['denied'] ?? null, 'requests' => self::requests($observed, 'denied', null)],
                'badge-only-silent' => self::requests($observed, 'styles', null),
                'detector-current', 'detector-legacy', 'detector-discriminates' => array_intersect_key((array) ($detection['verdicts'] ?? []), self::VERDICTS[$call]),
                default => $observed[$call] ?? null,
            };
            $steps[] = ['index' => $offset + $index, 'call' => $call, 'by' => $by, 'pass' => $problems === [], 'problems' => $problems,
                'text' => json_encode($shown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''];
            foreach ($problems as $problem) {
                $failures[] = ['check' => $call, 'step' => $offset + $index, 'detail' => $problem];
            }
        }

        foreach ((array) ($driver['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'driver', 'step' => null, 'detail' => (string) $error];
        }
        foreach ((array) ($detection['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'detector', 'step' => null, 'detail' => (string) $error];
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /**
     * @param  array<string,mixed>  $observed
     * @param  array<string,mixed>  $driver
     * @param  array<string,mixed>  $detection
     * @return list<string>
     */
    private static function problems(string $call, array $observed, array $driver, array $detection): array
    {
        if ($call === 'candidate-loaded') {
            $problems = [];
            if ((string) ($driver['version'] ?? '') === '') {
                $problems[] = 'the run did not record the fancy-pixel version it loaded';
            }
            $served = (string) ($driver['bundle']['served_sha256'] ?? '');
            if ($served === '' || $served !== (string) ($driver['bundle']['installed_sha256'] ?? '')) {
                $problems[] = 'the browser must be served the fancy-pixel bundle that is installed, byte for byte';
            }
            if ((string) ($detection['version'] ?? '') === '' || (string) ($detection['reference'] ?? '') === '') {
                $problems[] = 'the run did not record the fancy-heuristics version and commit it loaded';
            }

            return $problems;
        }

        if (str_starts_with($call, 'detector-')) {
            $verdicts = $detection['verdicts'] ?? null;
            if (! is_array($verdicts)) {
                return ['never observed: the detector recorded no verdicts'];
            }
            $problems = [];
            foreach (self::VERDICTS[$call] as $input => $want) {
                $got = $verdicts[$input] ?? null;
                if ($got !== $want) {
                    $problems[] = 'HeuristicsPixelDetector must answer '.json_encode($want)." for {$input} (".json_encode($detection['inputs'][$input] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'), got '.json_encode($got);
                }
            }

            return $problems;
        }

        $key = match ($call) {
            'embed-mounted' => 'embed',
            'accessible-name' => 'labels',
            'shown-event' => 'shown',
            'liveness-beacon', 'analytics-collect' => 'requests',
            'consent-denied' => 'denied',
            'badge-only-silent' => 'styles',
            default => $call,
        };
        if (! array_key_exists($key, $observed)) {
            return ["never observed: the driver recorded nothing for {$key}"];
        }
        $got = $observed[$key];
        if (is_array($got) && isset($got['error'])) {
            return ["{$call}: the driver could not observe it: ".$got['error']];
        }

        return match ($call) {
            'embed-mounted' => self::embed((array) $got),
            'wordmark' => self::wordmark((array) $got),
            'accessible-name' => self::labels((array) $got),
            'styles' => self::styles((array) $got),
            'shown-event' => self::shown((array) $got),
            'liveness-beacon' => self::beacon($observed),
            'analytics-collect' => self::collect($observed),
            'consent-denied' => self::denied($observed),
            'badge-only-silent' => self::silent($observed),
            default => ["no check for {$call}"],
        };
    }

    /** @return list<string> */
    private static function embed(array $e): array
    {
        $problems = [];
        if (($e['hosts'] ?? null) !== 1) {
            $problems[] = 'the script-tag embed must mount exactly one pixel; found '.json_encode($e['hosts'] ?? null);
        }
        if (($e['style'] ?? null) !== 'badge' || ($e['mode'] ?? null) !== 'floating') {
            $problems[] = 'the embed asked for a floating badge; it mounted '.json_encode([$e['style'] ?? null, $e['mode'] ?? null]);
        }
        if (($e['shadow'] ?? null) !== 'open') {
            $problems[] = 'the pixel renders in an open shadow root, so host CSS cannot hide it; found '.json_encode($e['shadow'] ?? null);
        }
        if (! self::sized($e) || ($e['in_viewport'] ?? null) !== true) {
            $problems[] = 'the floating badge must have a non-zero box inside the viewport';
        }
        if (($e['page_errors'] ?? null) !== []) {
            $problems[] = 'the host page must raise no error: '.json_encode($e['page_errors'] ?? null, JSON_UNESCAPED_SLASHES);
        }

        return $problems;
    }

    /** @return list<string> */
    private static function wordmark(array $w): array
    {
        $problems = [];
        if (($w['text'] ?? null) !== self::WORDMARK) {
            $problems[] = 'the badge must read exactly "'.self::WORDMARK.'" (owner ruling q_4b32212d); it reads '.json_encode($w['text'] ?? null, JSON_UNESCAPED_UNICODE);
        }
        if (($w['name'] ?? null) !== self::NAME) {
            $problems[] = 'the name part must read exactly "'.self::NAME.'"; it reads '.json_encode($w['name'] ?? null, JSON_UNESCAPED_UNICODE);
        }

        return $problems;
    }

    /** @return list<string> */
    private static function labels(array $labels): array
    {
        $problems = [];
        foreach (['embed', 'badge', 'mark', 'beacon'] as $which) {
            if (($labels[$which] ?? null) !== self::WORDMARK) {
                $problems[] = "the {$which} link's accessible name must be exactly \"".self::WORDMARK.'"; it is '.json_encode($labels[$which] ?? null, JSON_UNESCAPED_UNICODE);
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function styles(array $styles): array
    {
        $problems = [];
        foreach (['badge', 'mark', 'beacon'] as $style) {
            $s = $styles[$style] ?? null;
            if (! is_array($s)) {
                $problems[] = "the {$style} style never rendered";

                continue;
            }
            if (($s['style'] ?? null) !== $style || ($s['in_slot'] ?? null) !== true) {
                $problems[] = "the {$style} style must render as {$style} inside its own placed slot";
            }
            if (! self::sized($s)) {
                $problems[] = "the {$style} style must have a non-zero box";
            }
            if (($s['href'] ?? null) !== self::HREF) {
                $problems[] = "the {$style} style must link to ".self::HREF.'; it links to '.json_encode($s['href'] ?? null, JSON_UNESCAPED_SLASHES);
            }
            $text = (string) ($s['text'] ?? '');
            $ok = match ($style) {
                'badge' => ($s['glyph'] ?? null) === true && str_starts_with($text, 'Powered by '),
                'mark' => ($s['glyph'] ?? null) === true && $text === '',
                'beacon' => ($s['dot'] ?? null) === true && ($s['ring'] ?? null) === true && $text === '',
            };
            if (! $ok) {
                $problems[] = match ($style) {
                    'badge' => 'the badge style shows its glyph and its wordmark',
                    'mark' => 'the mark style shows its glyph and no text',
                    'beacon' => 'the beacon style shows its dot and pulse ring and no text',
                }.'; observed '.json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function shown(array $shown): array
    {
        $got = array_map(static fn (mixed $s): array => is_array($s) ? [(string) ($s['siteKey'] ?? ''), (string) ($s['style'] ?? ''), (string) ($s['mode'] ?? '')] : [], $shown);
        sort($got);
        $hosts = array_filter($shown, static fn (mixed $s): bool => is_array($s) && ($s['host'] ?? null) === true);

        if ($got !== self::SHOWN || count($hosts) !== count($shown)) {
            return ['fancy-pixel:shown must fire exactly once per pixel, carrying its host, style, mode and site key: expected '
                .json_encode(self::SHOWN).', got '.json_encode($got)];
        }

        return [];
    }

    /** @return list<string> */
    private static function beacon(array $observed): array
    {
        $beacons = array_values(array_filter(self::requests($observed, 'embed', '/heuristics/pixel'),
            static fn (array $q): bool => ($q['body']['siteKey'] ?? null) === self::SITE));
        if ($beacons === []) {
            return ['no liveness beacon reached the collector\'s /pixel for '.self::SITE];
        }
        $problems = [];
        foreach ($beacons as $i => $q) {
            $body = (array) ($q['body'] ?? []);
            $keys = array_keys($body);
            sort($keys);
            if ($keys !== self::BEACON_FIELDS) {
                $problems[] = "beacon {$i} must carry exactly ".implode(', ', self::BEACON_FIELDS).'; it carries '.implode(', ', $keys);
            }
            if (($q['method'] ?? null) !== 'POST' || ! str_starts_with((string) ($q['content_type'] ?? ''), 'application/json')) {
                $problems[] = "beacon {$i} must be POSTed as application/json; it was ".json_encode([$q['method'] ?? null, $q['content_type'] ?? null]);
            }
            if (($body['style'] ?? null) !== 'badge' || ($body['mode'] ?? null) !== 'floating' || ($body['path'] ?? null) !== '/embed' || ! is_int($body['ts'] ?? null)) {
                $problems[] = "beacon {$i} must name the badge, floating, on /embed, with a timestamp; it says ".json_encode($body, JSON_UNESCAPED_SLASHES);
            }
        }
        if (($beacons[0]['body']['visible'] ?? null) !== false) {
            $problems[] = 'the first beacon is the mount beacon, sent before visibility is confirmed (visible false)';
        }
        if (array_filter($beacons, static fn (array $q): bool => ($q['body']['visible'] ?? null) === true) === []) {
            $problems[] = 'no beacon confirmed the badge visible (visible true)';
        }

        return $problems;
    }

    /** @return list<string> */
    private static function collect(array $observed): array
    {
        $batches = self::requests($observed, 'embed', '/heuristics/collect');
        if ($batches === []) {
            return ['with consent granted, the bundled collector must send batches to /collect; none arrived'];
        }
        $problems = [];
        $events = [];
        foreach ($batches as $i => $q) {
            $body = (array) ($q['body'] ?? []);
            if (($body['schemaVersion'] ?? null) !== 2 || ($body['siteKey'] ?? null) !== self::SITE) {
                $problems[] = "batch {$i} must be schema 2 for ".self::SITE.'; it is '.json_encode(['schemaVersion' => $body['schemaVersion'] ?? null, 'siteKey' => $body['siteKey'] ?? null]);
            }
            $events = [...$events, ...array_values(array_filter((array) ($body['events'] ?? []), 'is_array'))];
        }
        if (array_filter($events, static fn (array $e): bool => ($e['name'] ?? null) === 'ui.view' && ($e['path'] ?? null) === '/embed') === []) {
            $problems[] = 'the batches must carry a ui.view of /embed';
        }
        if (array_filter($events, static fn (array $e): bool => ($e['name'] ?? null) === 'ui.activate'
            && ($e['target']['name'] ?? null) === self::CLICKED && ($e['target']['role'] ?? null) === 'button') === []) {
            $problems[] = 'the batches must carry a ui.activate naming the button "'.self::CLICKED.'" the visitor clicked; events were '
                .json_encode(array_column($events, 'name'));
        }

        return $problems;
    }

    /** @return list<string> */
    private static function denied(array $observed): array
    {
        $problems = [];
        if (($observed['denied']['clicked'] ?? null) !== true || ($observed['denied']['left'] ?? null) !== true) {
            $problems[] = 'the visitor on the no-consent page must click and leave the page, or "nothing was collected" proves nothing';
        }
        $requests = self::requests($observed, 'denied', null);
        if (array_filter($requests, static fn (array $q): bool => $q['path'] === '/heuristics/pixel' && ($q['body']['siteKey'] ?? null) === self::DENIED
            && ($q['body']['visible'] ?? null) === true) === []) {
            $problems[] = 'without consent the liveness beacon must still arrive, confirmed visible, for '.self::DENIED;
        }
        $collected = array_filter($requests, static fn (array $q): bool => $q['path'] === '/heuristics/collect');
        if ($collected !== []) {
            $problems[] = 'without consent nothing may reach /collect; '.count($collected).' batch(es) did';
        }

        return $problems;
    }

    /** @return list<string> */
    private static function silent(array $observed): array
    {
        $rendered = array_filter((array) ($observed['styles'] ?? []), 'is_array');
        if (count($rendered) !== 3) {
            return ['the three badge-only style demos must render before their silence means anything'];
        }
        $requests = self::requests($observed, 'styles', null);

        return $requests === [] ? [] : ['a pixel with no endpoint must send nothing; the collector received '
            .json_encode(array_map(static fn (array $q): array => [$q['path'], $q['body']['siteKey'] ?? null], $requests), JSON_UNESCAPED_SLASHES)];
    }

    private static function sized(array $s): bool
    {
        return is_numeric($s['width'] ?? null) && is_numeric($s['height'] ?? null) && $s['width'] > 0 && $s['height'] > 0;
    }

    /**
     * The collector's requests in one phase, optionally on one path.
     *
     * @return list<array<string,mixed>>
     */
    private static function requests(array $observed, string $phase, ?string $path): array
    {
        return array_values(array_filter((array) ($observed['requests'] ?? []), static fn (mixed $q): bool => is_array($q)
            && ($q['phase'] ?? null) === $phase && ($path === null || ($q['path'] ?? null) === $path)));
    }
}
