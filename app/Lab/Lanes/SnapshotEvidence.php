<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use FancyFlow\Runtime\RunEvent;

/**
 * What a run's `lab_snapshot` nodes recorded, in one bounded shape for every engine.
 *
 * `lab_snapshot` emits nothing (`outputShape: []`) and returns null; what it
 * records rides the event stream as an info log whose detail is
 * `{snapshot: <label>, value: <in>}`. A run outcome that carries only `outputs`
 * therefore shows the reviewer `snap: null`, and the reviewer has to guess
 * whether anything was recorded. Run 1385 is what that costs: the python lane
 * failed on evidence identical to the node and rust lanes, which passed.
 *
 * Every runtime reports the snapshots it saw as `{node, label, value}` in run
 * order, at most `max_count` of them, with the rest counted as omitted. This
 * class is the ONE place the size bound is applied, whichever engine ran, so a
 * truncated value is the same bytes on every lane:
 *
 *     snapshots:          list<{node: ?string, label: string, value: mixed, bytes: int, truncated: bool}>
 *     snapshots_omitted:  int   (snapshots past max_count, not carried)
 *
 * `bytes` is the size of the value as JSON with its map keys sorted. Over
 * `max_value_bytes`, `value` becomes the first `max_value_bytes` bytes of that
 * JSON (cut on a UTF-8 boundary) and `truncated` is true.
 */
final class SnapshotEvidence
{
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /** @return array{max_count: int, max_value_bytes: int} */
    public static function limits(): array
    {
        return [
            'max_count' => max(0, (int) config('lab.snapshots.max_count', 20)),
            'max_value_bytes' => max(0, (int) config('lab.snapshots.max_value_bytes', 8192)),
        ];
    }

    /**
     * The snapshots in an in-process run's event stream.
     *
     * @param  iterable<RunEvent>  $events
     * @return array{snapshots: list<array<string,mixed>>, snapshots_omitted: int}
     */
    public static function fromEvents(iterable $events): array
    {
        $raw = [];

        foreach ($events as $event) {
            if ($event->type === RunEvent::LOG && self::isSnapshot($event->level, $event->message, $event->detail)) {
                $raw[] = ['node' => $event->nodeId, 'label' => $event->detail['snapshot'], 'value' => $event->detail['value']];
            }
        }

        return self::bound($raw, 0);
    }

    /**
     * Is this log event a `lab_snapshot` record?
     *
     * Matched on the exact shape the lab's executor emits, in every engine:
     * level `info`, message `snapshot: <label>`, detail `{snapshot, value}`.
     */
    public static function isSnapshot(?string $level, ?string $message, mixed $detail): bool
    {
        return $level === 'info'
            && is_array($detail)
            && is_string($detail['snapshot'] ?? null)
            && array_key_exists('value', $detail)
            && $message === 'snapshot: '.$detail['snapshot'];
    }

    /**
     * Apply the count and size limits to `{node, label, value}` entries.
     *
     * @param  list<mixed>  $raw
     * @param  int  $omitted  snapshots the producer already left out
     * @return array{snapshots: list<array<string,mixed>>, snapshots_omitted: int}
     */
    public static function bound(array $raw, int $omitted): array
    {
        $limits = self::limits();
        $raw = array_values(array_filter($raw, 'is_array'));
        $omitted = max(0, $omitted) + max(0, count($raw) - $limits['max_count']);
        $snapshots = [];

        foreach (array_slice($raw, 0, $limits['max_count']) as $entry) {
            $value = $entry['value'] ?? null;
            $json = (string) json_encode(self::sorted($value), self::JSON);
            $bytes = strlen($json);
            $truncated = $bytes > $limits['max_value_bytes'];

            $snapshots[] = [
                'node' => isset($entry['node']) ? (string) $entry['node'] : null,
                'label' => (string) ($entry['label'] ?? ''),
                'value' => $truncated ? mb_strcut($json, 0, $limits['max_value_bytes'], 'UTF-8') : $value,
                'bytes' => $bytes,
                'truncated' => $truncated,
            ];
        }

        return ['snapshots' => $snapshots, 'snapshots_omitted' => $omitted];
    }

    /** Map keys sorted at every depth, so the measure is the same whatever order an engine emitted. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $out = array_map(self::sorted(...), $value);

        if (! array_is_list($out)) {
            ksort($out, SORT_STRING);
        }

        return $out;
    }
}
