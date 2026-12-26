<?php

declare(strict_types=1);

namespace App\Lab\Docs;

/**
 * How much of an artifact's text the reviewer is shown, and what it is TOLD.
 *
 * One limit for every kind -- `config('lab.evidence_text_chars')`, default
 * {@see self::DEFAULT_LIMIT} -- because the question is the same for a
 * document, a deck and a workbook: can the reviewer see what it is asked to
 * judge? About ten dense pages of prose; several times any brief in the
 * documents lab, and small enough to keep a review in cents.
 *
 * Past the limit the text is cut at a LINE boundary (a paragraph, a slide
 * line, a sheet row), never mid-line, so no figure is shown half-stated; and
 * the reviewer is told how much it saw and that the rest is unseen, never
 * absent. Silence about a cut is the failure this replaces: a sample presented
 * as the whole made a reviewer report "missing" about content that was there.
 */
final class TextBudget
{
    public const DEFAULT_LIMIT = 40000;

    public static function limit(): int
    {
        $limit = function_exists('config') ? config('lab.evidence_text_chars') : null;

        return is_numeric($limit) && (int) $limit > 0 ? (int) $limit : self::DEFAULT_LIMIT;
    }

    /**
     * The status line, then the text as ONE observation: a reviewer reads a
     * block, and a row split across bullets loses which cells belong together.
     *
     * @param  list<string>  $lines  the whole text, one line per paragraph / row
     * @param  string  $what  "document", "deck" or "workbook"
     * @param  string  $scope  what "in full" covered, e.g. "body, tables, notes"
     * @param  string  $heading  the block's own heading, saying how it is laid out
     * @return list<string>
     */
    public static function observations(array $lines, string $what, string $scope, string $heading, ?int $limit = null): array
    {
        $limit ??= self::limit();

        if ($lines === []) {
            return ["no {$what} text"];
        }

        $total = array_sum(array_map('mb_strlen', $lines)) + count($lines) - 1;

        $shown = [];
        $used = 0;
        foreach ($lines as $line) {
            $cost = mb_strlen($line) + ($shown === [] ? 0 : 1);
            if ($used + $cost > $limit) {
                break;
            }
            $shown[] = $line;
            $used += $cost;
        }

        $status = $used < $total
            ? "{$what} text: TRUNCATED at the {$limit}-character limit, showing {$used} of {$total} characters. Everything after the last line shown was NOT shown to you; treat it as unseen, never as absent."
            : "{$what} text: read in full, {$total} characters ({$scope})";

        return [$status, $heading.":\n".implode("\n", $shown)];
    }
}
