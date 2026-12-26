<?php

declare(strict_types=1);

use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteAssetSet;
use App\Lab\Sites\SiteBriefImages;
use App\Lab\Sites\SiteReview;
use App\Lab\Sites\SiteReviewEvidence;
use App\Lab\Tests\LabTest;
use Prism\Browser\Capture\CapturedPage;
use Prism\Browser\Capture\PageFacts;
use Prism\Prism\ValueObjects\Media\Image;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';

// Pure reconstruction from actual SDK metadata and original captured PNGs.
// No DB, provider, queue, made-up measurements or model call.
if (! in_array($argv[1] ?? '', ['', 'v2', 'v3'], true)) {
    throw new InvalidArgumentException('Unknown control version.');
}
$root = dirname(__DIR__, 2).'/storage/framework/testing/'.match ($argv[1] ?? '') {
    'v3' => 'site-v3-images', 'v2' => 'site-refined-images', default => 'site-reviewed-images',
};
$fixture = json_decode(file_get_contents($root.'/fixtures.json'), true, flags: JSON_THROW_ON_ERROR);
$records = json_decode(file_get_contents($root.'/browser/capture-records.json'), true, flags: JSON_THROW_ON_ERROR);
$brief = array_values(array_filter(SiteBriefImages::briefs(), fn (array $row): bool => $row['slug'] === ReferencePages::IMAGE_BRIEF))[0];
$spec = SiteBriefImages::spec($brief);
$test = new LabTest(testId: 0, id: 'image-review-export', slug: $brief['slug'], lab: 'sites',
    title: $brief['title'], brief: $brief['brief'], structural: $brief['structural'], semantic: $brief['semantic'],
    kind: 'page', mustUseKinds: [], expectsPause: false, input: [], referenceGraph: null,
    referenceIds: [], digest: $spec->digest(), status: 'approved');
$manifest = SiteBriefImages::manifest($brief['slug']);
$out = [];
foreach ($fixture['cases'] as $name => $page) {
    $captures = [];
    $hashes = [];
    foreach ($records as $record) {
        if ($record['case'] !== $name) {
            continue;
        }
        $png = file_get_contents($root.'/browser/'.$record['png_file']);
        $hashes[] = hash('sha256', $png);
        $facts = $record['facts'];
        $captures[] = new CapturedPage($record['width'], $record['captured_width'], $record['viewport_height'],
            $record['page_height'], $record['captured_height'], $record['clipped'], Image::fromRawContent($png, 'image/png'), strlen($png),
            new PageFacts($facts['scroll_width'], $facts['horizontal_overflow'], $facts['small_targets'], $facts['small_targets_total'],
                $facts['images'], $facts['images_total']));
    }
    $catalogue = (new SiteAssetSet($spec->digest(), $page['manifestHash'], $manifest['assets']))->catalogue();
    $evidence = new SiteReviewEvidence($page['doc'], $captures, $catalogue);
    $prompt = SiteReview::prompt($test, $evidence);
    $json = explode("\n\nReview all three images.", explode("CODE-DERIVED FACTS:\n", $prompt, 2)[1], 2)[0];
    $out[$name] = ['imageSha256' => $hashes, 'facts' => json_decode($json, true, flags: JSON_THROW_ON_ERROR), 'prompt' => $prompt];
}
file_put_contents($root.'/browser/reviewer-inputs.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
echo 'Exported exact production SiteReview prompts/facts from24actualSDKcaptures;noDBormodelcalls.'."\n";
