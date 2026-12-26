<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Sites\Fonts\FontAdmission;
use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontProviderHttp;
use App\Lab\Sites\Fonts\GoogleFontCatalogue;
use App\Lab\Sites\Fonts\SiteBundledFonts;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\Fonts\SiteFrozenFonts;
use App\Lab\Sites\Fonts\SiteGoogleFonts;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory;
use Prism\Browser\Exceptions\BrowserRefused;

/** No agent tool exposes these network/admission operations. */
final class SiteFontsCommand extends Command
{
    protected $signature = 'sites:fonts {action : catalogue, bundle, seed, import or admit} {value? : Exact family or manifest SHA256} {--weights=400} {--styles=normal} {--directory=* : Optional exact official OFL catalogue directories}';

    protected $description = 'Prepare immutable licensed font assets or admit them after native browser verification';

    public function handle(Factory $http, SiteFontStore $store): int
    {
        $action = $this->argument('action');
        $value = $this->argument('value');
        if (! in_array($action, ['catalogue', 'bundle', 'seed', 'import', 'admit'], true)
            || (in_array($action, ['catalogue', 'bundle', 'seed'], true) && $value !== null)
            || (in_array($action, ['import', 'admit'], true) && (! is_string($value) || $value === ''))
            || ($action !== 'catalogue' && $this->option('directory') !== [])) {
            $this->error('Font operation refused: invalid_arguments');

            return self::FAILURE;
        }
        try {
            $provider = new FontProviderHttp($http, hrtime(true) + ($action === 'catalogue' ? 900 : 120) * 1_000_000_000);
            $catalogue = new GoogleFontCatalogue($provider, $store);
            $weights = explode(',', (string) $this->option('weights'));
            if ($action === 'import' && ! array_all($weights, static fn (string $w): bool => preg_match('/\A[1-9][0-9]{0,3}\z/D', $w) === 1)) {
                throw new FontImportRefused('font_variant_refused');
            }
            $sha = match ($action) {
                'catalogue' => $catalogue->refresh($this->option('directory') ?: null),
                'bundle' => app(SiteBundledFonts::class)->prepareInter(),
                'seed' => app(SiteFrozenFonts::class)->prepareSourceSerif(),
                'import' => (new SiteGoogleFonts($catalogue, $provider, $store))->prepare($value, array_map(intval(...), $weights), explode(',', (string) $this->option('styles'))),
                'admit' => app(FontAdmission::class)->admit($value),
            };
            $this->line($sha);

            return self::SUCCESS;
        } catch (FontImportRefused $error) {
            $this->error('Font operation refused: '.$error->reason);

            return self::FAILURE;
        } catch (BrowserRefused $error) {
            $this->error('Font verification refused: '.$error->code());

            return self::FAILURE;
        }
    }
}
