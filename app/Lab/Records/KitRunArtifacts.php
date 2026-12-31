<?php

declare(strict_types=1);

namespace App\Lab\Records;

use Illuminate\Support\Facades\DB;

/**
 * What a kit-site or kit-copilot lane wrote, for its run page. Read-only.
 *
 * The lane's report already carries the verdict, the acceptance items, the
 * failures and the coverage; the run directory carries everything else the CLI
 * prints or leaves behind -- the screenshots at every width, axe and contrast
 * per page, the copilot's step results and the logs. Before this the run room
 * drew a kit lane as "Professional review: not judged" and nothing else.
 */
final class KitRunArtifacts
{
    public static function dir(int $laneId): ArtifactDirectory
    {
        return new ArtifactDirectory(rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId, 'kit-run');
    }

    /** @return array<string,mixed>|null null when the lane is not a kit lane */
    public static function forLane(int $laneId): ?array
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $report = $lane?->report === null ? null : json_decode((string) $lane->report, true);
        if (! is_array($report) || ! in_array($report['kind'] ?? null, ['react-native', 'audio-consumer', 'tui-consumer', 'catalog-node', 'catalog-laravel', 'features-python', 'pdf-reader-python', 'chat-python', 'catalog-python', 'trading-core', 'flow-mcp-node', 'pwa-lifecycle', 'screens-template', 'devtools-panel', 'code-editor', 'heuristics-collector', 'chart-mail', 'hash-chain', 'kit-site', 'kit-copilot', 'sidecar-auth', 'passkeys', 'cowork', 'agent-chat', 'agent-flo', 'terminal-host', 'terminal-pty', 'cli', 'fun-lab', 'sign', 'template', 'pixel', 'graph', 'map', 'screens', 'http-guard', 'git-adapter', 'laravel-jobs', 'laravel-host', 'connector-forward', 'advisor', 'inertia-server', 'language-twins'], true)) {
            return null;
        }

        $dir = self::dir($laneId);
        $listing = $dir->listing();
        $base = "/lab/lanes/{$laneId}/artifacts/file?f=";

        $screenshots = [];
        foreach ($listing['files'] as $f) {
            if ($f['type'] === 'screenshot' && preg_match('#^screenshots/(.+)-(\d+)\.png$#', $f['path'], $m) === 1) {
                $screenshots[] = ['page' => $m[1], 'width' => (int) $m[2], 'url' => $base.rawurlencode($f['path'])];
            }
        }
        usort($screenshots, static fn (array $a, array $b): int => [$a['page'], $a['width']] <=> [$b['page'], $b['width']]);

        $pages = [];
        foreach ($dir->json('inspect-result.json')['pages'] ?? [] as $p) {
            $c = $p['checks'] ?? [];
            $pages[] = [
                'route' => (string) ($p['route'] ?? ''),
                'width' => (int) ($p['width'] ?? 0),
                'axe_serious' => self::rules($c['axe']['serious'] ?? []),
                'axe_other' => self::rules($c['axe']['other'] ?? []),
                'contrast' => self::rules($c['contrast']['violations'] ?? []),
                'keyboard' => $c['keyboard'] ?? null,
                'console_errors' => count($c['console']['errors'] ?? []) + count($c['console']['pageErrors'] ?? []),
                'ssr_status' => $c['ssr']['status'] ?? null,
                'render_status' => $c['render']['status'] ?? null,
                'overflow' => (bool) ($c['render']['overflow'] ?? false),
            ];
        }

        $copilot = $dir->json('copilot-result.json');
        $used = $lane->used === null ? null : json_decode((string) $lane->used, true);
        $usedError = is_array($used) && is_string($used['error'] ?? null) ? $used['error'] : null;

        return [
            'kind' => $report['kind'],
            'run_dir_exists' => $dir->exists(),
            'host' => $report['host'] ?? null,
            'timing' => $report['timing'] ?? null,
            'acceptance' => $report['acceptance'] ?? [],
            'failures' => $report['failures'] ?? [],
            'contrast_crosscheck' => $report['contrast_crosscheck'] ?? [],
            'coverage' => $report['coverage'] ?? null,
            'used' => is_array($used) && array_is_list($used) ? $used : null,
            'candidate_withheld' => array_filter(is_array($report['candidate_withheld'] ?? null) ? $report['candidate_withheld'] : [], 'is_string'),
            'candidate_provenance_error' => is_string($report['candidate_provenance_error'] ?? null) ? $report['candidate_provenance_error'] : $usedError,
            'images' => array_values(array_map(static fn (array $file): array => ['label' => basename($file['path'], '.png'), 'url' => $base.rawurlencode($file['path'])],
                array_filter($listing['files'], static fn (array $file): bool => $file['type'] === 'chart-image'))),
            'screenshots' => $screenshots,
            'pages' => $pages,
            'steps' => $copilot['steps'] ?? $report['steps'] ?? [],
            'files' => array_map(static fn (array $f): array => $f + ['url' => $base.rawurlencode($f['path'])], $listing['files']),
            'unclassified' => $listing['unclassified'],
            'scratch' => $listing['scratch'],
        ];
    }

    /**
     * An axe rule list, kept to what a person reads: id, impact, help, where.
     *
     * @param  array<mixed>  $rules
     * @return list<array{id:string, impact:?string, help:string, nodes:list<array{target:string, summary:string}>}>
     */
    private static function rules(array $rules): array
    {
        return array_values(array_map(static fn ($r): array => [
            'id' => (string) ($r['id'] ?? ''),
            'impact' => isset($r['impact']) ? (string) $r['impact'] : null,
            'help' => (string) ($r['help'] ?? ''),
            'nodes' => array_values(array_map(static fn ($n): array => [
                'target' => is_array($n['target'] ?? null) ? implode(' ', $n['target']) : (string) ($n['target'] ?? ''),
                'summary' => (string) ($n['summary'] ?? ''),
            ], array_slice((array) ($r['nodes'] ?? []), 0, 20))),
        ], array_filter($rules, 'is_array')));
    }
}
