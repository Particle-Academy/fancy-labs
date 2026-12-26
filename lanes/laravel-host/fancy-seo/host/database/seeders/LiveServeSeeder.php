<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\LabSeoPage;
use Illuminate\Database\Seeder;

/**
 * The fancy-seo live host's fixture: the pages its sitemap, llms.txt and
 * Markdown are built from (the script's `pages`). The draft must appear in none
 * of them. The sitemap listing a seeded slug is the visibility probe.
 */
class LiveServeSeeder extends Seeder
{
    public function run(): void
    {
        $doc = json_decode((string) file_get_contents((string) env('LAB_SCENARIOS')), true, 64, JSON_THROW_ON_ERROR);
        foreach ($doc['live']['pages'] as $page) {
            LabSeoPage::query()->create($page);
        }
    }
}
