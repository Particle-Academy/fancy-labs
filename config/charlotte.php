<?php

return [
    // Approved lab tests already permit agent edits to their isolated drafts.
    // The lab never publishes; the host repository refuses publication.
    'autonomy' => 'full',
    'max_steps' => (int) env('FLABS_MAX_STEPS', 40),
    // A normal queued RunLaneJob already owns the lane scope and durable budget.
    // Use Charlotte's stock queue dispatcher inside that job, on the sync driver.
    'queue' => ['connection' => 'sync'],
    'provider_options' => ['cache_control' => ['type' => 'ephemeral'], 'inference_geo' => 'global', 'effort' => 'medium'],
    'routes' => ['enabled' => false],
    // Render, critique, revise (Charlotte 0.4.0): the lab's draft capture is the
    // renderer (LabCharlotteServiceProvider), so every Charlotte lane runs one
    // critique and one revision. The critic sees each width as 900 px viewport
    // sections at native resolution (SiteCharlotteRenderer, ViewportSections),
    // names observable defects and gives no score. The critic is Haiku 5.5
    // (priced in lab.prices); its spend is `site_critic` in the run's ledger,
    // under the lane's page cap and the session cap. The lab's reviewer then
    // judges the page before AND after the revision (SiteLabRunner), per A/B
    // arm (lab.sites.critique_revision_screenshot). null = on;
    // FLABS_SITE_CRITIQUE=false turns it off (phpunit.xml does, for every test
    // that is not about it).
    'critique' => [
        'enabled' => env('FLABS_SITE_CRITIQUE') === null ? null : filter_var(env('FLABS_SITE_CRITIQUE'), FILTER_VALIDATE_BOOL),
        'provider' => 'anthropic',
        'model' => env('FLABS_SITE_CRITIC_MODEL', 'claude-haiku-5-5'),
        'max_revisions' => 1,
        'max_steps' => 1,
        'max_cost_usd' => 0.05,
        // Thinking INCLUDED: Haiku 5.5 thinks by default, and at 2048 runs
        // 579/580 spent two thirds of it thinking and cut the reply off.
        'max_output_tokens' => 4096,
        'max_items' => 8,
        'widths' => [375, 768, 1280],
    ],
];
