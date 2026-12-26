<?php

declare(strict_types=1);

use App\KitSite\SiteData;
use ParticleAcademy\XFiles\Files\LlmsTxt;
use ParticleAcademy\XFiles\Files\RobotsTxt;
use ParticleAcademy\XFiles\Files\Sitemap;
use ParticleAcademy\XFiles\Registry;

// The site's well-known files, from the same site.json its pages come from.
return [
    'enabled' => true,
    'cache' => 0,
    'files' => static function (Registry $registry): void {
        if ((string) config('kitsite.data') === '') {
            return; // building or migrating the golden host: no site yet
        }

        $site = SiteData::get();
        $base = rtrim((string) config('app.url'), '/');
        $sitemap = Sitemap::make();
        $llms = LlmsTxt::make((string) $site['name'])->summary((string) ($site['summary'] ?? $site['name']));
        $links = [];

        foreach ((array) $site['pages'] as $page) {
            $sitemap->url($base.$page['route']);
            $links[] = ['title' => (string) $page['title'], 'url' => $base.$page['route'], 'description' => (string) ($page['description'] ?? '')];
        }

        $registry->add(RobotsTxt::make()->userAgent('*')->allowAll()->sitemap($base.'/sitemap.xml'));
        $registry->add($sitemap);
        $registry->add($llms->section('Pages', $links));
    },
];
