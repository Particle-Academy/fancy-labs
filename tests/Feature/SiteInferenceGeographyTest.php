<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteHarnessPricing;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Anthropic\Handlers\Structured;
use Prism\Prism\Providers\Anthropic\Handlers\Text;
use Prism\Prism\Schema\ObjectSchema;
use Tests\TestCase;

final class SiteInferenceGeographyTest extends TestCase
{
    public function test_every_site_mode_declares_its_inference_geography(): void
    {
        foreach (['site_builder', 'site_reviewer', 'site_improver'] as $name) {
            $options = app(ModeRegistry::class)->resolve($name)->providerOptions;
            $this->assertSame('global', $options['inference_geo'] ?? null, $name);
        }
    }

    public function test_installed_provider_omits_geo_so_the_host_prices_the_maximum_multiplier(): void
    {
        $options = ['inference_geo' => 'global'];
        $text = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withPrompt('offline fixture')->withProviderOptions($options)->toRequest();
        $structured = Prism::structured()->using('anthropic', 'claude-sonnet-5-5')->withPrompt('offline fixture')
            ->withSchema(new ObjectSchema('fixture', 'fixture', [], []))->withProviderOptions($options)->toRequest();
        // Stream::sendRequest delegates to the same Text payload builder.
        foreach ([Text::buildHttpRequestPayload($text), Structured::buildHttpRequestPayload($structured)] as $payload) {
            $this->assertArrayNotHasKey('inference_geo', $payload, 'Reassess the fallback when a released provider adds wire support.');
        }
        $price = SiteHarnessPricing::forModel('claude-sonnet-5-5', $options)['anthropic']['claude-sonnet-5-5'];
        $this->assertSame(1.1, $price['multiplier']);
    }
}
