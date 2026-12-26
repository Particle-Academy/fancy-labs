<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

/** Judge observed HTTP bodies and database rows; never trust a driver's verdict. */
final class CollectorChecks
{
    public static function measured(array $measurements, array $fixture): bool
    {
        foreach (CollectorFixture::BUNDLES as $variant => $file) {
            $observed = $measurements[$variant] ?? [];
            $bundle = $fixture['bundles'][$variant] ?? [];
            if (($observed['sha256'] ?? null) !== ($bundle['sha256'] ?? false) || ($observed['bytes'] ?? null) !== ($bundle['bytes'] ?? false)
                || ($observed['file'] ?? null) !== $file || ! is_array($observed['functions'] ?? null)) {
                return false;
            }
            $executed = false;
            foreach ((array) ($observed['modules'] ?? []) as $file => $module) {
                $expected = $fixture['modules'][$file] ?? [];
                if (($module['sha256'] ?? null) !== ($expected['sha256'] ?? false) || ($module['bytes'] ?? null) !== ($expected['bytes'] ?? false)) {
                    return false;
                }
                foreach ($module['functions'] as $function) {
                    foreach ((array) ($function['ranges'] ?? []) as $range) {
                        if (($function['functionName'] ?? '') !== '' && ($range['startOffset'] ?? 0) > 0
                            && ($range['endOffset'] ?? PHP_INT_MAX) <= $module['bytes'] && ($range['count'] ?? 0) > 0) {
                            $executed = true;
                        }
                    }
                }
            }
            if (! $executed) {
                return false;
            }
        }

        return true;
    }

    public static function evaluate(array $result, array $fixture, int $exit = 0): array
    {
        $checks = ['instrument' => $exit === 0 && ($result['schema'] ?? null) === 'flabs.heuristics-collector.v1'
            && ($result['errors'] ?? null) === [] && ($result['browser_count'] ?? null) === 1
            && ($result['teardown'] ?? null) === ['host_exit' => 0, 'frontend_closed' => true, 'browser_closed' => true]
            && ($result['server']['name'] ?? null) === 'particle-academy/fancy-heuristics'
            && is_string($result['server']['version'] ?? null)
            && self::loopback($result['origin'] ?? null) && self::loopback($result['server_origin'] ?? null)
            && $result['origin'] !== $result['server_origin'] && ($fixture['script_has_import'] ?? null) === false
            && ($result['candidate'] ?? null) === ($fixture['identity'] ?? false)
            && self::measured((array) ($result['measurements'] ?? []), $fixture)];
        foreach (['npm', 'script'] as $variant) {
            $cases = (array) ($result['variants'][$variant] ?? []);
            $consent = (array) ($cases['consent'] ?? []);
            $events = (array) ($consent['events'] ?? []);
            $names = array_column($events, 'name');
            sort($names);
            $wire = self::wire($consent);
            $wireNames = array_column($wire, 'name');
            sort($wireNames);
            $sessions = (array) ($consent['sessions'] ?? []);
            $checks[$variant.'.consent'] = ($consent['denied_requests'] ?? null) === [] && ($consent['denied_events'] ?? null) === []
                && $names === ['engage.scroll', 'engage.time', 'ui.activate', 'ui.view'] && $wireNames === $names
                && count(array_unique(array_column($events, 'session_id'))) === 1 && count($sessions) === 1
                && ($sessions[0]['events'] ?? null) === 4 && ($sessions[0]['pageviews'] ?? null) === 1 && self::accepted($consent);

            $nav = (array) ($cases['navigation'] ?? []);
            $views = array_values(array_filter((array) ($nav['events'] ?? []), static fn ($row): bool => ($row['name'] ?? null) === 'ui.view'));
            $checks[$variant.'.navigation'] = array_column($views, 'path') === ['/home', '/reset-password/:token', '/reset-password/:token', '/done']
                && count(self::wire($nav)) === 4 && count($nav['sessions'] ?? []) === 1 && ($nav['sessions'][0]['pageviews'] ?? null) === 4 && self::accepted($nav);

            $privacy = (array) ($cases['privacy'] ?? []);
            $tokens = ['MadeUpToken123456789', 'RouteSecret987654321', 'ReferrerToken246813579'];
            $safe = ! self::contains($privacy['requests'] ?? [], $tokens) && ! self::contains([$privacy['events'] ?? [], $privacy['sessions'] ?? []], $tokens);
            $wirePrivacy = self::wire($privacy);
            $checks[$variant.'.privacy'] = $safe && str_contains((string) ($privacy['observed_referrer'] ?? ''), $tokens[2])
                && in_array('/reset-password/:token', array_column($privacy['events'] ?? [], 'path'), true)
                && in_array('/invites/accept/:token', array_column($privacy['events'] ?? [], 'route_pattern'), true)
                && in_array('/reset-password/:token', array_column($wirePrivacy, 'path'), true)
                && count(array_filter($wirePrivacy, static fn ($row): bool => ($row['route']['pattern'] ?? null) === '/invites/accept/:token')) >= 1
                && count($privacy['sessions'] ?? []) >= 1 && self::accepted($privacy);

            $excluded = (array) ($cases['exclusions'] ?? []);
            $batches = self::batches($excluded);
            $checks[$variant.'.exclusions'] = ($excluded['denied_requests'] ?? null) === [] && ($excluded['denied_events'] ?? null) === []
                && str_contains((string) ($excluded['observed_referrer'] ?? ''), '/reset-password/opaque') && count($batches) >= 1
                && ($batches[0]['context']['referrer'] ?? null) === ($result['origin'] ?? '').'/'
                && ! self::contains([$excluded['requests'] ?? [], $excluded['events'] ?? [], $excluded['sessions'] ?? []], ['opaque'])
                && count($excluded['events'] ?? []) === 1 && count($excluded['sessions'] ?? []) === 1
                && ($excluded['sessions'][0]['referrer'] ?? null) === $result['origin'].'/' && self::accepted($excluded);

            $throwing = (array) ($cases['throwing'] ?? []);
            $disabled = (array) ($cases['disabled'] ?? []);
            $checks[$variant.'.policy'] = ($throwing['requests'] ?? null) === [] && ($throwing['events'] ?? null) === []
                && self::contains($disabled['requests'] ?? [], [$tokens[0]]) && count($disabled['events'] ?? []) === 1 && self::accepted($disabled);
        }
        $checks += CollectorConformance::checks($result, $fixture);
        $steps = $failures = [];
        foreach ($checks as $check => $pass) {
            $steps[] = compact('check', 'pass');
            if (! $pass) {
                $failures[] = ['check' => $check, 'detail' => 'The raw transport and stored-row evidence did not satisfy '.$check.'.'];
            }
        }

        return compact('steps', 'failures');
    }

    private static function loopback(mixed $origin): bool
    {
        return is_string($origin) && preg_match('~^http://(?:localhost|127\.0\.0\.1):[1-9][0-9]*$~D', $origin) === 1;
    }

    private static function contains(array $value, array $tokens): bool
    {
        $text = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        foreach ($tokens as $token) {
            if (str_contains($text, $token)) {
                return true;
            }
        }

        return false;
    }

    private static function batches(array $case): array
    {
        return array_values(array_filter(array_map(static fn ($request): mixed => json_decode((string) ($request['body'] ?? ''), true), (array) ($case['requests'] ?? [])), 'is_array'));
    }

    private static function wire(array $case): array
    {
        return array_merge([], ...array_map(static fn ($batch): array => (array) ($batch['events'] ?? []), self::batches($case)));
    }

    private static function accepted(array $case): bool
    {
        return ($case['requests'] ?? []) !== [] && count(array_filter($case['requests'], static fn ($request): bool => ($request['status'] ?? null) === 202
            && ($request['response']['rejected'] ?? null) === 0 && ($request['response']['accepted'] ?? 0) > 0)) === count($case['requests']);
    }
}
