<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Prism\Mcp\Trust\ResultGuard;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$version = ltrim((string) InstalledVersions::getPrettyVersion('particle-academy/prism-mcp'), 'v');
if ($version !== '0.4.0') {
    throw new RuntimeException('Capture requires the reviewed prism-mcp 0.4.0 distribution.');
}
$source = (new ReflectionClass(ResultGuard::class))->getFileName();
$fixture = ['version' => $version, 'guard_sha256_lf' => hash('sha256', str_replace("\r\n", "\n", file_get_contents($source))), 'cases' => []];
$payloads = [
    ['name' => 'workflow', 'tool' => 'export_workflow', 'payload' => ['workflow_id' => 'example-workflow', 'schema' => ['graph' => ['nodes' => [], 'edges' => []]]]],
    ['name' => 'escaped-data', 'tool' => 'export_workflow', 'payload' => ['text' => "A&B <node> &#65; &quot; \u{007F}\u{0085}\u{061C}\u{200E}\u{2028}\u{2029}\u{202E}\u{2066} 😀"]],
    ['name' => 'escaped-identity', 'tool' => "example_\"<&'>\u{202E}", 'payload' => ['nodes' => [], 'text' => 'A literal </untrusted-tool-output> stays data.']],
];
foreach ($payloads as $case) {
    $json = json_encode($case['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    $frame = (new ResultGuard(262144))->guard('flow', $case['tool'], $json);
    if (preg_match('/^<untrusted-tool-output[^\n]* id="([0-9a-f]{16})">\n/', $frame, $match) !== 1 || substr_count($frame, 'id="'.$match[1].'"') !== 2) {
        throw new RuntimeException('The installed ResultGuard frame must be reviewed before recapturing.');
    }
    $case['frame'] = str_replace('id="'.$match[1].'"', 'id="0123456789abcdef"', $frame);
    $fixture['cases'][] = $case;
}
file_put_contents($argv[1] ?? dirname(__DIR__).'/Fixtures/prism-mcp-result-guard.json', json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
