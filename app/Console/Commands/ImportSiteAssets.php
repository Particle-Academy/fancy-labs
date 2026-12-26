<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteRefused;
use Illuminate\Console\Command;
use JsonException;

/** Operator-only: generated masters are reviewed before this command is used. */
final class ImportSiteAssets extends Command
{
    protected $signature = 'sites:assets-import {manifest : Reviewed brief manifest JSON; files are beside it}';

    protected $description = 'Import a measured, immutable image set for an approved site brief (no generation)';

    public function handle(SiteAssets $assets): int
    {
        $path = realpath($this->argument('manifest'));
        if ($path === false || ! is_file($path) || filesize($path) > 131072) {
            $this->error('A bounded reviewed manifest file is required.');

            return self::FAILURE;
        }
        try {
            $encoded = file_get_contents($path, length: 131073);
            $manifest = json_decode($encoded, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($manifest)) {
                throw new SiteRefused('asset_manifest_refused');
            }
            $result = $assets->import($manifest, dirname($path));
        } catch (SiteRefused|JsonException $error) {
            $this->error($error instanceof SiteRefused ? $error->reason : 'asset_manifest_refused');

            return self::FAILURE;
        }
        $this->info('Imported immutable asset set '.$result['manifestHash'].' for '.$result['briefDigest'].'.');

        return self::SUCCESS;
    }
}
