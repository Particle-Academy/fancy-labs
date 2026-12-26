<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

use ParticleAcademy\Conformance\Conformance;
use RuntimeException;

/** Shared expectations are loaded here, never supplied by a browser or a candidate. */
final class CollectorConformance
{
    public const SUITE = 'heuristics/collector';

    public const VERSION = '0.71.0';

    public const REQUIREMENT = '- shared browser rows: run all five heuristics/collector cases 0013-0017 from fancy-conformance 0.71.0 in fresh browser contexts for each built entry; compare raw bodies with the shared expected values for default denial, an initial view, withdrawal before flush, title/control bounds and form-value privacy. Report the exact row IDs and count; a missing row or missing own-code execution fails.';

    public const IDS = ['0013-consent-denied-by-default', '0014-consent-enables-one-view', '0015-withdrawal-drops-unsent-events',
        '0016-bounded-title-and-control-name', '0017-form-values-never-label-controls'];

    public static function rows(): array
    {
        if (Conformance::version() !== self::VERSION) {
            throw new RuntimeException('The collector requires fancy-conformance '.self::VERSION.'.');
        }
        $rows = array_values(array_filter(Conformance::cases(self::SUITE), static fn (array $row): bool => ($row['input']['operation'] ?? null) === 'browser'));
        if (array_column($rows, 'id') !== self::IDS) {
            throw new RuntimeException('The shared collector browser row inventory changed.');
        }

        return $rows;
    }

    public static function job(): array
    {
        return ['suite' => self::SUITE, 'version' => self::VERSION, 'row_ids' => self::IDS, 'row_count' => count(self::IDS),
            'cases' => array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['id', 'input'])), self::rows())];
    }

    /** Named checks for both built entries, with strict completeness before any row verdict. */
    public static function checks(array $result, array $fixture): array
    {
        $expected = self::rows();
        $capture = $result['conformance'] ?? [];
        $complete = ($capture['suite'] ?? null) === self::SUITE && ($capture['version'] ?? null) === self::VERSION
            && ($capture['row_ids'] ?? null) === self::IDS && ($capture['row_count'] ?? null) === count(self::IDS)
            && array_keys((array) ($capture['variants'] ?? [])) === ['npm', 'script'];
        foreach (['npm', 'script'] as $variant) {
            $rows = $capture['variants'][$variant] ?? [];
            $complete = $complete && is_array($rows) && array_column($rows, 'id') === self::IDS && count($rows) === count(self::IDS);
        }
        $checks = ['conformance.inventory' => $complete];
        if (! $complete) {
            return $checks;
        }
        foreach (['npm', 'script'] as $variant) {
            foreach ($expected as $index => $row) {
                $observed = $capture['variants'][$variant][$index];
                $measurement = array_replace((array) ($result['measurements'] ?? []), [$variant => $observed['measurement'] ?? []]);
                $checks[$variant.'.'.$row['id']] = ($observed['errors'] ?? null) === []
                    && CollectorChecks::measured($measurement, $fixture)
                    && self::matches($observed, $row);
            }
        }

        return $checks;
    }

    private static function matches(array $observed, array $row): bool
    {
        $requests = $observed['requests'] ?? null;
        if (! is_array($requests) || (($row['expected']['events'] ?? null) === [] && $requests !== [])) {
            return false;
        }
        $events = $ids = [];
        foreach ($requests as $request) {
            $body = $request['body'] ?? null;
            if (! is_string($body) || str_contains($body, 'input-sentinel') || str_contains($body, 'container-sentinel')
                || ($request['status'] ?? null) !== 202 || ($request['response']['rejected'] ?? null) !== 0) {
                return false;
            }
            $batch = json_decode($body, true);
            if (! is_array($batch) || ! is_string($batch['batchId'] ?? null) || $batch['batchId'] === ''
                || ! is_array($batch['events'] ?? null) || ($request['response']['accepted'] ?? null) !== count($batch['events'])) {
                return false;
            }
            $decoded = json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (str_contains($decoded, 'input-sentinel') || str_contains($decoded, 'container-sentinel')) {
                return false;
            }
            foreach ($batch['events'] as $event) {
                if (! is_array($event) || ! is_string($event['eventId'] ?? null) || $event['eventId'] === '' || in_array($event['eventId'], $ids, true)) {
                    return false;
                }
                $ids[] = $event['eventId'];
                $events[] = ['name' => $event['name'] ?? null, 'kind' => $event['kind'] ?? null, 'actor' => $event['actor'] ?? null, 'path' => $event['path'] ?? null]
                    + (($event['name'] ?? null) === 'ui.view' ? ['title' => $event['title'] ?? null] : ['targetName' => $event['target']['name'] ?? null]);
            }
        }

        return Conformance::equals(['events' => $events], $row['expected']);
    }
}
