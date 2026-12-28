<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Prism\Harness\Tools\CurrentModeTool;
use Prism\Prism\Tool;
use Tests\Support\FlowToolIdentity;

final class FlowToolIdentityTest extends TestCase
{
    public function test_harness_guards_keep_the_original_transport_identity(): void
    {
        $tool = (new Tool)->as('fixture')->for('A fixture')->using(static fn (): string => 'ok');
        $guarded = CurrentModeTool::all([$tool], 'fixture-session', null, 'flow_build', 'fixture-run', []);

        $this->assertSame([spl_object_id($tool)], FlowToolIdentity::ids($guarded));
    }

    public function test_an_equivalent_tool_from_another_transport_is_still_a_substitution(): void
    {
        $tool = (new Tool)->as('fixture')->for('A fixture')->using(static fn (): string => 'ok');
        $substitute = clone $tool;
        $guarded = CurrentModeTool::all([$substitute], 'fixture-session', null, 'flow_build', 'fixture-run', []);

        $this->assertNotSame(FlowToolIdentity::ids([$tool]), FlowToolIdentity::ids($guarded));
    }

    public function test_transport_order_and_inventory_are_preserved(): void
    {
        $one = (new Tool)->as('one')->for('One')->using(static fn (): string => 'one');
        $two = (new Tool)->as('two')->for('Two')->using(static fn (): string => 'two');

        $this->assertSame([spl_object_id($one), spl_object_id($two)], FlowToolIdentity::ids([$one, $two]));
        $this->assertNotSame(FlowToolIdentity::ids([$one, $two]), FlowToolIdentity::ids([$two, $one]));
        $this->assertNotSame(FlowToolIdentity::ids([$one, $two]), FlowToolIdentity::ids([$one]));
    }
}
