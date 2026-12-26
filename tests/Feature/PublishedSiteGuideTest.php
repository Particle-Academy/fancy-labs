<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\SiteFrozenFonts;
use App\Lab\Sites\PublishedSiteGuide;
use App\Lab\Sites\SiteGuideSource;
use App\Lab\Sites\SiteGuideVersion;
use App\Lab\Sites\SiteRefused;
use Charlotte\Guide\BuilderMode;
use Charlotte\Guide\Guides;
use Composer\InstalledVersions;
use FancyCms\Render\BundledFonts;
use Illuminate\Support\Env;
use InvalidArgumentException;
use Prism\Harness\Modes\ModeRegistry;
use Tests\TestCase;

final class PublishedSiteGuideTest extends TestCase
{
    public function test_builder_effort_is_recorded_as_a_deliberate_instrument_difference(): void
    {
        $settings = config('prism-harness.agent');
        $stacks = [];
        foreach ([null, 'medium'] as $effort) {
            $options = ['cache_control' => ['type' => 'ephemeral'], 'inference_geo' => 'global'];
            if ($effort !== null) {
                $options['effort'] = $effort;
            }
            $settings['modes']['charlotte_builder'] = BuilderMode::config(app(Guides::class)->current(), 40, $options);
            $stacks[] = (new PublishedSiteGuide(new ModeRegistry($settings)))->current()->stack;
        }
        $this->assertNotSame($stacks[0]['instrument_hash'], $stacks[1]['instrument_hash']);
        $this->assertNotSame($stacks[0]['builder_policy_hash'], $stacks[1]['builder_policy_hash']);
        $this->assertNull($stacks[0]['builder_effort']);
        $this->assertSame('medium', $stacks[1]['builder_effort']);
    }

    public function test_the_design_critique_settings_are_part_of_new_run_provenance(): void
    {
        config(['charlotte.critique.enabled' => false]);
        $off = app(SiteGuideSource::class)->current()->stack;
        config(['charlotte.critique.enabled' => null]);
        $on = app(SiteGuideSource::class)->current()->stack;
        config(['charlotte.critique.max_revisions' => 2]);
        $twice = app(SiteGuideSource::class)->current()->stack;

        $this->assertNull($off['builder_critique']);
        $this->assertSame('claude-haiku-5-5', $on['builder_critique']['model']);
        $this->assertSame(1, $on['builder_critique']['max_revisions']);
        $this->assertNotSame($off['instrument_hash'], $on['instrument_hash']);
        $this->assertNotSame($on['instrument_hash'], $twice['instrument_hash']);
    }

    public function test_the_effective_continuation_limit_is_part_of_new_run_provenance(): void
    {
        config(['charlotte.max_continuations' => 0]);
        $first = app(SiteGuideSource::class)->current()->stack;
        config(['charlotte.max_continuations' => 3]);
        $second = app(SiteGuideSource::class)->current()->stack;
        $this->assertNotSame($first['instrument_hash'], $second['instrument_hash']);
        $this->assertNotSame($first['builder_policy_hash'], $second['builder_policy_hash']);
        $this->assertSame(3, $second['builder_max_continuations']);
    }

    public function test_snapshot_records_the_published_guide_and_consumer_package_versions(): void
    {
        $snapshot = $this->app->make(PublishedSiteGuide::class)->current();
        $guide = $this->app->make(Guides::class)->current()->guide;
        $this->assertSame($guide, $snapshot->guide);
        $this->assertSame(InstalledVersions::getReference('particle-academy/fancy-cms'), $snapshot->reference);
        $this->assertSame(hash('sha256', $guide), $snapshot->guideHash);
        $this->assertSame($snapshot->guideHash, $snapshot->stack['guide_hash']);
        $this->assertSame('particle-academy/prism-browser', $snapshot->stack['capturer']['name']);
        $this->assertSame('particle-academy/prism-harness', $snapshot->stack['harness']['name']);
        $this->assertSame('particle-academy/charlotte', $snapshot->stack['builder']['name']);
        $this->assertSame(InstalledVersions::getReference('particle-academy/charlotte'), $snapshot->stack['builder']['reference']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $snapshot->stack['instrument_hash']);
    }

    public function test_reference_font_bytes_and_serif_manifest_are_part_of_the_instrument_snapshot(): void
    {
        $snapshot = $this->app->make(PublishedSiteGuide::class)->current();
        $this->assertSame(['bundledInter' => array_column(BundledFonts::interFiles(), 'sha256'), 'sourceSerif4' => SiteFrozenFonts::SOURCE_SERIF_SHA], $snapshot->stack['font_assets']);
    }

    public function test_a_worker_with_an_old_cached_mode_refuses_before_it_can_bill_a_different_guide(): void
    {
        $config = config('prism-harness.agent');
        $config['modes']['charlotte_builder']['system_prompt'] = 'A stale guide from before the package update.';
        $this->app->instance(ModeRegistry::class, new ModeRegistry($config));
        try {
            $this->app->make(PublishedSiteGuide::class)->current();
            $this->fail('A stale cached mode was accepted.');
        } catch (SiteRefused $error) {
            $this->assertSame('guide_mode_stale', $error->reason);
        }
    }

    public function test_development_aliases_cannot_be_recorded_as_released_candidates(): void
    {
        foreach (['dev-main', '0.5.x-dev', '0.5.0-dev'] as $version) {
            try {
                new SiteGuideVersion('A guide.', $version, str_repeat('a', 40), []);
                $this->fail('A development alias was accepted as a released guide.');
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString('released package version', $error->getMessage());
            }
        }
    }

    public function test_a_worker_without_the_charlotte_mode_refuses_before_billing(): void
    {
        $config = config('prism-harness.agent');
        unset($config['modes']['charlotte_builder']);
        $this->app->instance(ModeRegistry::class, new ModeRegistry($config));
        $this->expectException(SiteRefused::class);
        $this->app->make(PublishedSiteGuide::class)->current();
    }

    public function test_charlotte_step_configuration_preserves_the_lab_environment_override(): void
    {
        $environment = Env::getRepository();
        $previous = $environment->get('FLABS_MAX_STEPS');
        try {
            $environment->set('FLABS_MAX_STEPS', '17');
            $this->assertSame(17, (require config_path('charlotte.php'))['max_steps']);
        } finally {
            if ($previous === null) {
                $environment->clear('FLABS_MAX_STEPS');
            } else {
                $environment->set('FLABS_MAX_STEPS', $previous);
            }
        }
    }
}
