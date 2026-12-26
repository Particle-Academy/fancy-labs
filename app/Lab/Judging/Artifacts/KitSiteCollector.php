<?php

declare(strict_types=1);

namespace App\Lab\Judging\Artifacts;

use App\Lab\KitSite\HiddenIslands;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\KitSiteServer;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The zero-paid collector: the golden kit host serves the site, the existing
 * kit-site inspector runs unchanged (as a process, from its own job file), and
 * the judging sidecar measures the rest.
 *
 * It USES the KitSite classes and never changes them: the host, the server and
 * inspect.mjs are another agent's code. The inspector's job is rebuilt here in
 * its documented shape (KitSiteRunner::inspect), from the same KitBriefs
 * acceptance list.
 */
final class KitSiteCollector implements SiteCollector
{
    public function __construct(private readonly KitSiteHost $host = new KitSiteHost) {}

    public function collect(array $site, array $brief, string $dir, ?callable $say = null): array
    {
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);
        $serveDir = $dir.'/serve';
        $collection = ['served' => false, 'error' => null];
        $inspection = ['errors' => ['not inspected']];
        $measures = ['routes' => [], 'site' => [], 'validator' => null, 'errors' => ['not measured']];

        try {
            $host = $this->host->ensure($say);
        } catch (KitHostBuildFailed $e) {
            $collection['error'] = 'the kit host did not build: '.$e->getMessage();
            $this->write($dir, $inspection, $measures);

            return compact('collection', 'inspection', 'measures');
        }
        $hostDir = (string) $host['dir'];
        $held = $this->host->hold($hostDir);
        $server = new KitSiteServer($hostDir, $serveDir);
        try {
            $origin = $server->start(array_diff_key($site, ['media' => true]), $site['media'] ?? []);
            $collection['served'] = true;
            $say && $say('served at '.$origin);
            $inspection = $this->inspect($origin, $hostDir, $dir, $site, $brief, $server);
            $measures = $this->measure($origin, $dir, $site, $brief, $server);
        } catch (Throwable $e) {
            $collection['error'] ??= $e::class.': '.$e->getMessage();
        } finally {
            $server->stop();
            $this->host->release($held);
        }
        $this->write($dir, $inspection, $measures);

        return compact('collection', 'inspection', 'measures');
    }

    private function write(string $dir, array $inspection, array $measures): void
    {
        File::put($dir.'/inspection.json', json_encode($inspection, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        File::put($dir.'/measures.json', json_encode($measures, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    /** @return list<string> every route the site serves, briefed or not */
    public static function routes(array $site, array $brief): array
    {
        $routes = [...array_column($site['pages'] ?? [], 'route'), ...self::briefedRoutes($brief)];

        return array_values(array_unique($routes));
    }

    /** @return list<string> the pages the brief asks for, from its acceptance list */
    public static function briefedRoutes(array $brief): array
    {
        $routes = [];
        foreach (KitBriefs::acceptance($brief) as $a) {
            if (isset($a['page']) && in_array($a['type'], ['fact', 'island', 'form', 'chart', 'reaction', 'hostile'], true)) {
                $routes[] = $a['page'];
            }
            if ($a['type'] === 'form' && isset($a['success'])) {
                $routes[] = $a['success'];
            }
        }

        return array_values(array_unique($routes));
    }

    private function inspect(string $origin, string $hostDir, string $dir, array $site, array $brief, KitSiteServer $server): array
    {
        $acceptance = KitBriefs::acceptance($brief);
        $facts = [];
        foreach ($acceptance as $item) {
            if ($item['type'] === 'fact') {
                $facts[$item['page']][] = $item['text'];
            }
        }
        $job = [
            'origin' => $origin, 'hostDir' => $hostDir,
            'playwright' => (string) config('lab.kit_site.playwright'),
            'channel' => config('lab.kit_site.executable') ? null : (string) config('lab.kit_site.channel'),
            'executablePath' => config('lab.kit_site.executable') ?: null,
            'axe' => resource_path('kit-site/axe/axe.min.js'),
            'widths' => (array) config('lab.kit_site.widths'),
            'screenshots' => $dir.'/inspector-screenshots',
            'pages' => array_map(static fn (array $p): array => ['route' => $p['route'], 'facts' => $facts[$p['route']] ?? []], $site['pages']),
            'acceptance' => $acceptance,
            'hiddenIslands' => HiddenIslands::all(),
            'diagnostics' => (array) config('lab.kit_site.diagnostics'),
        ];

        return $this->node(base_path('lanes/node/kit-site/inspect.mjs'), $job, $dir, 'inspect', (int) config('lab.kit_site.inspect_timeout'), $server);
    }

    private function measure(string $origin, string $dir, array $site, array $brief, KitSiteServer $server): array
    {
        $job = [
            'origin' => $origin,
            'playwright' => (string) config('lab.kit_site.playwright'),
            'channel' => config('lab.kit_site.executable') ? null : (string) config('lab.kit_site.channel'),
            'executablePath' => config('lab.kit_site.executable') ?: null,
            'validatorDir' => base_path('lanes/node/judging'),
            'out' => $dir,
            'routes' => self::routes($site, $brief),
            'widths' => (array) config('judging.capture_widths'),
            'reflowWidths' => [320, 375],
            'vitalsRuns' => (int) config('judging.vitals_runs'),
            'vitalsWidth' => (int) config('judging.vitals_width'),
        ];

        return $this->node(base_path('lanes/node/judging/gates.mjs'), $job, $dir, 'gates', (int) config('judging.gates_timeout'), $server);
    }

    private function node(string $script, array $job, string $dir, string $name, int $timeout, KitSiteServer $server): array
    {
        File::put("{$dir}/{$name}-job.json", json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), $script, "{$dir}/{$name}-job.json", "{$dir}/{$name}-result.json"], base_path(), null, null, $timeout);
        $server->run($process);
        File::put("{$dir}/{$name}.log", $process->getOutput().$process->getErrorOutput());
        $result = is_file("{$dir}/{$name}-result.json") ? json_decode((string) file_get_contents("{$dir}/{$name}-result.json"), true) : null;
        if (! is_array($result)) {
            return ['errors' => ["{$name} wrote no result (exit {$process->getExitCode()}): ".substr($process->getErrorOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = "{$name} exited {$process->getExitCode()}";
        }

        return $result;
    }
}
