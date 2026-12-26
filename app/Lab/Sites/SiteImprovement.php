<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Prism\Prism\Schema\ArraySchema;
use Prism\Prism\Schema\EnumSchema;
use Prism\Prism\Schema\NumberSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use UnexpectedValueException;

/** One proposal as data. It cannot write a guide, call tools or publish a package. */
final readonly class SiteImprovement
{
    private function __construct(
        public string $kind,
        public array $evidenceLaneIds,
        public string $rationale,
        public string $sourceQuote,
        public string $replacement,
        public string $capabilityGap,
        public ?string $candidateGuide,
    ) {}

    public static function parse(array $answer, string $guide, array $devLaneIds): self
    {
        $keys = array_keys($answer);
        $expected = ['kind', 'evidence_lane_ids', 'rationale', 'source_quote', 'replacement', 'capability_gap'];
        sort($keys);
        sort($expected);
        if ($keys !== $expected || ! in_array($answer['kind'], ['guide_edit', 'capability_gap'], true)
            || ! is_array($answer['evidence_lane_ids']) || ! array_is_list($answer['evidence_lane_ids'])
            || $answer['evidence_lane_ids'] === [] || count($answer['evidence_lane_ids']) > 9) {
            self::invalid();
        }
        $ids = [];
        foreach ($answer['evidence_lane_ids'] as $id) {
            if ((! is_int($id) && ! is_float($id)) || ! is_finite((float) $id) || $id < 1 || $id > 9_007_199_254_740_991
                || floor((float) $id) !== (float) $id || ! in_array((int) $id, $devLaneIds, true) || in_array((int) $id, $ids, true)) {
                self::invalid();
            }
            $ids[] = (int) $id;
        }
        foreach (['rationale', 'source_quote', 'replacement', 'capability_gap'] as $key) {
            if (! is_string($answer[$key]) || mb_strlen($answer[$key]) > 2000 || ! mb_check_encoding($answer[$key], 'UTF-8')
                || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $answer[$key]) === 1) {
                self::invalid();
            }
        }
        if (trim($answer['rationale']) === '') {
            self::invalid();
        }
        $candidate = null;
        if ($answer['kind'] === 'guide_edit') {
            if ($answer['capability_gap'] !== '' || $answer['source_quote'] === '' || $answer['source_quote'] === $answer['replacement']
                || substr_count($guide, $answer['source_quote']) !== 1) {
                self::invalid();
            }
            $candidate = str_replace($answer['source_quote'], $answer['replacement'], $guide);
            if (trim($candidate) === '') {
                self::invalid();
            }
        } elseif ($answer['source_quote'] !== '' || $answer['replacement'] !== '' || trim($answer['capability_gap']) === '') {
            self::invalid();
        }

        return new self($answer['kind'], $ids, $answer['rationale'], $answer['source_quote'], $answer['replacement'], $answer['capability_gap'], $candidate);
    }

    public function toArray(): array
    {
        return ['kind' => $this->kind, 'evidence_lane_ids' => $this->evidenceLaneIds, 'rationale' => $this->rationale,
            'source_quote' => $this->sourceQuote, 'replacement' => $this->replacement, 'capability_gap' => $this->capabilityGap];
    }

    public static function schema(): ObjectSchema
    {
        return new ObjectSchema('site_improvement', 'Exactly one development-evidenced change.', [
            new EnumSchema('kind', 'One guide edit OR one missing capability.', ['guide_edit', 'capability_gap']),
            new ArraySchema('evidence_lane_ids', 'One to nine supplied development lane ids; never held-out ids.',
                // Anthropic's wire subset omits numeric bounds; parse() enforces them.
                new NumberSchema('lane_id', 'A supplied development lane id: an integer from 1 to 9007199254740991.')),
            new StringSchema('rationale', 'Why this one change addresses the cited defects, at most 2000 characters.'),
            new StringSchema('source_quote', 'For guide_edit: exact unique substring of the shipped guide, at most 2000 characters. Otherwise empty.'),
            new StringSchema('replacement', 'For guide_edit: its one replacement, at most 2000 characters. Otherwise empty.'),
            new StringSchema('capability_gap', 'For capability_gap: one missing capability, at most 2000 characters. Otherwise empty.'),
        ], ['kind', 'evidence_lane_ids', 'rationale', 'source_quote', 'replacement', 'capability_gap']);
    }

    private static function invalid(): never
    {
        throw new UnexpectedValueException('The site improver must propose one evidenced change.');
    }
}
