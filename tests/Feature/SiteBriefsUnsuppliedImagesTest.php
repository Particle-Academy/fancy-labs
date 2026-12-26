<?php

declare(strict_types=1);

use App\Lab\Certify\Benchmarks;
use App\Lab\Sites\SiteBriefImages;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * Four of the original one-page briefs named `/images/*.jpg` files that no run
 * ever received: the one-page lanes have no asset set, and cms_assets() refuses
 * raw source URLs anyway. Their rubric still required the photos, so the
 * reviewer gated a page for leaving out images it could not have placed --
 * runs 424, 428 and 430 (tests 28, 32, 34) scored 0 for it. That is a defect in
 * the instrument, not in the builder.
 *
 * The lab already intends the fix: the `-images-v1` copies are where images are
 * supplied (through cms_assets()). The originals are amended, audited, so their
 * rubric requires only what was supplied -- nothing -- and the images-v1 briefs
 * stay byte-identical.
 */

uses(TestCase::class, RefreshDatabase::class);

const UI_SLUGS = ['bakery-local-site', 'nonprofit-donation-site', 'app-launch-site', 'studio-portfolio-site'];
const UI_MIGRATION = 'migrations/2026_11_13_000700_remove_unsupplied_images_from_site_briefs.php';

/** A rubric line that requires an image the page was given. */
function uiRequiresAnImage(string $semantic): bool
{
    return (bool) preg_match('~uses?\s+(the\s+|both\s+|two\s+)*(photos?|screenshots?)|and\s+image\s+\(with\s+alt~i', $semantic);
}

it('no charlotte-website brief without an asset set names an image file or requires one', function () {
    $tests = new LabTests;
    $checked = 0;

    foreach ((new Benchmarks)->find('charlotte-website')['tests'] as $id) {
        $test = $tests->find((int) $id);
        if (str_ends_with((string) $test['slug'], '-images-v1')) {
            continue; // supplied through cms_assets(); covered by SiteReviewedImagesTest
        }
        $checked++;

        expect($test['brief'].' '.$test['semantic'])->not->toMatch('~/images/~', (string) $test['slug']);
        expect(uiRequiresAnImage($test['semantic']))->toBeFalse((string) $test['slug']);
    }

    // The denominator: all twelve one-page originals were looked at.
    expect($checked)->toBe(12);
});

it('the amended words say no images were supplied and keep every other fact', function () {
    $originals = array_column(require database_path('data/site_briefs_original.php'), null, 'slug');
    $amended = array_column(require database_path('data/site_briefs.php'), null, 'slug');

    expect(array_keys($amended))->toBe(array_keys($originals));

    foreach ($originals as $slug => $old) {
        $new = $amended[$slug];
        expect($new['set'])->toBe($old['set'])
            ->and($new['title'])->toBe($old['title'])
            ->and($new['structural'])->toBe($old['structural']);

        if (! in_array($slug, UI_SLUGS, true)) {
            expect($new['brief'])->toBe($old['brief'], $slug)
                ->and($new['semantic'])->toBe($old['semantic'], $slug);

            continue;
        }

        expect($new['brief'])->not->toContain('/images/')
            ->and($new['brief'])->toMatch('~no (photos?|photographs?|screenshots?|project images?) (are|is) supplied~i')
            ->and(uiRequiresAnImage($new['semantic']))->toBeFalse($slug)
            ->and($new['semantic'])->toContain('so none is required');

        // Only the image sentences changed: every remaining line of the old words survives.
        $strip = fn (string $s) => preg_replace('~[^a-z0-9$]+~i', ' ', $s);
        foreach (['14 Alder Street', '(555) 010-4477', '1180042', '$3.99/month', 'Kiln Coffee', '2024', 'June 2027'] as $fact) {
            if (str_contains($old['brief'], $fact)) {
                expect($new['brief'])->toContain($fact);
            }
        }
        expect(strlen($strip($new['semantic'])))->toBeGreaterThan(200);
    }
});

it('a fresh lab is seeded with the current words, approved, in the benchmark, and amends nothing', function () {
    $tests = new LabTests;
    $amended = array_column(require database_path('data/site_briefs.php'), null, 'slug');
    $benchmark = (new Benchmarks)->find('charlotte-website')['tests'];

    foreach (UI_SLUGS as $slug) {
        $test = $tests->findBySlug($slug);
        expect($test['status'])->toBe('approved')
            ->and($test['brief'])->toBe($amended[$slug]['brief'])
            ->and($test['semantic'])->toBe($amended[$slug]['semantic'])
            ->and($benchmark)->toContain($test['id']);
    }

    (require database_path(UI_MIGRATION))->up();
    expect(DB::table('lab_test_amendments')->whereIn('slug', UI_SLUGS)->count())->toBe(0);
});

it('amends a brief still holding the old words, once, and leaves the images-v1 briefs alone', function () {
    $tests = new LabTests;
    $originals = array_column(require database_path('data/site_briefs_original.php'), null, 'slug');
    $imageDigests = collect(SiteBriefImages::briefs())->mapWithKeys(fn (array $b) => [$b['slug'] => $tests->findBySlug($b['slug'])['digest']])->all();

    // The live lab's state before the fix: the bakery brief approved with the old words.
    $current = $tests->findBySlug('bakery-local-site');
    DB::table('lab_tests')->where('id', $current['id'])->update(['brief' => $originals['bakery-local-site']['brief'], 'semantic' => $originals['bakery-local-site']['semantic']]);
    $before = DB::table('lab_test_amendments')->count();

    $migration = require database_path(UI_MIGRATION);
    $migration->up();

    $new = $tests->findBySlug('bakery-local-site');
    expect($new['id'])->not->toBe($current['id'])
        ->and($new['status'])->toBe('approved')
        ->and($new['brief'])->not->toContain('/images/')
        ->and($tests->find($current['id'])['status'])->toBe('superseded')
        ->and(DB::table('lab_test_amendments')->count())->toBe($before + 1)
        ->and((new Benchmarks)->find('charlotte-website')['tests'])->toContain($new['id']);

    $audit = DB::table('lab_test_amendments')->where('to_test_id', $new['id'])->first();
    expect($audit->slug)->toBe('bakery-local-site')
        ->and((int) $audit->from_test_id)->toBe($current['id'])
        ->and($audit->reason)->toContain('no asset')
        ->and($audit->reason)->toContain('images-v1');

    // Idempotent: nothing more is amended on a second run.
    $migration->up();
    expect(DB::table('lab_test_amendments')->count())->toBe($before + 1);

    foreach ($imageDigests as $slug => $digest) {
        $test = $tests->findBySlug($slug);
        expect($test['digest'])->toBe($digest)
            ->and($test['digest'])->toBe(SiteBriefImages::spec(collect(SiteBriefImages::briefs())->firstWhere('slug', $slug))->digest());
    }
});
