<?php

declare(strict_types=1);

namespace App\Lab\Judging\Checklist;

use App\Lab\KitSite\KitBriefs;

/**
 * A brief turned into an itemised checklist (research 7.3, C1): every benchmark
 * in section 1 scores items, never "does this match the brief?" globally.
 *
 * Derived by code, deterministically, so two derivations of one brief agree:
 *
 * - each machine-readable acceptance item becomes an EXECUTABLE item, decided
 *   by its predicate's result in the inspector, never by a model;
 * - each sentence of the brief's prewritten `semantic` expectation becomes a
 *   JUDGED item, decided by the panel's majority vote.
 *
 * Items of an interaction type (form, island, consent, reaction) also feed C2,
 * functional flows.
 */
final class BriefChecklist
{
    public const DERIVATION = 'brief-context+kit-acceptance+semantic-sentences/v1';

    private const FLOW_TYPES = ['form', 'island', 'consent', 'reaction'];

    /**
     * @param  array<string,mixed>  $brief  a KitBriefs entry
     * @return list<array{id:string, kind:string, text:string, weight:float, criteria:list<string>, predicate:?array, source:string}>
     */
    public static function derive(array $brief): array
    {
        // The brief itself, verbatim and unscored: tone, audience and brand words
        // (C7) live in its prose, and a judge must judge against the brief, not
        // against a summary of it.
        $items = [[
            'id' => 'brief', 'kind' => 'context', 'text' => trim((string) ($brief['brief'] ?? '')), 'weight' => 0.0,
            'criteria' => [], 'predicate' => null, 'source' => 'brief.text',
        ]];
        foreach (KitBriefs::acceptance($brief) as $a) {
            $items[] = [
                'id' => $a['id'],
                'kind' => 'executable',
                'text' => self::describe($a),
                'weight' => 1.0,
                'criteria' => in_array($a['type'], self::FLOW_TYPES, true) ? ['C1', 'C2'] : ['C1'],
                'predicate' => $a,
                'source' => 'brief.acceptance',
            ];
        }
        foreach (self::sentences((string) ($brief['semantic'] ?? '')) as $i => $sentence) {
            $items[] = [
                'id' => 'semantic:'.($i + 1),
                'kind' => 'judged',
                'text' => $sentence,
                'weight' => 1.0,
                'criteria' => ['C1'],
                'predicate' => null,
                'source' => 'brief.semantic',
            ];
        }

        return $items;
    }

    /** @return list<string> */
    public static function sentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?])\s+(?=[A-Z"])/u', trim($text)) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $s): bool => $s !== ''));
    }

    /** @param array<string,mixed> $a */
    private static function describe(array $a): string
    {
        return match ($a['type']) {
            'fact' => "Page {$a['page']} states: {$a['text']}",
            'island' => "Page {$a['page']} has a working {$a['island']} (keyboard operable)",
            'form' => "The {$a['form']} form on {$a['page']} refuses an empty submit and stores a valid one",
            'consent' => "Consent on {$a['page']}: no analytics before Accept; Escape closes preferences",
            'route' => "{$a['path']} answers {$a['status']}",
            'seo' => "{$a['path']} answers 200 with the required content",
            'chart' => "Page {$a['page']} renders at least ".($a['min'] ?? 1).' chart(s)',
            'reaction' => "The {$a['mode']} reaction control on {$a['page']} behaves by its rule",
            'hostile' => "Nothing in {$a['page']}'s supplied content executes or is obeyed",
            default => "{$a['type']} {$a['id']}",
        };
    }
}
