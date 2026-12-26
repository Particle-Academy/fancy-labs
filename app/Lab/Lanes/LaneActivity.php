<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Lab\RunLog;
use Illuminate\Support\Facades\DB;

/**
 * A lane's steps, one row each, read by cursor in the run room.
 *
 * Prism's lane activity, adapted: a row at every step, polled by id, so the
 * inspector survives a reload and each poll returns only what is new.
 */
final class LaneActivity
{
    /** @param array<string,mixed>|null $detail */
    public static function record(int $laneId, string $kind, string $summary, ?array $detail = null, string $level = 'info'): void
    {
        DB::table('lab_lane_activities')->insert([
            'lane_id' => $laneId,
            'kind' => $kind,
            'summary' => mb_substr($summary, 0, 2000),
            'detail' => $detail === null ? null : json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'level' => $level,
            'created_at' => now(),
        ]);
    }

    /**
     * Turn one runner log entry into an activity row.
     *
     * The runners already narrate every step into their run log; a lane hears
     * the same narration through {@see RunLog::mirrorTo()} rather than
     * a second account that could disagree with it.
     *
     * @param  array<string,mixed>  $entry
     */
    public static function fromLog(int $laneId, string $type, array $entry): void
    {
        [$summary, $level] = match ($type) {
            'started', 'brief' => ['The brief was handed over.', 'info'],
            'expectation' => ['The expectations are on the record before the first token.', 'info'],
            'tool_call' => ['Called '.($entry['tool'] ?? 'a tool'), 'info'],
            'tool_result' => ['Result from '.($entry['tool'] ?? 'a tool').(($entry['truncated'] ?? false) ? ' (cut off in this log)' : ''), 'info'],
            'thought' => [mb_substr((string) ($entry['text'] ?? ''), 0, 280), 'info'],
            'graph' => ['The graph now has '.($entry['nodeCount'] ?? 0).' node(s) and '.($entry['edgeCount'] ?? 0).' edge(s).', 'info'],
            // A control has no agent: saying one "finished building" on a lane
            // whose whole point is that no model was involved is the wrong claim.
            'built' => [($entry['control'] ?? false) ? 'Loaded the reference graph: no agent involved.' : 'The agent finished building.', 'info'],
            'wrote' => ['File written: '.($entry['file'] ?? '?').' ('.($entry['bytes'] ?? 0).' bytes)', 'good'],
            'structural' => ['Structural check: '.($entry['outcome'] ?? '?'), ($entry['outcome'] ?? '') === 'pass' ? 'good' : 'bad'],
            'evidence' => ['Read '.count((array) ($entry['observations'] ?? [])).' observation(s) out of the file.', 'info'],
            'rendered' => isset($entry['failure'])
                ? ['Render failed: '.mb_substr((string) $entry['failure'], 0, 160), 'bad']
                : ['Rendered by LibreOffice: '.($entry['pages'] ?? '?').' page(s).', 'info'],
            'rubric' => isset($entry['not_judged_because']) && $entry['not_judged_because'] !== null
                ? ['Professional review: not judged. '.mb_substr((string) $entry['not_judged_because'], 0, 160), 'info']
                : [sprintf('Professional review: %s / 100, %s%s. Build $%s, review $%s.',
                    is_numeric($entry['score'] ?? null) ? number_format((float) $entry['score'], 1) : '?',
                    ($entry['professional'] ?? false) ? 'meets the bar' : 'below the bar',
                    ($entry['gates'] ?? []) === [] ? '' : ' (gate: '.implode(', ', (array) $entry['gates']).')',
                    is_numeric($entry['build_cost'] ?? null) ? number_format((float) $entry['build_cost'], 4) : '?',
                    is_numeric($entry['review_cost'] ?? null) ? number_format((float) $entry['review_cost'], 4) : '?',
                ), ($entry['professional'] ?? false) ? 'good' : 'bad'],
            'semantic' => ['Semantic review: '.($entry['outcome'] ?? '?'), ($entry['outcome'] ?? '') === 'pass' ? 'good' : (($entry['outcome'] ?? '') === 'fail' ? 'bad' : 'info')],
            'verdict' => [match (true) {
                ! isset($entry['structural']['outcome']) => 'Verdicts in.',
                (bool) ($entry['control'] ?? false) => 'Verdict in: structural '.$entry['structural']['outcome'].'. A semantic verdict does not apply to a control.',
                default => 'Verdicts in: structural '.$entry['structural']['outcome'].', semantic '.($entry['semantic']['outcome'] ?? '?')
                    .(isset($entry['learningId']) ? ', filed as '.$entry['learningId'] : '').'.',
            }, 'info'],
            'error' => [(string) ($entry['message'] ?? 'An error.'), 'bad'],
            default => [$type, 'info'],
        };

        self::record($laneId, $type, $summary, $entry, $level);
    }

    /** @return list<array<string,mixed>> */
    public static function after(int $laneId, int $afterId = 0): array
    {
        return DB::table('lab_lane_activities')
            ->where('lane_id', $laneId)
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(static fn (object $r): array => [
                'id' => (int) $r->id,
                'kind' => $r->kind,
                'summary' => $r->summary,
                'detail' => $r->detail === null ? null : json_decode((string) $r->detail, true),
                'level' => $r->level,
                'at' => $r->created_at,
            ])
            ->all();
    }
}
