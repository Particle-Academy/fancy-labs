<?php

declare(strict_types=1);

namespace App\Lab\NativeUi;

use RuntimeException;

final class NativeUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = NativeFixture::selected();
        $dir = $summary['run_dir'] ?? null;
        if (! is_string($dir)) {
            throw new RuntimeException('Native credit requires its original finite receipts.');
        }
        $original = NativeRunner::readJson($dir.'/native-result.json');
        $fixture = NativeRunner::readJson($dir.'/native-fixture.json');
        $path = $fixture['dir'] ?? '';
        if (($summary['native_fixture'] ?? null) !== $fixture || ($original['native_fixture'] ?? null) !== $fixture || ($fixture['candidate'] ?? null) !== $candidate
            || NativeFixture::modules($path, $candidate) !== ($fixture['modules'] ?? null)) {
            throw new RuntimeException('Native credit does not match the selected installed bytes.');
        }
        foreach ($fixture['host'] as $relative => $hash) {
            if (! is_file($path.'/'.$relative) || ! is_file(base_path('lanes/native-ui/host/'.$relative))
                || hash_file('sha256', $path.'/'.$relative) !== $hash || hash_file('sha256', base_path('lanes/native-ui/host/'.$relative)) !== $hash) {
                throw new RuntimeException('The native consumer harness changed after execution.');
            }
        }
        $exits = [];
        foreach (NativeChecks::PHASES as $phase) {
            $exits[$phase] = NativeRunner::readJson($path.'/'.$phase.'-exit.json')['exit'] ?? null;
        }
        $capture = ['device' => NativeRunner::readJson($dir.'/native-device.json'), 'jest' => NativeRunner::readJson($path.'/native-jest.json'),
            'loaded' => NativeFixture::loaded($path, $fixture['modules'])];
        if (($original['capture'] ?? null) !== $capture || ($original['exits'] ?? null) !== $exits || ($summary['capture'] ?? null) !== $capture
            || ($summary['exits'] ?? null) !== $exits || NativeChecks::evaluate($capture, $exits, $candidate['commit'])['failures'] !== []) {
            throw new RuntimeException('Native credit needs complete original command, behaviour and device evidence.');
        }
        foreach (['android', 'ios'] as $platform) {
            $bundle = NativeFixture::bundle($path, $platform, $fixture['modules']);
            if (($summary['bundles'][$platform] ?? null) !== $bundle || ($original['bundles'][$platform] ?? null) !== $bundle) {
                throw new RuntimeException('An Expo bundle changed after its execution.');
            }
        }

        return [['repo' => NativePackages::REPO, 'name' => NativePackages::NAME, 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }
}
