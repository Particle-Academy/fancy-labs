<?php

declare(strict_types=1);

namespace Tests\Feature;

use FancyCms\Agent;
use Prism\Harness\Modes\ModeRegistry;
use Tests\TestCase;

final class SiteBuilderModeTest extends TestCase
{
    public function test_the_site_lane_uses_the_published_guide_cached_and_only_cms_tools(): void
    {
        $mode = app(ModeRegistry::class)->resolve('site_builder');
        $this->assertStringContainsString(Agent::guide(), $mode->systemPrompt);
        $this->assertSame(['cms_describe', 'cms_icons', 'cms_assets', 'cms_apply', 'cms_get', 'cms_changes_since', 'cms_finish'], $mode->tools);
        $this->assertSame(['type' => 'ephemeral'], $mode->providerOptions['cache_control']);
        $this->assertGreaterThan(1, $mode->maxSteps);
    }

    public function test_site_reviewer_has_no_tools_and_scores_the_render_at_every_width(): void
    {
        $mode = app(ModeRegistry::class)->resolve('site_reviewer');
        $this->assertSame([], $mode->tools);
        $this->assertSame(1, $mode->maxSteps);
        $this->assertSame(['type' => 'ephemeral'], $mode->providerOptions['cache_control']);
        $this->assertStringContainsString('375, 768 and 1280', $mode->systemPrompt);
    }
}
