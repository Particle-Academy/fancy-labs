<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Which built nodes carry a distinctive motif from Charlotte's worked examples
 * (owner, 2026-11-13). Paid runs showed builders copying the guide's examples
 * (a round stamp badge, a key-fact tile panel) onto unrelated briefs; this
 * puts a number on it for every website lane.
 *
 * The pool is Charlotte's own (`Charlotte\Design\Examples`, whose `reuse()` is
 * the authority on what a match is) when the installed Charlotte has one.
 * Older Charlotte releases carried exactly two fixed examples in the guide;
 * for those the two motifs are listed here with the same matching rule. The
 * result names its `source` and how many `motifs` it checked, because "0
 * reused" means nothing without the corpus it was measured against.
 */
final class MotifReuse
{
    private const CHARLOTTE = 'Charlotte\\Design\\Examples';

    /**
     * The guide's two examples before rotating examples (Charlotte up to
     * be192a2): type, layout and the base-style signature, normalised as
     * Charlotte's `Examples::shapeOf()` does.
     */
    public const LEGACY_MOTIFS = [
        ['example' => 'warm-local-shop', 'id' => 'hero-stamp', 'type' => 'shape', 'layout' => 'stack', 'signature' => ['radius' => '999px']],
        ['example' => 'clean-b2b-product', 'id' => 'hero-panel', 'type' => 'frame', 'layout' => 'grid', 'signature' => ['columns' => 2, 'border' => '1px solid', 'radius' => '16px']],
    ];

    /**
     * The headline (`count`, `hits`) is reuse of motifs from the examples the
     * session was actually SHOWN. Runs 547 to 550 counted the whole pool, and 4
     * of Opus's 5 hits were on examples that session never saw: a builder
     * cannot copy what it was not given, so those are coincidence, not copying.
     * The pool-wide count stays as `raw_count` / `raw_hits` (each hit marked
     * `shown`), secondary. When nothing records what the session was shown,
     * `count` is null: unmeasured, never a zero.
     *
     * @param  array<string,mixed>|object  $doc  a fancy-cms document, as stored or as arrays
     * @return array{source: string, motifs: int, examples: ?list<string>, examples_from: ?string, shown_motifs: ?int,
     *     count: ?int, hits: list<array{example: string, motif: string, node: string, by: string, shown: ?bool}>,
     *     raw_count: int, raw_hits: list<array{example: string, motif: string, node: string, by: string, shown: ?bool}>}
     */
    public static function measure(array|object $doc, ?string $charlotteSessionId = null): array
    {
        $doc = self::arrays($doc);
        if (class_exists(self::CHARLOTTE) && method_exists(self::CHARLOTTE, 'reuse') && method_exists(self::CHARLOTTE, 'motifs')) {
            $hits = (self::CHARLOTTE)::reuse($doc);
            $source = 'charlotte';
            $pool = (self::CHARLOTTE)::motifs();
            [$examples, $from] = self::sessionExamples($charlotteSessionId);
        } else {
            // Every session on the older guide was shown both of its examples.
            $hits = self::legacy($doc);
            $source = 'legacy-guide';
            $pool = self::LEGACY_MOTIFS;
            [$examples, $from] = [array_values(array_unique(array_column(self::LEGACY_MOTIFS, 'example'))), 'legacy-guide'];
        }
        $raw = array_map(static fn (array $hit): array => $hit + ['shown' => $examples === null ? null : in_array($hit['example'], $examples, true)],
            array_values($hits));
        $shown = array_values(array_filter($raw, static fn (array $hit): bool => $hit['shown'] === true));

        return ['source' => $source, 'motifs' => count($pool), 'examples' => $examples, 'examples_from' => $from,
            'shown_motifs' => $examples === null ? null : count(array_filter($pool, static fn (array $m): bool => in_array($m['example'], $examples, true))),
            'count' => $examples === null ? null : count($shown), 'hits' => $shown,
            'raw_count' => count($raw), 'raw_hits' => $raw];
    }

    /**
     * The examples this lane's Charlotte session was shown: the union of every
     * `run.started` event's `examples` (Charlotte's TurnRunner records the ones
     * it delivered), else the session's stored guide, else unknown.
     *
     * @return array{0: ?list<string>, 1: ?string}
     */
    private static function sessionExamples(?string $sessionId): array
    {
        if ($sessionId === null) {
            return [null, null];
        }
        $started = [];
        $seen = false;
        foreach (DB::table('charlotte_events')->where('session_id', $sessionId)->where('type', 'run.started')->orderBy('seq')->pluck('data_json') as $json) {
            $ids = self::decode($json)['examples'] ?? null;
            if (is_array($ids)) {
                $seen = true;
                $started = [...$started, ...array_filter($ids, 'is_string')];
            }
        }
        if ($seen) {
            return [array_values(array_unique($started)), 'run.started'];
        }
        $ids = self::decode(DB::table('charlotte_sessions')->where('id', $sessionId)->value('guide_json'))['examples'] ?? null;

        return is_array($ids) ? [array_values(array_filter($ids, 'is_string')), 'session.guide'] : [null, null];
    }

    private static function decode(mixed $json): array
    {
        try {
            $decoded = is_string($json) ? json_decode($json, true, 16, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<array{example: string, motif: string, node: string, by: string}> */
    private static function legacy(array $doc): array
    {
        $out = [];
        foreach (is_array($doc['nodes'] ?? null) ? $doc['nodes'] : [] as $key => $node) {
            if (! is_array($node)) {
                continue;
            }
            $id = (string) ($node['id'] ?? $key);
            $shape = self::shape($node);
            foreach (self::LEGACY_MOTIFS as $motif) {
                $by = $id === $motif['id'] ? 'id' : (self::sameShape($shape, $motif) ? 'shape' : null);
                if ($by !== null) {
                    $out[] = ['example' => $motif['example'], 'motif' => $motif['id'], 'node' => $id, 'by' => $by];
                }
            }
        }

        return $out;
    }

    /** Charlotte's `Examples::shapeOf()` rule, for the signature keys the legacy motifs use. */
    private static function shape(array $node): array
    {
        $base = is_array($node['style']['base'] ?? null) ? $node['style']['base'] : [];
        $signature = [];
        foreach (['radius', 'columns', 'border'] as $key) {
            $value = $base[$key] ?? null;
            if (is_array($value) && isset($value['value'], $value['unit']) && is_numeric($value['value']) && is_string($value['unit'])) {
                $signature[$key] = $value['value'].$value['unit'];
            } elseif ($key === 'border' && is_string($value)) {
                $signature[$key] = implode(' ', array_slice(preg_split('/\s+/', trim($value)) ?: [], 0, 2));
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $signature[$key] = $value;
            }
        }

        return ['type' => $node['type'] ?? null, 'layout' => $node['layout'] ?? null, 'signature' => $signature];
    }

    private static function sameShape(array $shape, array $motif): bool
    {
        if ($shape['type'] !== $motif['type'] || $shape['layout'] !== $motif['layout']) {
            return false;
        }
        foreach ($motif['signature'] as $key => $value) {
            if (! array_key_exists($key, $shape['signature']) || $shape['signature'][$key] !== $value) {
                return false;
            }
        }

        return true;
    }

    /** A stored document keeps Length records as objects; match on plain arrays. */
    private static function arrays(array|object $doc): array
    {
        try {
            $decoded = json_decode(json_encode($doc, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
