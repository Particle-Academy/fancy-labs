<?php

declare(strict_types=1);

namespace Tests\Unit\Judging;

use App\Lab\Judging\GateReadings;
use PHPUnit\Framework\TestCase;

/**
 * "Gates: not passing" on every scoring point read as everything being broken
 * (owner, 2026-11-15). Most points are sites with a flaw planted on purpose, so
 * a gate failing can be exactly the expected result. A point's gate column
 * says whether what failed was expected, and flags only what was not.
 */
final class GateReadingsTest extends TestCase
{
    private const NAMES = ['G5' => 'No broken links', 'G7' => 'Accessibility floor', 'G9' => 'HTML validity', 'G10' => 'SEO basics'];

    private function point(string $kind, array $notPassing, ?array $target = null): array
    {
        return ['id' => 1, 'kind' => $kind, 'brief' => 'b', 'target_kind' => $target[0] ?? null, 'target_id' => $target[1] ?? null, 'not_passing' => $notPassing];
    }

    public function test_a_gate_flaw_that_its_gate_caught_reads_green_as_expected(): void
    {
        $r = GateReadings::read($this->point('defect', ['G5'], ['gate', 'G5']), [], self::NAMES);

        $this->assertSame('green', $r['tone']);
        $this->assertSame('Flaw planted, caught as expected', $r['label']);
        $this->assertSame([], $r['unexpected']);
    }

    public function test_a_gate_flaw_its_gate_missed_is_flagged(): void
    {
        $r = GateReadings::read($this->point('defect', [], ['gate', 'G5']), [], self::NAMES);

        $this->assertSame('red', $r['tone']);
        $this->assertSame('Planted flaw NOT caught by No broken links', $r['label']);
    }

    public function test_gates_that_fail_on_the_clean_site_too_are_not_blamed_on_the_flaw(): void
    {
        $r = GateReadings::read($this->point('defect', ['G9', 'G10'], ['criterion', 'C6']), ['G9', 'G10'], self::NAMES);

        $this->assertSame('green', $r['tone']);
        $this->assertSame('Flaw planted, gates as expected', $r['label']);
        $this->assertSame(['G9', 'G10'], $r['inherited']);
        $this->assertStringContainsString('HTML validity and SEO basics also fail on the clean site', $r['note']);
        $this->assertStringContainsString('judged by the panel, not by a gate', $r['note']);
    }

    public function test_a_gate_that_fails_only_on_the_flawed_copy_is_unexpected(): void
    {
        $r = GateReadings::read($this->point('defect', ['G7', 'G9'], ['criterion', 'C6']), ['G9'], self::NAMES);

        $this->assertSame('amber', $r['tone']);
        $this->assertSame(['G7'], $r['unexpected']);
        $this->assertSame('Unexpected: Accessibility floor failed', $r['label']);
    }

    public function test_the_clean_reference_failing_a_gate_is_flagged_once_on_the_reference(): void
    {
        $r = GateReadings::read($this->point('reference', ['G9', 'G10'], null), null, self::NAMES);

        $this->assertSame('amber', $r['tone']);
        $this->assertSame('The clean site fails HTML validity and SEO basics', $r['label']);
        $this->assertSame(['G9', 'G10'], $r['unexpected']);
    }

    public function test_an_unknown_reference_never_excuses_a_failure(): void
    {
        $r = GateReadings::read($this->point('defect', ['G9'], ['criterion', 'C6']), null, self::NAMES);

        $this->assertSame(['G9'], $r['unexpected']);
        $this->assertSame('amber', $r['tone']);
    }

    public function test_a_clean_pass_is_green(): void
    {
        $this->assertSame('All gates pass', GateReadings::read($this->point('lane', []), null, self::NAMES)['label']);
    }
}
