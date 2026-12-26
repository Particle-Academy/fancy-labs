<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Tests\TestSpec;

/** Reviewed, repository-owned input corpus; never a builder generation tool. */
final class SiteBriefImages
{
    public static function briefs(): array
    {
        return require database_path('data/site_image_briefs.php');
    }

    public static function spec(array $brief): TestSpec
    {
        return new TestSpec(lab: TestSpec::LAB_SITES, title: $brief['title'], brief: $brief['brief'],
            structural: $brief['structural'], semantic: $brief['semantic'], kind: 'page');
    }

    public static function directory(string $slug): string
    {
        foreach (self::briefs() as $brief) {
            if ($brief['slug'] === $slug) {
                return database_path('data/site-assets/v1/'.$slug);
            }
        }
        throw new SiteRefused('asset_brief_unknown');
    }

    public static function manifest(string $slug): array
    {
        return json_decode(file_get_contents(self::directory($slug).'/manifest.json'), true, 32, JSON_THROW_ON_ERROR);
    }
}
