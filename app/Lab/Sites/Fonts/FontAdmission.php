<?php

declare(strict_types=1);

namespace App\Lab\Sites\Fonts;

use Composer\InstalledVersions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;

/** Operator admission uses the published capture engine. Candidates never enter a page resolver. */
final readonly class FontAdmission
{
    public function __construct(private SiteFontStore $store, private SiteFontManifest $manifests, private FontProbe $probe, private PageCapture $browser) {}

    private static function refuse(): never
    {
        throw new FontImportRefused('font_verification_refused');
    }

    public function admit(string $sha): string
    {
        $started = hrtime(true);
        $manifest = $this->store->manifest($sha);
        $this->manifests->asset($sha, true);
        $count = $this->probe->batchCount($sha);
        if ($count < 1 || $count > 32) {
            self::refuse();
        }
        $batches = [];
        for ($batch = 0; $batch < $count; $batch++) {
            $remaining = 300 - (hrtime(true) - $started) / 1e9;
            if ($remaining < 20) {
                self::refuse();
            }
            $page = $this->probe->page($sha, $batch);
            $path = URL::temporarySignedRoute('sites.font-probe', now()->addMinutes(10), ['manifest' => $sha, 'batch' => $batch], absolute: false);
            $url = rtrim((string) config('app.url'), '/').$path;
            $captured = $this->browser->capture($url, new CaptureRequest([375], fullPage: false, clip: false,
                waitForReadyAttribute: true, measure: true, timeoutSeconds: (int) min(30, floor($remaining - 15)), requireFonts: $page['required']));
            $batches[] = FontCaptureEvidence::measured($captured[0]->facts ?? null, $page['required']);
        }
        // Recheck all immutable bytes after decoding and before the atomic pointer change.
        $this->manifests->asset($sha, true);
        $evidence = json_encode(['schema' => 1, 'manifestSha256' => $sha,
            'capturer' => ['name' => 'particle-academy/prism-browser', 'version' => InstalledVersions::getPrettyVersion('particle-academy/prism-browser'),
                'reference' => InstalledVersions::getReference('particle-academy/prism-browser')], 'batches' => $batches], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (strlen($evidence) > 512 * 1024 || (hrtime(true) - $started) / 1e9 > 300) {
            self::refuse();
        }
        DB::transaction(function () use ($sha, $manifest, $evidence): void {
            $row = DB::table('site_font_manifests')->where('sha256', $sha)->lockForUpdate()->first();
            if ($row === null || $row->source !== $manifest['source'] || $row->family !== $manifest['family']) {
                self::refuse();
            }
            DB::table('site_font_manifests')->where('sha256', $sha)->update(['verified_at' => now(), 'verification_json' => $evidence]);
            DB::table('site_font_families')->updateOrInsert(['source' => $manifest['source'], 'family' => $manifest['family']], ['manifest_sha256' => $sha, 'updated_at' => now()]);
        });

        return $sha;
    }
}
