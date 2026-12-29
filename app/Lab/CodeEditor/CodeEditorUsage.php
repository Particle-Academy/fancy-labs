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
