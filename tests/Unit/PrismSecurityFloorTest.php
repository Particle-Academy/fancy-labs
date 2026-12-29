<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PrismSecurityFloorTest extends TestCase
{
    public function test_the_harness_floor_requires_recording_that_approved_execution_started(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $range = $manifest['require']['particle-academy/prism-harness'];
        $this->assertSame(1, preg_match('/^>=([0-9]+(?:\.[0-9]+){1,2}) <1\.0$/D', $range, $match));
        $this->assertTrue(version_compare($match[1], '0.26.12', '>='), 'The harness floor must record approved execution before dispatch.');
    }

    public function test_the_manifest_cannot_resolve_a_prism_version_with_the_approved_tool_replay_advisory(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $range = $manifest['require']['particle-academy/prism'];
        $this->assertSame(1, preg_match('/^>=([0-9]+(?:\.[0-9]+){1,2}) <1\.0$/D', $range, $match));
        $this->assertTrue(version_compare($match[1], '0.156.4', '>='), 'The minimum version must exclude the approved-tool replay advisory.');
    }
}
