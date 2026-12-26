<?php

declare(strict_types=1);

namespace Tests\Feature;

use DarkSlide\Agent as DarkSlide;
use Tests\TestCase;

/**
 * The deck layout lint the lab hands back from write_deck.
 *
 * This started as a lab prototype (App\Lab\Docs\DeckLint) and shipped as
 * dark-slide's `Agent::lint` in 0.16.0. These are the prototype's own cases,
 * kept against the package: they are the failures seen in real agent decks,
 * and the lab depends on the package still naming them.
 */
final class DeckLintTest extends TestCase
{
    private function deck(array $elements): array
    {
        return ['id' => 'd', 'title' => 'D', 'theme' => ['name' => 't'], 'slides' => [['id' => 's1', 'elements' => $elements]]];
    }

    /** @param list<array<string, mixed>> $findings */
    private function text(array $findings): string
    {
        return implode("\n", array_map(static fn (array $f): string => $f['element'].' '.$f['message'], $findings));
    }

    public function test_the_v5_failure_is_named_a_title_wrapping_onto_its_rule(): void
    {
        $findings = DarkSlide::lint($this->deck([
            ['id' => 's2-title', 'type' => 'text', 'x' => 0.06, 'y' => 0.06, 'w' => 0.88, 'h' => 0.13,
                'content' => 'EMEA delivered 48% of Q3 revenue', 'style' => ['fontSize' => 88, 'weight' => 700]],
            ['id' => 's2-rule', 'type' => 'shape', 'shape' => 'rect', 'x' => 0.06, 'y' => 0.2, 'w' => 0.06, 'h' => 0.006],
        ]));

        $this->assertSame(['text-overflow', 'overlap'], array_column($findings, 'code'));
        $this->assertStringContainsString('s2-title', $this->text($findings));
        $this->assertStringContainsString('s2-rule', $this->text($findings));
    }

    public function test_text_on_a_panel_behind_it_is_not_an_overlap(): void
    {
        $this->assertSame([], DarkSlide::lint($this->deck([
            ['id' => 'card', 'type' => 'shape', 'shape' => 'rounded-rect', 'x' => 0.6, 'y' => 0.3, 'w' => 0.34, 'h' => 0.3],
            ['id' => 'card-text', 'type' => 'text', 'x' => 0.62, 'y' => 0.32, 'w' => 0.3, 'h' => 0.2,
                'content' => 'EMEA: $2.10M', 'style' => ['fontSize' => 44]],
        ])));
    }

    public function test_a_kpi_value_too_wide_for_its_cell_is_named(): void
    {
        $findings = DarkSlide::lint($this->deck([
            ['id' => 'kpis', 'type' => 'kpiBand', 'x' => 0.06, 'y' => 0.6, 'w' => 0.88, 'h' => 0.2,
                'items' => [['value' => '$4.33M'], ['value' => '$2.10M'], ['value' => '$1.25M'], ['value' => '$0.98M']],
                'style' => ['valueFontSize' => 120]],
        ]));

        $this->assertContains('kpi-overflow', array_column($findings, 'code'));
        $this->assertStringContainsString('kpis', $this->text($findings));
    }

    public function test_a_clean_slide_has_no_warnings(): void
    {
        $this->assertSame([], DarkSlide::lint($this->deck([
            ['id' => 't', 'type' => 'text', 'x' => 0.06, 'y' => 0.05, 'w' => 0.88, 'h' => 0.2,
                'content' => 'EMEA led Q3 revenue', 'style' => ['fontSize' => 72, 'weight' => 700]],
            ['id' => 'r', 'type' => 'shape', 'shape' => 'rect', 'x' => 0.06, 'y' => 0.27, 'w' => 0.06, 'h' => 0.006],
        ])));
    }

    public function test_off_slide_is_named(): void
    {
        $findings = DarkSlide::lint($this->deck([
            ['id' => 'late', 'type' => 'text', 'x' => 0.5, 'y' => 0.9, 'w' => 0.6, 'h' => 0.2, 'content' => 'x', 'style' => ['fontSize' => 40]],
        ]));

        $this->assertContains('off-slide', array_column($findings, 'code'));
        $this->assertStringContainsString('late', $this->text($findings));
    }
}
