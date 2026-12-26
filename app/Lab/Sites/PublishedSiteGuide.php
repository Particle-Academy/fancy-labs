<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Http\Controllers\SiteAssetController;
use App\Http\Controllers\SiteFontObjectController;
use App\Http\Controllers\SiteFontProbeController;
use App\Http\Controllers\SiteRenderController;
use App\Lab\Certify\CandidateInstaller;
use Charlotte\Critique\CriticMode;
use Charlotte\Critique\CritiqueSettings;
use Charlotte\Guide\BuilderMode;
use Charlotte\Guide\Guides;
use Composer\InstalledVersions;
use FancyCms\Render\BundledFonts;
use FancyCms\Render\CssEmitter;
use FancyCms\Render\PageRenderer;
use InvalidArgumentException;
use Prism\Harness\Modes\ModeRegistry;
use ReflectionClass;

/** No source alias or private prompt; this is what Composer installed. */
final readonly class PublishedSiteGuide implements SiteGuideSource
{
    public function __construct(private ModeRegistry $modes) {}

    public function current(): SiteGuideVersion
    {
        $guide = app(Guides::class)->current()->guide;
        try {
            $builder = $this->modes->resolve(BuilderMode::NAME);
        } catch (InvalidArgumentException) {
            throw new SiteRefused('guide_mode_stale');
        }
        if ($guide === '' || substr_count($builder->systemPrompt, $guide) !== 1) {
            throw new SiteRefused('guide_mode_stale');
        }
        $packages = [];
        foreach (['builder' => 'particle-academy/charlotte', 'capturer' => 'particle-academy/prism-browser', 'harness' => 'particle-academy/prism-harness'] as $key => $package) {
            $packages[$key] = ['name' => $package, 'version' => InstalledVersions::getPrettyVersion($package), 'reference' => InstalledVersions::getReference($package)];
        }
        $code = [];
        $packages['font_assets'] = ['bundledInter' => array_column(BundledFonts::interFiles(), 'sha256'), 'sourceSerif4' => Fonts\SiteFrozenFonts::SOURCE_SERIF_SHA];
        $packages['builder_max_continuations'] = max(0, (int) config('charlotte.max_continuations', 3));
        $packages['builder_effort'] = $builder->providerOptions['effort'] ?? null;
        // Render, critique, revise changes what a lane measures: whether it
        // runs, on which critic, with what limits, and the critic's prompt.
        $critique = CritiqueSettings::fromConfig(config());
        $packages['builder_critique'] = $critique->enabled === false ? null : [
            'provider' => $critique->provider, 'model' => $critique->model, 'max_revisions' => $critique->maxRevisions,
            'max_steps' => $critique->maxSteps, 'max_cost_usd' => $critique->maxCostUsd, 'max_output_tokens' => $critique->maxOutputTokens,
            'max_items' => $critique->maxItems, 'widths' => $critique->widths, 'prompt' => hash('sha256', CriticMode::prompt()),
        ];
        foreach ([PageRenderer::class, CssEmitter::class, PageChecks::class, SiteRenderController::class,
            Charlotte\SiteCharlotteBuilder::class, Charlotte\SiteCharlotteScope::class, Charlotte\SiteCharlottePages::class,
            Charlotte\SiteCharlotteAssets::class, Charlotte\SiteCharlotteContexts::class, Charlotte\SiteCharlotteObserver::class,
            Charlotte\SiteCharlotteBrief::class,
            Charlotte\SiteCharlotteEvents::class, Charlotte\SiteCharlotteRenderer::class, SiteSpendBudget::class,
            SiteSessions::class, SiteBudgetObserver::class, SiteHarnessPricing::class,
            BrowserPageCapture::class, HarnessSiteModels::class, SiteReviewEvidence::class, SiteReview::class,
            SiteAssets::class, SiteAssetSet::class, SiteImagePolicy::class, SiteCaptureImages::class,
            SiteRunContext::class, SiteRsiScope::class, ReferencePages::class, RefinedReferencePages::class, ImageReferencePagesV3::class, ImageReferencePagesV4::class, SiteBriefImages::class, SiteReviewerProof::class,
            SiteAssetController::class, Fonts\SiteFontBindings::class, Fonts\SiteFontManifest::class,
            Fonts\SiteFontStore::class, Fonts\FontCaptureEvidence::class, Fonts\SiteCaptureFonts::class,
            Fonts\FontWoff2::class, Fonts\FontProbe::class, Fonts\FontProbeUrls::class, Fonts\FontAdmission::class,
            Fonts\SiteBundledFonts::class, Fonts\SiteFrozenFonts::class, SiteFontObjectController::class, SiteFontProbeController::class] as $class) {
            $code[$class] = hash_file('sha256', (new ReflectionClass($class))->getFileName());
        }
        $reviewer = $this->modes->resolve('site_reviewer');
        $code['image_briefs'] = hash_file('sha256', database_path('data/site_image_briefs.php'));
        $packages['instrument_hash'] = hash('sha256', json_encode([
            'code' => $code, 'builder' => $packages['builder'], 'capture' => $packages['capturer'], 'harness' => $packages['harness'],
            'font_assets' => $packages['font_assets'],
            'builder_max_continuations' => $packages['builder_max_continuations'],
            'builder_effort' => $packages['builder_effort'],
            'builder_critique' => $packages['builder_critique'],
            'review_prompt' => $reviewer->systemPrompt, 'review_schema' => SiteReview::schema()->toArray(),
            'review_tools' => $reviewer->tools, 'review_max_steps' => $reviewer->maxSteps,
        ], JSON_THROW_ON_ERROR));
        $packages['pricing_hash'] = hash('sha256', json_encode(config('lab.prices'), JSON_THROW_ON_ERROR));
        $packages['builder_policy_hash'] = hash('sha256', json_encode([
            'prefix' => str_replace($guide, '{published-guide}', $builder->systemPrompt),
            'tools' => $builder->tools, 'max_steps' => $builder->maxSteps,
            'max_continuations' => $packages['builder_max_continuations'],
            'options' => array_intersect_key($builder->providerOptions, array_flip(['cache_control', 'inference_geo', 'effort'])),
        ], JSON_THROW_ON_ERROR));

        // A release, or the exact commit lab:install-candidate recorded (a candidate).
        return SiteGuideVersion::installed($guide, (string) InstalledVersions::getPrettyVersion(SiteGuideVersion::PACKAGE),
            (string) InstalledVersions::getReference(SiteGuideVersion::PACKAGE), $packages, app(CandidateInstaller::class)->state());
    }
}
