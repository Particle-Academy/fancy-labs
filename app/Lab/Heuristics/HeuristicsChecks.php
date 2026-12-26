<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

/** Recompute the verdict from the transport ledger and stored rows, never a driver's pass flag. */
final class HeuristicsChecks
{
    public static function evaluate(array $result): array
    {
        $state = (array) ($result['state'] ?? []);
        $origin = $result['origin'] ?? null;
        $denied = $result['denied_origin'] ?? null;
        $requests = (array) ($state['requests'] ?? []);
        $events = self::primary((array) ($state['events'] ?? []));
        $sessions = array_values(array_filter((array) ($state['sessions'] ?? []), static fn (array $s): bool => ($s['site_key'] ?? null) === 'browser-site'));
        $granted = static function (array $r) use ($origin): bool {
            $headers = (array) ($r['cors'] ?? []);
            $vary = array_map('strtolower', array_map('trim', explode(',', (string) ($headers['vary'] ?? ''))));
            $raw = (array) ($r['headers'] ?? []);

            return ($headers['access-control-allow-origin'] ?? null) === $origin
                && ($headers['access-control-allow-credentials'] ?? null) === 'true' && in_array('origin', $vary, true)
                && count(array_filter($raw, static fn (array $h): bool => strtolower($h[0]) === 'access-control-allow-origin')) === 1;
        };
        $options = array_values(array_filter($requests, static fn (array $r): bool => ($r['origin'] ?? null) === $origin && ($r['method'] ?? null) === 'OPTIONS' && ($r['path'] ?? null) === '/heuristics/collect'));
        $posts = array_values(array_filter($requests, static fn (array $r): bool => ($r['origin'] ?? null) === $origin && ($r['method'] ?? null) === 'POST' && ($r['path'] ?? null) === '/heuristics/collect'));
        $session = $sessions[0] ?? [];
        $heatmap = (array) ($state['heatmap'] ?? []);
        $pings = (array) ($state['pings'] ?? []);
        $deniedRequests = array_values(array_filter($requests, static fn (array $r): bool => ($r['origin'] ?? null) === $denied));
        $checks = [
            'instrument' => ($result['schema'] ?? null) === 'flabs.heuristics-browser.v1' && ($result['errors'] ?? null) === []
                && ($result['teardown']['host_exit'] ?? null) === 0 && ($result['teardown']['frontend_closed'] ?? null) === true
                && ($result['teardown']['browser_closed'] ?? null) === true
                && ($result['releases'] ?? null) === ['collector' => '0.4.0', 'pixel' => '0.6.0'],
            'cross-origin' => is_string($origin) && is_string($result['server_origin'] ?? null) && $origin !== $result['server_origin'],
            'cors' => $options !== [] && $posts !== [] && count(array_filter($options, static fn (array $r): bool => ($r['status'] ?? null) === 204 && $granted($r))) === count($options)
                && count(array_filter($posts, static fn (array $r): bool => ($r['status'] ?? null) === 202 && ($r['credential'] ?? null) === true && $granted($r))) === count($posts),
            'v2' => count($events) === 4 && array_column($events, 'schema_version') === [2, 2, 2, 2]
                && array_column($events, 'name') === ['ui.view', 'ui.activate', 'pointer.sample', 'pointer.sample']
                && count(array_unique(array_column($events, 'event_id'))) === 4
                && count(array_filter($events, static fn (array $e): bool => is_string($e['event_id'] ?? null) && $e['event_id'] !== '' && ($e['path'] ?? null) === '/fixture')) === 4,
            'session' => count($sessions) === 1 && ($session['session_id'] ?? null) === 'browser-session'
                && ($session['events'] ?? null) === 4 && ($session['pageviews'] ?? null) === 1 && ($session['duration_ms'] ?? null) === 2000
                && is_int($session['started_at'] ?? null) && is_int($session['last_event_at'] ?? null) && $session['last_event_at'] - $session['started_at'] === 2000
                && ($session['landing_path'] ?? null) === '/fixture' && ($session['exit_path'] ?? null) === '/fixture',
            'replay' => ($result['replay']['status'] ?? null) === 202 && ($result['replay']['body']['replayed'] ?? null) === true
                && ($result['replay']['body']['accepted'] ?? null) === 4 && ($result['replay']['body']['rejected'] ?? null) === 0
                && count(self::primary((array) ($result['before_replay']['events'] ?? []))) === 4
                && ($result['before_replay'] ?? null) === ($result['after_replay'] ?? false),
            'heatmap' => ($heatmap['grid_size'] ?? null) === 2 && ($heatmap['sample_count'] ?? null) === 3 && ($heatmap['max'] ?? null) === 2
                && ($heatmap['cells'] ?? null) == [['x' => 0, 'y' => 0, 'count' => 2, 'weight' => 1], ['x' => 1, 'y' => 1, 'count' => 1, 'weight' => 0.5]],
            'pixel-privacy' => count(array_filter($pings, static fn (array $p): bool => ($p['site_key'] ?? null) === 'pixel-site')) >= 1
                && count(array_filter($pings, static fn (array $p): bool => ($p['site_key'] ?? null) === 'pixel-adversarial')) === 1
                && count(array_filter($pings, static fn (array $p): bool => ($p['path'] ?? null) === '/fixture')) === count($pings),
            'ip-privacy' => ($state['database_no_raw_ip'] ?? null) === true && ($state['database_files_checked'] ?? 0) > 0 && ($state['database_size'] ?? 0) > 0
                && $pings !== [] && count(array_filter($pings, static fn (array $p): bool => preg_match('/^[0-9a-f]{64}$/', (string) ($p['ip_hash'] ?? '')) === 1)) === count($pings),
            'denied-origin' => ($result['denied_blocked'] ?? null) === true && $deniedRequests !== []
                && count(array_filter($deniedRequests, static fn (array $r): bool => ($r['method'] ?? null) === 'OPTIONS'
                    && ! isset($r['cors']['access-control-allow-origin']) && ! isset($r['cors']['access-control-allow-credentials']))) === count($deniedRequests),
        ];
        // Cross-origin is a precondition of the CORS check, not a tenth check.
        $checks['cors'] = $checks['cors'] && $checks['cross-origin'];
        unset($checks['cross-origin']);
        $steps = [];
        $failures = [];
        foreach ($checks as $name => $pass) {
            $steps[] = ['check' => $name, 'pass' => $pass];
            if (! $pass) {
                $failures[] = ['check' => $name, 'step' => null, 'detail' => 'The browser transport and stored-state evidence did not satisfy '.$name.'.'];
            }
        }

        return compact('steps', 'failures');
    }

    private static function primary(array $events): array
    {
        return array_values(array_filter($events, static fn (array $event): bool => ($event['site_key'] ?? null) === 'browser-site'));
    }
}
