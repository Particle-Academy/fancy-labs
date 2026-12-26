<?php

declare(strict_types=1);

namespace App\Lab\FlowMcp;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class FlowMcpUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = FlowMcpFixture::selected();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/flow-mcp-fixture.json') || ! is_file($directory.'/flow-mcp-result.json')) {
            throw new RuntimeException('Flow MCP usage needs its original finite stdio receipts.');
        }
        $fixture = json_decode(File::get($directory.'/flow-mcp-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(File::get($directory.'/flow-mcp-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($fixture['candidate'] ?? null) !== $candidate || ($summary['flow_mcp_fixture'] ?? null) !== $fixture
            || FlowMcpFixture::modules($fixture['dir'], $candidate) !== ($fixture['modules'] ?? null)
            || FlowMcpChecks::evaluate($result, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('FlowMcp usage has no complete execution of the exact selected bytes.');
        }

        self::execution($directory, $fixture);

        return [['repo' => FlowMcpPackages::REPO, 'name' => FlowMcpPackages::NAME, 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }

    private static function execution(string $directory, array $fixture): void
    {
        $files = glob($directory.'/coverage/*.json') ?: [];
        if ($files === [] || count($files) > (int) config('lab.flow_mcp.max_coverage_files')) {
            throw new RuntimeException('The MCP server has no bounded native execution coverage.');
        }
        $prefix = str_replace('\\', '/', (string) realpath($fixture['dir'].'/node_modules/'.FlowMcpPackages::NAME)).'/';
        $executed = false;
        foreach ($files as $file) {
            if (is_link($file) || filesize($file) > (int) config('lab.flow_mcp.max_coverage_bytes')) {
                throw new RuntimeException('The MCP coverage file exceeds its configured bound.');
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
                    throw new RuntimeException('The MCP coverage names bytes outside the verified modules.');
                }
                foreach ($script['functions'] ?? [] as $function) {
                    if (($function['functionName'] ?? '') !== '') {
                        foreach ($function['ranges'] ?? [] as $range) {
                            $executed = $executed || (($range['count'] ?? 0) > 0 && ($range['endOffset'] ?? 0) > ($range['startOffset'] ?? 0));
                        }
                    }
                }
            }
        }
        if (! $executed) {
            throw new RuntimeException('Loading or probing the MCP package without executing its own functions earns no credit.');
        }
    }
}
