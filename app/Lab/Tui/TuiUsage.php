<?php

declare(strict_types=1);

namespace App\Lab\Tui;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class TuiUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = TuiFixture::selected();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/tui-fixture.json') || ! is_file($directory.'/tui-result.json')) {
            throw new RuntimeException('TUI usage needs its original finite terminal and external MCP receipts.');
        }
        $fixture = json_decode(File::get($directory.'/tui-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(File::get($directory.'/tui-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($fixture['candidate'] ?? null) !== $candidate || ($summary['tui_fixture'] ?? null) !== $fixture
            || TuiFixture::modules($fixture['dir'], $candidate) !== ($fixture['modules'] ?? null)
            || ! is_file($fixture['dir'].'/app.mjs') || hash_file('sha256', $fixture['dir'].'/app.mjs') !== ($fixture['app_sha256'] ?? null)
            || TuiChecks::evaluate($result, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('Tui usage has no complete execution of the exact selected bytes.');
        }

        self::execution($directory, $fixture);

        return [['repo' => TuiPackages::REPO, 'name' => TuiPackages::NAME, 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }

    private static function execution(string $directory, array $fixture): void
    {
        $files = glob($directory.'/coverage/*.json') ?: [];
        if ($files === [] || count($files) > (int) config('lab.tui.max_coverage_files')) {
            throw new RuntimeException('The TUI app has no bounded native execution coverage.');
        }
        $prefix = str_replace('\\', '/', (string) realpath($fixture['dir'].'/node_modules/'.TuiPackages::NAME)).'/';
        $executed = [];
        $required = ['FancyTuiProvider', 'MultilineInput', 'Pillbox', 'StaticList', 'createTuiSurfaceRegistry'];
        foreach ($files as $file) {
            if (is_link($file) || filesize($file) > (int) config('lab.tui.max_coverage_bytes')) {
                throw new RuntimeException('The TUI coverage file exceeds its configured bound.');
            }
            $coverage = json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR);
            foreach ($coverage['result'] ?? [] as $script) {
                if (! str_starts_with((string) ($script['url'] ?? ''), 'file://')) {
                    continue;
                }
                $path = rawurldecode((string) parse_url($script['url'], PHP_URL_PATH));
                $path = preg_replace('#^/(?=[A-Za-z]:/)#', '', $path);
                if (! str_starts_with(strtolower($path), strtolower($prefix))) {
                    continue;
                }
                $relative = substr($path, strlen($prefix));
                if (! isset($fixture['modules'][$relative])) {
                    throw new RuntimeException('The TUI coverage names bytes outside the verified modules.');
                }
                foreach ($script['functions'] ?? [] as $function) {
                    if (($function['functionName'] ?? '') !== '') {
                        foreach ($function['ranges'] ?? [] as $range) {
                            if (($range['count'] ?? 0) > 0 && ($range['endOffset'] ?? 0) > ($range['startOffset'] ?? 0)) {
                                $executed[] = $function['functionName'];
                            }
                        }
                    }
                }
            }
        }
        if (array_diff($required, $executed) !== []) {
            throw new RuntimeException('Loading or probing the TUI without measured component and registry execution earns no credit.');
        }
    }
}
