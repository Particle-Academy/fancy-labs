<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\KitSite\KitManifest;
use App\Lab\KitSite\KitSiteHost;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Build, rebuild or describe the golden kit site host
 * (App\Lab\KitSite\KitSiteHost), outside any lane.
 *
 *   php artisan lab:kit-host                       # build if its key has none, then describe it
 *   php artisan lab:kit-host --refresh             # rebuild: registry latest moved
 *   php artisan lab:kit-host --check-kit=kit.json  # every published package installed or excluded?
 */
final class LabKitHostCommand extends Command
{
    protected $signature = 'lab:kit-host
        {--refresh : Rebuild even when the current key is built (registry latest moved)}
        {--check-kit= : A `php artisan kit:status --json` file from px-ui-sandbox: name every published package the manifest neither installs nor excludes}
        {--status : Describe the current golden without building}';

    protected $description = 'Build or describe the golden kit site host the full-kit benchmark serves.';

    public function handle(): int
    {
        if (($file = $this->option('check-kit')) !== null) {
            $status = json_decode((string) @file_get_contents((string) $file), true);
            if (! is_array($status)) {
                $this->error("Cannot read {$file} as kit:status JSON. A failed read is not a pass.");

                return self::FAILURE;
            }
            $missing = KitManifest::unclassified($status);
            $published = count(array_filter($status, static fn (array $r): bool => ($r['state'] ?? '') === 'published'));
            $this->line("  visited {$published} published packages");
            if ($missing !== []) {
                $this->error('  neither installed nor excluded: '.implode(', ', $missing));

                return self::FAILURE;
            }
            $this->info('  every published package is installed in the host or excluded with a reason.');

            return self::SUCCESS;
        }

        $host = new KitSiteHost;

        try {
            $info = $this->option('status')
                ? ($host->info() ?? throw new RuntimeException('Not built: key '.$host->key().' has no golden host. Run lab:kit-host.'))
                : $host->ensure(fn (string $m) => $this->line('  '.$m), (bool) $this->option('refresh'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('');
        $this->line('  <options=bold>golden kit host</> '.$host->dir());
        $this->line('  key '.$info['key'].'   starter '.$info['starter_commit'].'   built '.$info['built_at']);
        $this->line('  npm packages '.count($info['npm']).'   composer packages '.count($info['composer']).'   candidates '.count($info['candidates']));
        if (isset($info['timings_s'])) {
            $this->line('  timings (s): '.implode(', ', array_map(static fn ($k, $v) => "{$k} {$v}", array_keys($info['timings_s']), $info['timings_s'])));
        }

        return self::SUCCESS;
    }
}
