<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocTools;
use DarkSlide\Agent as DarkSlideAgent;
use Tests\TestCase;

/**
 * The evidence names which fonts a deck carries, and which faces it asks for
 * but does not.
 *
 * dark-slide 0.10 embeds a host's fonts. Before that the reader could only ever
 * say "NONE", and it reported anything else as a bare count: "fonts embedded in
 * the file: 1" read the same whether the one embedded font was the headline's
 * display face or an unused body face, and a reviewer judging brand typography
 * needs to know which.
 *
 * The deck is written by the installed writer and the font list is added to its
 * `presentation.xml`, so this checks the READER without depending on which
 * dark-slide version is installed.
 */
final class DeckEvidenceNamesEmbeddedFontsTest extends TestCase
{
    /** @param list<array{typeface: string, variants: list<string>}> $embedded */
    private function evidenceWith(array $embedded): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fonts-evidence-'.bin2hex(random_bytes(4)).'.pptx';

        DarkSlideAgent::write([
            'id' => 'fonts-probe',
            'title' => 'Fonts probe',
            'theme' => [
                'name' => 'probe',
                'colors' => ['background' => '#12141B', 'text' => '#F3EFE6', 'muted' => '#8A8F9C', 'accent' => '#FF5A36', 'surface' => '#1B1E27'],
                'fonts' => ['heading' => 'Bebas Neue', 'body' => 'Inter'],
            ],
            'slides' => [['id' => 's1', 'layout' => 'blank', 'elements' => [
                ['id' => 'caption', 'type' => 'text', 'x' => 0.1, 'y' => 0.8, 'w' => 0.5, 'h' => 0.1,
                    'content' => 'NO. 04', 'style' => ['fontFamily' => 'IBM Plex Mono']],
            ]]],
        ], $path);

        try {
            $parts = Artifacts::partsOf($path);
        } finally {
            @unlink($path);
        }

        if ($embedded !== []) {
            $entries = '';
            foreach ($embedded as $i => $font) {
                $entries .= '<p:embeddedFont><p:font typeface="'.$font['typeface'].'"/>';
                foreach ($font['variants'] as $j => $variant) {
                    $entries .= '<p:'.$variant.' r:id="rId'.(90 + $i * 4 + $j).'"/>';
                }
                $entries .= '</p:embeddedFont>';
            }
            $parts['ppt/presentation.xml'] = str_replace('</p:presentation>', '<p:embeddedFontLst>'.$entries.'</p:embeddedFontLst></p:presentation>', $parts['ppt/presentation.xml']);
        }

        return implode("\n", ArtifactEvidence::from(DocTools::KIND_DECK, $parts)->forReview());
    }

    public function test_a_deck_with_no_embedded_fonts_still_says_none(): void
    {
        $this->assertStringContainsString('fonts embedded in the file: NONE', $this->evidenceWith([]));
    }

    public function test_it_names_each_embedded_face_and_its_variants(): void
    {
        $evidence = $this->evidenceWith([
            ['typeface' => 'Bebas Neue', 'variants' => ['regular', 'bold']],
            ['typeface' => 'Inter', 'variants' => ['regular']],
        ]);

        $this->assertStringContainsString('fonts embedded in the file: Bebas Neue (regular, bold); Inter (regular)', $evidence);
    }

    public function test_it_names_the_faces_the_deck_asks_for_that_are_not_embedded(): void
    {
        // The theme asks for Bebas Neue and Inter; a text run asks for IBM Plex
        // Mono. Only the heading face is carried.
        $evidence = $this->evidenceWith([['typeface' => 'Bebas Neue', 'variants' => ['regular']]]);

        $this->assertStringContainsString('typefaces the deck asks for that are NOT embedded, so render only where installed: Inter, IBM Plex Mono', $evidence);
        $this->assertStringNotContainsString('+mj-lt', $evidence);
    }

    public function test_it_says_so_when_every_requested_face_is_embedded(): void
    {
        $evidence = $this->evidenceWith([
            ['typeface' => 'Bebas Neue', 'variants' => ['regular']],
            ['typeface' => 'Inter', 'variants' => ['regular']],
            ['typeface' => 'IBM Plex Mono', 'variants' => ['regular']],
        ]);

        $this->assertStringContainsString('every typeface the deck asks for is embedded', $evidence);
        $this->assertStringNotContainsString('NOT embedded', $evidence);
    }
}
