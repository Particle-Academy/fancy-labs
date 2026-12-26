<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;

/** A real RECORD/source pair; no collector or package behavior is mocked here. */
final class PythonBehaviourFixture
{
    public static function report(string $root, string $name = 'fancy-holy-sheet', ?string $commit = null, string $repo = 'holy-sheet-py'): array
    {
        File::ensureDirectoryExists($root.'/package');
        $metadata = $root.'/'.str_replace('-', '_', $name).'-1.2.3.dist-info';
        File::ensureDirectoryExists($metadata);
        File::put($root.'/package/reader.py', "def exercise():\n    return 42\n");
        File::put($metadata.'/METADATA', "Metadata-Version: 2.1\nName: {$name}\nVersion: 1.2.3\n");
        $url = $commit === null ? null : 'https://github.com/Particle-Academy/'.$repo;
        if ($commit !== null) {
            File::put($metadata.'/direct_url.json', json_encode(['url' => $url, 'vcs_info' => ['vcs' => 'git', 'commit_id' => $commit]], JSON_THROW_ON_ERROR));
        }
        $source = realpath($root.'/package/reader.py');
        File::put($metadata.'/RECORD', 'package/reader.py,sha256='.rtrim(strtr(base64_encode(hash_file('sha256', $source, true)), '+/', '-_'), '=').','.filesize($source)."\n");
        $row = ['name' => $name, 'version' => '1.2.3', 'url' => $url, 'commit' => $commit, 'metadata_dir' => realpath($metadata),
            'files' => [$source], 'source_hashes' => [$source => hash_file('sha256', $source)]];

        return ['schema' => 'flabs.python-behaviour.v1', 'environment' => realpath($root),
            'measurement' => ['scope' => 'judged-requests', 'complete' => true, 'requests' => 1, 'active' => 0, 'errors' => []],
            'installed' => [array_diff_key($row, array_flip(['files', 'source_hashes']))], 'distributions' => [$row],
            'behaviour' => ['distributions' => [[...$row, 'calls' => 1]]]];
    }
}
