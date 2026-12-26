<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ParticleAcademy\XFiles\Files\LlmsTxt;
use ParticleAcademy\XFiles\Files\RobotsTxt;
use ParticleAcademy\XFiles\Files\SecurityTxt;
use ParticleAcademy\XFiles\Files\Sitemap;
use ParticleAcademy\XFiles\Registry;
use ParticleAcademy\XFiles\Robots\RobotsPolicy;

/** Only the consumer half; the installed package renders and serves every file. */
final class LabXFilesProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app['config']->set('x-files.enabled', true);
        $this->app['config']->set('x-files.cache', 0);
        $this->app['config']->set('x-files.files', static function (Registry $registry): void {
            $base = rtrim((string) config('app.url'), '/');
            $registry->add(RobotsTxt::make()->userAgent('*')->allowAll()->allow('/admin*')->protect('/admin', '/internal')
                ->userAgent('ResearchBot')->allow('/internal')->allow('/docs')->sitemap($base.'/sitemap.xml'));
            $registry->add(SecurityTxt::make()->contact('mailto:security@example.test')->expires(new DateTimeImmutable('+30 days'))->canonical($base.'/.well-known/security.txt')->preferredLanguage('en'));
            $registry->add(LlmsTxt::make('Lab Well Known')->summary('Real candidate HTTP host')->section('Guides', [['title' => 'First guide', 'url' => $base.'/docs?one=1&two=2', 'notes' => 'Published guide']]));
            $registry->add(Sitemap::make()->url($base.'/docs?one=1&two=2', '2026-12-21', 'weekly', '0.8')->url($base.'/about'));
        });
    }

    public function boot(): void
    {
        Route::get('/__lab/well-known', static fn () => response((string) User::query()->where('email', 'xfiles-host@example.test')->value('name')));
        Route::post('/__lab/x-files/policy', static function (Request $request): array {
            $start = hrtime(true);
            $allowed = RobotsPolicy::parse((string) $request->input('robots'))->allowed((string) $request->input('path'), (string) $request->input('agent', '*'));

            return ['allowed' => $allowed, 'elapsed_ms' => (hrtime(true) - $start) / 1e6];
        });
        Route::post('/__lab/x-files/line', static function (Request $request): array {
            $value = (string) $request->input('value');
            $file = match ($request->input('field')) {
                'robots-agent' => RobotsTxt::make()->userAgent($value),
                'robots-disallow' => RobotsTxt::make()->disallow($value),
                'robots-allow' => RobotsTxt::make()->allow($value),
                'robots-sitemap' => RobotsTxt::make()->sitemap($value),
                'robots-host' => RobotsTxt::make()->host($value),
                'security-contact' => SecurityTxt::make()->contact($value),
                'security-canonical' => SecurityTxt::make()->canonical($value),
                'security-language' => SecurityTxt::make()->preferredLanguage($value),
                'llms-title' => LlmsTxt::make($value),
                'llms-summary' => LlmsTxt::make('Fixture')->summary($value),
                'llms-section' => LlmsTxt::make('Fixture')->section($value, []),
                'llms-link' => LlmsTxt::make('Fixture')->section('Guide', [['title' => $value, 'url' => 'https://example.test/guide']]),
                default => abort(422),
            };

            return ['body' => $file->render()];
        });
    }
}
