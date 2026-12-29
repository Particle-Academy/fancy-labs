<?php

declare(strict_types=1);

namespace App\Lab\CodeEditor;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class CodeEditorUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = CodeEditorFixture::selected();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/code-editor-fixture.json') || ! is_file($directory.'/code-editor-result.json')) {
            throw new RuntimeException('CodeEditor usage needs its original finite browser receipts.');
        }
        $fixture = json_decode(File::get($directory.'/code-editor-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(File::get($directory.'/code-editor-result.json'), true, flags: JSON_THROW_ON_ERROR);
        $read = static function (string $name) use ($directory): array {
            $file = $directory.'/'.$name;
            $data = is_file($file) ? json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR) : null;
            if (! is_array($data)) {
                throw new RuntimeException('Editor execution is missing its original job/exit receipt.');
            }

            return $data;
        };
        $job = $read('code-editor-job.json');
        $exit = $read('code-editor-exit.json');
        if (($exit['exit'] ?? null) !== 0 || ! is_int($exit['pid'] ?? null) || $exit['pid'] < 1
            || ($job['fixture'] ?? null) !== $fixture || preg_match('/^[0-9a-f]{48}$/D', (string) ($job['nonce'] ?? '')) !== 1
            || ($result['nonce'] ?? null) !== $job['nonce'] || ($result['candidate'] ?? null) !== $candidate
            || ($job['driver_sha256'] ?? null) !== hash_file('sha256', base_path('lanes/code-editor/driver.mjs'))
            || ($result['driver_sha256'] ?? null) !== $job['driver_sha256']) {
            throw new RuntimeException('Editor observations came from another job, driver or incomplete process.');
        }
        if (($fixture['candidate'] ?? null) !== $candidate || ($summary['code_editor_fixture'] ?? null) !== $fixture
            || CodeEditorFixture::modules($fixture['dir'], $candidate) !== ($fixture['modules'] ?? null)
            || CodeEditorFixture::bundles($fixture['dir']) !== ($fixture['bundles'] ?? null)
            || CodeEditorFixture::loadedModules($fixture['dir'], $fixture['modules']) === []
            || CodeEditorChecks::evaluate($result, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('CodeEditor usage has no complete execution of the exact selected bytes.');
        }

        return [['repo' => CodeEditorFixture::REPO, 'name' => CodeEditorFixture::NAME, 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }
}
