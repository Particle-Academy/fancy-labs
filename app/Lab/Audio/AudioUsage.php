<?php

declare(strict_types=1);

namespace App\Lab\Audio;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class AudioUsage
{
    public static function collect(array $summary): array
    {
        if (($summary['structural']['outcome'] ?? null) !== 'pass') {
            return [];
        }
        $candidate = AudioFixture::selected();
        $directory = $summary['run_dir'] ?? null;
        if (! is_string($directory) || ! is_file($directory.'/audio-fixture.json') || ! is_file($directory.'/audio-result.json')) {
            throw new RuntimeException('Audio usage needs its original browser receipts.');
        }
        $fixture = json_decode(File::get($directory.'/audio-fixture.json'), true, flags: JSON_THROW_ON_ERROR);
        $result = json_decode(File::get($directory.'/audio-result.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($fixture['candidate'] ?? null) !== $candidate || ($summary['audio_fixture'] ?? null) !== $fixture
            || AudioFixture::modules($fixture['dir'], $candidate) !== ($fixture['modules'] ?? null)
            || ! is_file($fixture['dir'].'/page.mjs') || hash_file('sha256', $fixture['dir'].'/page.mjs') !== ($fixture['page_sha256'] ?? null)
            || AudioChecks::evaluate($result, (int) ($summary['driver_exit'] ?? -1))['failures'] !== []) {
            throw new RuntimeException('Audio usage has no complete execution of the exact selected bytes.');
        }
        $requested = [];
        foreach ($result['requests'] ?? [] as $request) {
            $relative = ltrim((string) ($request['path'] ?? ''), '/');
            if (isset($fixture['modules'][$relative])) {
                if (($request['sha256'] ?? null) !== $fixture['modules'][$relative]) {
                    throw new RuntimeException('The browser received different audio module bytes.');
                }
                $requested[$relative] = true;
            }
        }
        if (! isset($requested['dist/worklet.js'])) {
            throw new RuntimeException('The browser did not load the selected AudioWorklet.');
        }
        $file = $directory.'/audio-coverage.json';
        if (! is_file($file) || is_link($file) || filesize($file) > (int) config('lab.audio.max_coverage_bytes')) {
            throw new RuntimeException('Audio has no bounded original browser execution coverage.');
        }
        $coverage = json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR);
        $origin = $result['origin'] ?? '';
        if (! is_string($origin) || preg_match('#^http://127\.0\.0\.1:[0-9]+$#D', $origin) !== 1) {
            throw new RuntimeException('Audio coverage has no owned local origin.');
        }
        $executed = [];
        foreach ($coverage['result'] ?? [] as $script) {
            $url = (string) ($script['url'] ?? '');
            if (! str_starts_with($url, $origin.'/dist/')) {
                continue;
            }
            $relative = substr($url, strlen($origin) + 1);
            if (! isset($fixture['modules'][$relative], $requested[$relative])) {
                throw new RuntimeException('Audio execution names a module outside the verified response bytes.');
            }
            foreach ($script['functions'] ?? [] as $function) {
                foreach ($function['ranges'] ?? [] as $range) {
                    if (($range['count'] ?? 0) > 0 && ($range['endOffset'] ?? 0) > ($range['startOffset'] ?? 0)) {
                        $executed[] = $function['functionName'] ?? '';
                    }
                }
            }
        }
        if (array_diff(['analyseBuffer', 'AudioInput', 'start', 'stop', 'evaluate'], $executed) !== []) {
            throw new RuntimeException('Importing audio without measured own input, analysis and modulation execution earns no credit.');
        }

        return [['repo' => AudioPackages::REPO, 'name' => AudioPackages::NAME, 'ecosystem' => 'npm', 'version' => $candidate['version'], 'reference' => $candidate['commit']]];
    }
}
