<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\LabSeoPage;
use FancySeo\FancySeo;
use FancySeo\JsonLd;
use FancySeo\SitemapBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The half of fancy-seo a consumer writes, as its AGENTS.md describes:
 *
 * - site-wide defaults (a WebSite JSON-LD node), a per-route resolver for the
 *   guide pages read from the host's own table, a catch-all resolver adding
 *   keywords, and `admin.*`-style noindex routes;
 * - a sitemap provider that ADDS what the host publishes (and, like a real
 *   site, also lists a few paths robots.txt disallows, which the package must
 *   drop), llms.txt and llms-full.txt built from the same pages, and the
 *   per-page Markdown renderer;
 * - pages that render <x-fancy-seo::head> with a CSP nonce, one of which sets a
 *   controller payload with FancySeo::for() carrying hostile strings.
 *
 * The published config (config/fancy-seo.php) names the site, the default
 * social card and the security contact, and switches the Markdown route on.
 */
class LabSeoProvider extends ServiceProvider
{
    public const NONCE = 'lab-nonce-7f3a91';

    public function boot(): void
    {
        $seo = $this->app->make(FancySeo::class);
        $base = rtrim((string) config('fancy-seo.url'), '/');

        $seo->defaults(['jsonLd' => [JsonLd::website('Lab SEO Site', $base.'/')]])
            ->route('lab.guides.show', static function (array $params) use ($base): array {
                $page = LabSeoPage::query()->published()->where('slug', (string) ($params['slug'] ?? ''))->first();

                return $page === null ? [] : [
                    'title' => $page->title,
                    'description' => $page->summary,
                    'type' => 'article',
                    'image' => '/images/guides/'.$page->slug.'.png',
                    'jsonLd' => [JsonLd::article($page->title, $base.$page->path())],
                ];
            })
            ->route('lab.layered', [
                'title' => 'Route title layer',
                'description' => 'The route resolver\'s description of the layered page, long enough for the linter.',
                'jsonLd' => [JsonLd::breadcrumbList([['name' => 'Home', 'url' => $base.'/'], ['name' => 'Layered', 'url' => $base.'/lab-seo/layered']])],
            ])
            ->resolveUsing(static fn (Request $request): array => str_starts_with($request->path(), 'lab-seo') ? ['keywords' => ['lab', 'seo', 'host']] : [])
            ->noindexRoutes(['lab.admin.*'])
            ->sitemap(static function (SitemapBuilder $map): void {
                $map->add('/', '1.0', 'daily');
                foreach (LabSeoPage::query()->published()->get() as $page) {
                    $map->add($page->path(), '0.8', 'weekly', $page->updated_on);
                }
                // A real site's sitemap also names paths it should not: the
                // package must drop every one robots.txt disallows.
                $map->addMany(['/admin/reports', '/login', '/administrator/handbook']);
            })
            ->llms(static function (FancySeo $seo): string {
                $lines = ['# Lab SEO Site', '', '> Guides for the lab\'s fancy-seo host.', '', '## Guides', ''];
                foreach (LabSeoPage::query()->published()->get() as $page) {
                    $lines[] = '- ['.$page->title.']('.$seo->baseUrl().$page->path().'): '.$page->summary;
                }

                return implode("\n", $lines)."\n";
            })
            ->llms(static function (FancySeo $seo): string {
                $out = "# Lab SEO Site (full)\n";
                foreach (LabSeoPage::query()->published()->get() as $page) {
                    $out .= "\n## ".$page->title."\n\n".$page->body."\n";
                }

                return $out;
            }, true)
            ->markdownUsing(static function (string $path): ?string {
                if (! str_starts_with($path, '/lab-seo/guides/')) {
                    return null;
                }
                $page = LabSeoPage::query()->published()->where('slug', substr($path, strlen('/lab-seo/guides/')))->first();

                return $page === null ? null : '# '.$page->title."\n\n".$page->body."\n";
            });

        Route::middleware('web')->group(static function (): void {
            $page = static fn (string $heading) => response()->view('lab-seo.page', ['heading' => $heading, 'nonce' => self::NONCE]);

            Route::get('/lab-seo/guides/{slug}', static function (string $slug) use ($page) {
                $found = LabSeoPage::query()->published()->where('slug', $slug)->first();
                abort_if($found === null, 404);

                return $page($found->title);
            })->name('lab.guides.show');

            Route::get('/lab-seo/layered', static function (FancySeo $seo) use ($page) {
                $seo->for(['title' => 'Controller title wins', 'jsonLd' => [JsonLd::article('Layered article', rtrim((string) config('fancy-seo.url'), '/').'/lab-seo/layered')]]);

                return $page('Layered');
            })->name('lab.layered');

            Route::get('/lab-seo/hostile', static function (FancySeo $seo) use ($page) {
                $seo->for([
                    'title' => 'Hostile </title><script>alert(1)</script>',
                    'description' => '"><script>alert(2)</script>',
                    'jsonLd' => [['@context' => 'https://schema.org', '@type' => 'WebPage', 'name' => '</script><script>alert(3)</script>']],
                ]);

                return $page('Hostile');
            })->name('lab.hostile');

            Route::get('/lab-seo/admin/dashboard', static fn () => $page('Admin'))->name('lab.admin.dashboard');

            Route::get('/lab-seo/private', static function (FancySeo $seo) use ($page) {
                $seo->for(['title' => 'Private page of the host', 'noindex' => true]);

                return $page('Private');
            })->name('lab.private');

            // The host's own Markdown file at a .md path: the package's
            // {path}.md catch-all must not take it over.
            Route::get('/lab-seo/changelog.md', static fn () => response("# Host changelog\n", 200, ['Content-Type' => 'text/markdown; charset=utf-8']))
                ->name('lab.changelog');
        });
    }
}
