<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\DocTools;
use Tests\TestCase;

/**
 * The deck schema the lab hands its agent says what unit each field is in.
 *
 * The first composition trial's agent wrote that it set the headline at 232pt,
 * and the file carried 116pt. It was not careless: dark-slide published `style`
 * as a bare object, and `fontSize` reads as points while the writer treats it as
 * design pixels and halves it. A verdict on that deck would have been a verdict
 * on a schema that never told the agent the unit.
 *
 * dark-slide 0.9.2 began describing every style field's unit; 0.10 gave every
 * length one unit, the design pixel, and describes it with worked examples that
 * dark-slide pins against its writer. This test pins the other half of the chain:
 * that the schema the lab ACTUALLY passes the agent, through
 * `DocTools::schemaFor()`, carries those descriptions.
 */
final class DeckSchemaHandedToTheAgentStatesUnitsTest extends TestCase
{
    public function test_the_agent_is_told_every_length_is_a_design_pixel(): void
    {
        $element = DocTools::schemaFor(DocTools::KIND_DECK)['properties']['slides']['items']['properties']['elements']['items']['properties'];

        $fontSize = $element['style']['properties']['fontSize']['description'] ?? '';
        $this->assertStringContainsString('DESIGN PIXELS', $fontSize);
        $this->assertStringContainsString('96 is written as 36pt', $fontSize);

        $this->assertStringContainsString('design pixels', $element['style']['properties']['letterSpacing']['description'] ?? '');
        $this->assertStringContainsString('FRACTION', $element['x']['description'] ?? '');
    }
}
