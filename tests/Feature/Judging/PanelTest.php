<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Panel\Panel;
use App\Lab\Judging\Panel\PanelRefused;
use Tests\TestCase;

final class PanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // These cases are about vendor families; the model-line rule has its own case below.
        config(['judging.family_rule.granularity' => 'vendor']);
        config(['judging.judges' => [
            'a1' => ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 1024],
            'a2' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 1024],
            'o1' => ['provider' => 'openai', 'model' => 'gpt-test-mini', 'family' => 'openai', 'temperature' => 0.0, 'max_tokens' => 1024],
            'g1' => ['provider' => 'gemini', 'model' => 'gemini-test-flash', 'family' => 'google', 'temperature' => 0.0, 'max_tokens' => 1024],
        ]]);
    }

    public function test_a_panel_needs_three_judges_from_two_families(): void
    {
        $panel = Panel::resolve(['a1', 'o1', 'g1'], builderModel: null);
        $this->assertSame(['a1', 'o1', 'g1'], array_map(fn ($j) => $j->id, $panel->judges));
        $this->assertSame(['anthropic', 'google', 'openai'], $panel->families());
    }

    public function test_one_family_is_refused_even_with_three_judges(): void
    {
        config(['judging.judges.a3' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 1024]]);
        $this->expectException(PanelRefused::class);
        $this->expectExceptionMessage('2 model families');
        Panel::resolve(['a1', 'a2', 'a3'], builderModel: null);
    }

    public function test_the_builders_family_is_excluded_by_default_and_the_rest_must_still_qualify(): void
    {
        try {
            Panel::resolve(['a1', 'a2', 'o1', 'g1'], builderModel: 'claude-sonnet-5');
            $this->fail('Excluding the builder family leaves two judges; the panel must refuse.');
        } catch (PanelRefused $e) {
            $this->assertStringContainsString('builder', $e->getMessage());
        }

        config(['judging.judges.o2' => ['provider' => 'openai', 'model' => 'gpt-test', 'family' => 'openai', 'temperature' => 0.0, 'max_tokens' => 1024]]);
        $panel = Panel::resolve(['a1', 'o1', 'o2', 'g1'], builderModel: 'claude-sonnet-5');
        $this->assertSame(['o1', 'o2', 'g1'], array_map(fn ($j) => $j->id, $panel->judges));
        $this->assertSame(['a1'], $panel->excluded);

        // Explicitly allowed: kept, and recorded as allowed.
        $allowed = Panel::resolve(['a1', 'o1', 'g1'], builderModel: 'claude-sonnet-5', allowBuilderFamily: true);
        $this->assertCount(3, $allowed->judges);
        $this->assertTrue($allowed->builderFamilyAllowed);
    }

    public function test_the_builders_family_comes_from_the_model_id(): void
    {
        $this->assertSame('anthropic', Panel::familyOf('claude-sonnet-5'));
        $this->assertSame('openai', Panel::familyOf('gpt-5.5'));
        $this->assertNull(Panel::familyOf('reference'));
    }

    public function test_an_unknown_judge_is_refused(): void
    {
        $this->expectException(PanelRefused::class);
        Panel::resolve(['a1', 'o1', 'nobody'], builderModel: null);
    }

    /**
     * Owner, 2026-11-12 (q_cff09788-...): until a second provider is priced,
     * Haiku, Sonnet and Opus count as separate families. Recorded configuration,
     * carried on every panel, so a second provider is a config change.
     */
    public function test_the_shipped_panel_counts_model_lines_as_families_by_a_recorded_rule(): void
    {
        $this->refreshApplication();
        $panel = Panel::named('default', builderModel: null);
        $this->assertSame(['anthropic/haiku', 'anthropic/opus', 'anthropic/sonnet'], $panel->families());
        $rule = $panel->toArray()['family_rule'];
        $this->assertSame('model_line', $rule['granularity']);
        $this->assertStringContainsString('q_cff09788-34c4-432a-ac39-d7c9944c0765', $rule['decided']);

        // The builder's LINE is excluded: a Sonnet builder leaves two judges, too few.
        try {
            Panel::named('default', builderModel: 'claude-sonnet-5');
            $this->fail('Excluding the builder\'s line leaves two judges.');
        } catch (PanelRefused $e) {
            $this->assertStringContainsString('anthropic/sonnet', $e->getMessage());
        }

        // Back at vendor granularity, one vendor is one family again.
        config(['judging.family_rule.granularity' => 'vendor']);
        $this->expectException(PanelRefused::class);
        $this->expectExceptionMessage('2 model families');
        Panel::named('default', builderModel: null);
    }
}
