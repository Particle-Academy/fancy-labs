<?php

declare(strict_types=1);

namespace App\Lab\Judging;

use App\Lab\Judging\Gates\GateEvaluator;
use Illuminate\Support\Facades\DB;

/**
 * What a scoring point's gate results MEAN, given what was done to the site.
 *
 * Owner, 2026-11-15: "Gates: not passing" on every scoring point was confusing,
 * because most points are sites with a flaw planted on purpose. So:
 *
 *  - a flaw aimed at a GATE that the gate caught is the expected result (green);
 *    the same gate passing is the surprise (red: the gate missed it);
 *  - a flaw aimed at a judged CRITERION is the panel's to catch, not a gate's,
 *    so the gates are expected to read like the clean site's;
 *  - a gate that fails on the CLEAN site of the same brief fails on every copy
 *    of it, so it is inherited, not caused by the flaw. It is flagged once, on
 *    the clean site's own row, rather than on every flawed copy;
 *  - anything else that fails is unexpected, and is the only thing flagged.
 *
 * When the clean site's results are unknown nothing is excused: an unknown
 * reference never turns a failure into an expected one.
 */
final class GateReadings
{
    /**
     * @param  array{kind:string, target_kind:?string, target_id:?string, not_passing:list<string>}  $point
     * @param  list<string>|null  $reference  the clean site's failing gates for this brief, or null when unknown
     * @param  array<string,string>  $names  gate id => plain name
     * @return array{tone:string, label:string, note:string, caught:?bool, inherited:list<string>, unexpected:list<string>}
     */
    public static function read(array $point, ?array $reference, array $names): array
    {
        $failing = array_values($point['not_passing']);
        $name = static fn (string $g): string => $names[$g] ?? $g;
        $list = static function (array $gates) use ($name): string {
            $words = array_map($name, array_values($gates));

            return count($words) <= 1 ? implode('', $words) : implode(', ', array_slice($words, 0, -1)).' and '.end($words);
        };

        if ($point['kind'] === 'reference') {
            return $failing === []
                ? self::shape('green', 'All gates pass', 'The clean site, with no flaw planted, passes every gate.', null, [], [])
                : self::shape('amber', 'The clean site fails '.$list($failing),
                    'This is the site with NO flaw planted, so these failures are real problems with it, and every flawed copy of it inherits them.', null, [], $failing);
        }

        $target = $point['kind'] === 'defect' && ($point['target_kind'] ?? null) === 'gate' ? (string) $point['target_id'] : null;
        $inherited = $reference === null ? [] : array_values(array_intersect($failing, $reference));
        $unexpected = array_values(array_diff($failing, $inherited, $target === null ? [] : [$target]));
        $inheritedNote = $inherited === [] ? '' : ' '.$list($inherited).' also fail on the clean site, so they are not caused by the flaw.';

        if ($point['kind'] !== 'defect') {
            return $failing === []
                ? self::shape('green', 'All gates pass', 'Every automatic check passed.', null, [], [])
                : self::shape($unexpected === [] ? 'zinc' : 'amber', $unexpected === [] ? 'Fails what the clean site fails' : 'Not passing: '.$list($unexpected),
                    'An automatic check failed on this site.'.$inheritedNote, null, $inherited, $unexpected);
        }

        if ($target !== null) {
            $caught = in_array($target, $failing, true);
            if (! $caught) {
                return self::shape('red', 'Planted flaw NOT caught by '.$name($target),
                    'A flaw aimed at '.$name($target).' was planted and that check still passed, so the check missed it.'.$inheritedNote, false, $inherited, $unexpected);
            }
            if ($unexpected === []) {
                return self::shape('green', 'Flaw planted, caught as expected', 'A flaw aimed at '.$name($target).' was planted and that check caught it.'.$inheritedNote, true, $inherited, []);
            }

            return self::shape('amber', 'Unexpected: '.$list($unexpected).' failed', 'The planted flaw was caught, but '.$list($unexpected).' also failed, which the flaw should not cause.'.$inheritedNote, true, $inherited, $unexpected);
        }

        // A flaw aimed at a judged criterion: the panel catches it, the gates should not move.
        $judged = ' The flaw is judged by the panel, not by a gate.';
        if ($unexpected === []) {
            return self::shape('green', 'Flaw planted, gates as expected', 'A flaw was planted in the content.'.$judged.$inheritedNote, null, $inherited, []);
        }

        $where = $reference === null ? ' failed, and the clean site\'s results are not on record to compare.' : ' failed on this copy but not on the clean site.';

        return self::shape('amber', 'Unexpected: '.$list($unexpected).' failed', $list($unexpected).$where.$judged.$inheritedNote, null, $inherited, $unexpected);
    }

    /**
     * Each point with its `reading`, compared with the latest clean reference
     * point of its brief (read from the database once per brief).
     *
     * @param  list<array{kind:string, brief:string, target_kind:?string, target_id:?string, not_passing:list<string>}>  $points
     * @return list<array<string,mixed>>
     */
    public static function annotate(array $points): array
    {
        $names = array_map(static fn (array $g): string => $g['name'], GateEvaluator::GATES);
        $references = [];
        foreach ($points as $i => $p) {
            if (! array_key_exists($p['brief'], $references)) {
                $gates = DB::table('judging_points')->where(['subject_kind' => 'reference', 'brief_slug' => $p['brief']])->orderByDesc('id')->value('gates');
                $references[$p['brief']] = $gates === null ? null : self::failing(json_decode((string) $gates, true) ?: []);
            }
            $points[$i]['reading'] = self::read($p, $references[$p['brief']], $names);
        }

        return $points;
    }

    /** @param list<array{id:string, status:string}> $gates @return list<string> */
    public static function failing(array $gates): array
    {
        return array_values(array_column(array_filter($gates, static fn ($g) => $g['status'] !== 'pass'), 'id'));
    }

    private static function shape(string $tone, string $label, string $note, ?bool $caught, array $inherited, array $unexpected): array
    {
        return ['tone' => $tone, 'label' => $label, 'note' => trim($note), 'caught' => $caught, 'inherited' => array_values($inherited), 'unexpected' => array_values($unexpected)];
    }
}
