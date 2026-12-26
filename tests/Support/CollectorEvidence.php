<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Heuristics\CollectorConformance;
use App\Lab\Heuristics\CollectorFixture;

/** Hand-written protocol expectations; no package output is used to choose answers. */
final class CollectorEvidence
{
    public static function control(): array
    {
        $identity = ['name' => '@particle-academy/fancy-heuristics-js', 'version' => '0.5.0', 'commit' => str_repeat('a', 40), 'integrity' => 'sha512-fixture'];
        $fixture = ['identity' => $identity, 'script_has_import' => false, 'bundles' => [], 'modules' => []];
        $result = ['schema' => 'flabs.heuristics-collector.v1', 'errors' => [], 'browser_count' => 1, 'candidate' => $identity,
            'server' => ['name' => 'particle-academy/fancy-heuristics', 'version' => '0.9.0'],
            'origin' => 'http://localhost:4001', 'server_origin' => 'http://localhost:4002',
            'teardown' => ['host_exit' => 0, 'frontend_closed' => true, 'browser_closed' => true], 'measurements' => [], 'variants' => []];
        foreach (CollectorFixture::BUNDLES as $variant => $file) {
            $bundle = ['file' => $file, 'sha256' => str_repeat($variant === 'npm' ? 'b' : 'c', 64), 'bytes' => 100];
            $fixture['bundles'][$variant] = $bundle;
            $fixture['modules'][$file] = array_intersect_key($bundle, array_flip(['sha256', 'bytes']));
            $module = $bundle + ['functions' => [['functionName' => 'createCollector', 'ranges' => [['startOffset' => 10, 'endOffset' => 80, 'count' => 1]]]]];
            $result['measurements'][$variant] = $module + ['modules' => [$file => $module]];
            $consent = self::batch(['ui.view', 'ui.activate', 'engage.scroll', 'engage.time'], ['/home', '/home', '/home', '/home']);
            $consent += ['denied_requests' => [], 'denied_events' => []];
            $navigation = self::batch(array_fill(0, 4, 'ui.view'), ['/home', '/reset-password/:token', '/reset-password/:token', '/done']);
            $privacy = self::batch(['ui.view', 'ui.view'], ['/reset-password/:token', '/safe'], 'http://localhost:4001/reset-password/:token');
            $privacy['observed_referrer'] = 'http://localhost:4001/reset-password/ReferrerToken246813579';
            $exclusions = self::batch(['ui.view'], ['/safe'], 'http://localhost:4001/');
            $exclusions += ['denied_requests' => [], 'denied_events' => [], 'observed_referrer' => 'http://localhost:4001/reset-password/opaque'];
            $disabled = self::batch(['ui.view'], ['/reset-password/MadeUpToken123456789']);
            $result['variants'][$variant] = compact('consent', 'navigation', 'privacy', 'exclusions', 'disabled') + ['throwing' => ['requests' => [], 'events' => [], 'sessions' => []]];
        }

        $result['conformance'] = array_diff_key(CollectorConformance::job(), ['cases' => true]) + ['variants' => ['npm' => [], 'script' => []]];
        foreach (['npm', 'script'] as $variant) {
            foreach (CollectorConformance::rows() as $row) {
                $wire = [];
                foreach ($row['expected']['events'] as $index => $expected) {
                    $event = array_diff_key($expected, ['targetName' => true]) + ['eventId' => 'fixture-event-'.$index];
                    if (array_key_exists('targetName', $expected)) {
                        $event['target'] = ['name' => $expected['targetName']];
                    }
                    $wire[] = $event;
                }
                $requests = $wire === [] ? [] : [['body' => json_encode(['batchId' => 'fixture-batch', 'events' => $wire], JSON_THROW_ON_ERROR),
                    'status' => 202, 'response' => ['accepted' => count($wire), 'rejected' => 0]]];
                $result['conformance']['variants'][$variant][] = ['id' => $row['id'], 'requests' => $requests, 'errors' => [], 'measurement' => $result['measurements'][$variant]];
            }
        }

        return [$result, $fixture];
    }

    public static function batch(array $names, array $paths, ?string $referrer = null): array
    {
        $events = $wire = [];
        foreach ($names as $index => $name) {
            $events[] = ['name' => $name, 'path' => $paths[$index], 'session_id' => 'one-session', 'route_pattern' => '/invites/accept/:token'];
            $wire[] = ['name' => $name, 'path' => $paths[$index], 'route' => ['pattern' => '/invites/accept/:token']];
        }
        $batch = ['events' => $wire];
        if ($referrer !== null) {
            $batch['context'] = ['referrer' => $referrer];
        }

        return ['requests' => [['body' => json_encode($batch, JSON_THROW_ON_ERROR), 'status' => 202, 'response' => ['accepted' => count($events), 'rejected' => 0]]],
            'events' => $events, 'sessions' => [['referrer' => $referrer, 'events' => count($events), 'pageviews' => count(array_filter($names, fn ($n) => $n === 'ui.view'))]]];
    }
}
