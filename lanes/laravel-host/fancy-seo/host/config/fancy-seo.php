<?php

/*
| The host's published fancy-seo config (php artisan vendor:publish
| --tag=fancy-seo-config), edited the way a consumer edits it: a site name, a
| default social card, a security contact from the environment, and the
| per-page Markdown route switched on. Everything else is the package's default.
*/

return [
    'site_name' => env('FANCY_SEO_SITE_NAME', 'Lab SEO Site'),
    'url' => env('FANCY_SEO_URL', config('app.url')),
    'title' => null,
    'description' => 'The lab\'s host for fancy-seo: guides, a handbook and the discovery files a crawler reads.',
    'image' => '/images/default-card.png',
    'image_alt' => 'Lab SEO Site card',
    'image_width' => 1200,
    'image_height' => 630,
    'image_type' => 'image/png',
    'locale' => 'en_US',
    'type' => 'website',
    'twitter_site' => '@labseo',
    'theme_color' => '#0f172a',

    'robots' => 'index, follow, max-image-preview:large',
    'noindex_robots' => 'noindex, nofollow',
    'noindex_routes' => [],

    'csp_nonce' => null,

    'routes' => [
        'enabled' => true,
        'sitemap' => true,
        'robots' => true,
        'llms' => true,
        'security' => true,
        'humans' => true,
        'markdown' => true,
    ],

    'robots_txt' => [
        'disallow' => ['/admin', '/login', '/logout'],
        'ai_bots' => [
            'GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-Web',
            'anthropic-ai', 'PerplexityBot', 'Google-Extended', 'Applebot-Extended',
            'CCBot', 'Amazonbot', 'Meta-ExternalAgent', 'cohere-ai',
        ],
    ],

    'security_txt' => [
        'contact' => env('FANCY_SEO_SECURITY_CONTACT'),
        'languages' => 'en',
    ],
];
