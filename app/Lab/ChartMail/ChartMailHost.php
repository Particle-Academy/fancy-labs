<?php

declare(strict_types=1);

namespace App\Lab\ChartMail;

use App\Lab\Advisor\AdvisorCandidates;
use App\Lab\ConnectorForward\ConnectorForwardPackages;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use LabChartMail\Provenance;
use RuntimeException;
use Symfony\Component\Process\Process;

/** A minimal Laravel app; canonical checkouts, vendors and candidate registries are read-only. */
class ChartMailHost
{
    public const MINIMUM_VERSIONS = ['fancy-cms' => '0.13.0', 'fine-print' => '0.10.0'];

    public const PACKAGES = ['fancy-cms' => 'particle-academy/fancy-cms', 'fine-print' => 'particle-academy/fine-print'];

    /** Advisory only: a new release/candidate prompts review, without changing API floors. */
    public static function floorReview(array $used): array
    {
        $versions = array_column($used, 'version', 'repo');
        $review = [];
        foreach (self::MINIMUM_VERSIONS as $repo => $floor) {
            $configured = (string) config('lab.chart_mail.'.($repo === 'fancy-cms' ? 'cms_version' : 'fine_print_version'));
            $selected = $versions[$repo] ?? null;
            $review[$repo] = ['minimum' => $floor, 'configured' => $configured, 'loaded' => $selected,
                'review_required' => version_compare(ltrim($configured, 'v'), $floor, '>')
                    || (is_string($selected) && version_compare(ltrim($selected, 'v'), $floor, '>'))];
        }

        return $review;
    }

    public static function overlay(): string
    {
        return base_path('lanes/chart-mail/host');
    }

    public static function load(): void
    {
        require_once self::overlay().'/Provenance.php';
    }

    public static function manifest(array $records, array $packages = []): array
    {
        $require = ['php' => '^8.4', 'laravel/framework' => (string) config('lab.chart_mail.laravel_version'),
            self::PACKAGES['fancy-cms'] => (string) config('lab.chart_mail.cms_version'),
            self::PACKAGES['fine-print'] => (string) config('lab.chart_mail.fine_print_version')];
        $repos = [];
        foreach ($records as $repo => $record) {
            $floor = self::MINIMUM_VERSIONS[$repo] ?? '0.0.0';
            $range = '>='.$floor.' <2.0';
            $package = $packages[$repo] ?? [];
            if (! isset(self::PACKAGES[$repo]) || ($record['name'] ?? null) !== self::PACKAGES[$repo]
                || ($package['name'] ?? null) !== $record['name'] || ! is_string($record['version'] ?? null)
                || preg_match('/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/D', $record['version']) !== 1
                || version_compare($record['version'], $floor, '<') || version_compare($record['version'], '2.0.0', '>=')) {
                throw new RuntimeException('Chart mail cannot resolve the selected package within its chart-image constraints.');
            }
            unset($package['source']);
            $package['version'] = $record['version'];
            $package['dist'] = ['type' => 'path', 'url' => $record['path'], 'reference' => $record['commit']];
            $package['transport-options'] = ['symlink' => false];
            $repos[] = ['type' => 'package', 'package' => $package];
            $require[$record['name']] = $range;
        }

        return ['name' => 'flabs/chart-mail-consumer', 'type' => 'project', 'require' => $require, 'repositories' => $repos,
            'autoload' => ['psr-4' => ['LabChartMail\\' => 'app/']], 'config' => ['allow-plugins' => false],
            'extra' => ['laravel' => ['dont-discover' => ['*']]], 'prefer-stable' => true];
    }

    public static function selected(): array
    {
        $names = [];
        foreach ([(string) config('lab.certify.candidates'), rtrim((string) config('lab.kit_site.root'), '/\\').'/candidates.json'] as $path) {
            if (! is_file($path)) {
                continue;
            }
            $entries = json_decode(ChartMailChecks::read($path, (int) config('lab.chart_mail.max_artifact_bytes')), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($entries)) {
                throw new RuntimeException('Chart-mail candidate registry is not an object.');
            }
            $names = [...$names, ...array_intersect(array_keys(self::PACKAGES), array_keys($entries))];
        }

        return AdvisorCandidates::selected(array_values(array_unique($names)));
    }

    public function ensure(?callable $say = null): array
    {
        self::load();
        $root = rtrim((string) config('lab.chart_mail.root'), '/\\');
        File::ensureDirectoryExists($root.'/hosts');
        $lock = fopen($root.'/host.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the chart-mail host builder.');
        }
        try {
            $selected = AdvisorCandidates::snapshot(self::selected(), $root.'/snapshots');
            $packages = [];
            foreach ($selected as $repo => $record) {
                $packages[$repo] = Provenance::json($record['path'].'/composer.json');
            }
            $manifest = self::manifest($selected, $packages);
            $overlay = ConnectorForwardPackages::overlayHash(self::overlay());
            $input = hash('sha256', json_encode([$selected, $manifest, $overlay], JSON_THROW_ON_ERROR));
            $dir = $root.'/hosts/'.$input;
            if (is_dir($dir)) {
                self::verify($dir);

                return ['dir' => $dir, 'key' => $input, 'built_now' => false];
            }
            $tmp = $dir.'.building';
            if (file_exists($tmp)) {
                throw new RuntimeException('An incomplete chart-mail build is preserved; inspect its build.log.');
            }
            File::ensureDirectoryExists($tmp);
            File::copyDirectory(self::overlay(), $tmp.'/app');
            File::put($tmp.'/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $say && $say('Build the private Laravel mail consumer, with Composer scripts and plugins disabled.');
            $process = new Process([(string) config('lab.kit_site.composer'), 'update', '--no-dev', '--prefer-dist', '--no-scripts', '--no-plugins',
                '--no-progress', '--no-interaction'], $tmp, KitProcessEnv::make($tmp.'/unused.sqlite'), null, (float) config('lab.kit_site.build_timeout'));
            try {
                $process->run();
            } finally {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
                File::put($tmp.'/build.log', $process->getOutput().$process->getErrorOutput());
            }
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed('chart-mail isolated dependencies', $tmp.'/build.log', substr($process->getErrorOutput(), -1500));
            }
            File::put($tmp.'/lab-candidates.json', json_encode($selected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $marker = ['candidates' => $selected, 'packages' => Provenance::packages($tmp, $selected), 'overlay' => $overlay,
                'manifest_sha256' => hash_file('sha256', $tmp.'/composer.json'), 'lock_sha256' => hash_file('sha256', $tmp.'/composer.lock')];
            File::put($tmp.'/.chart-mail-host.json', json_encode($marker, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            if (! rename($tmp, $dir)) {
                throw new RuntimeException('Cannot publish the isolated chart-mail host; build is preserved.');
            }
            self::verify($dir);

            return ['dir' => $dir, 'key' => $input, 'built_now' => true];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function verify(string $dir): array
    {
        self::load();
        $marker = Provenance::json($dir.'/.chart-mail-host.json');
        if (ConnectorForwardPackages::overlayHash($dir.'/app') !== ConnectorForwardPackages::overlayHash(self::overlay())
            || ($marker['overlay'] ?? null) !== ConnectorForwardPackages::overlayHash(self::overlay())) {
            throw new RuntimeException('Chart-mail consumer driver changed after its build.');
        }
        $current = self::selected();
        $saved = $marker['candidates'] ?? [];
        foreach ($saved as $repo => $record) {
            $comparison = $current[$repo] ?? null;
            // The private snapshot path differs from the selection; all identity and byte fields must agree.
            if ($comparison === null || array_diff_key($record, ['path' => true]) !== array_diff_key($comparison, ['path' => true])) {
                throw new RuntimeException('Chart-mail candidate selection changed while the host or run was active.');
            }
        }
        if (array_keys($current) !== array_keys($saved)) {
            throw new RuntimeException('Chart-mail candidate inventory changed.');
        }

        return Provenance::installed($dir);
    }
}
