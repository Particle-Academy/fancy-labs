<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Certify\FixtureCandidateHistory;
use Illuminate\Support\Facades\File;

final class TerminalTestProject
{
    public static function make(string $root): array
    {
        File::ensureDirectoryExists($root.'/candidates');
        config(['lab.terminal.root' => $root, 'lab.certify.candidates' => $root.'/registry.json', 'lab.kit_site.root' => $root.'/kit']);
        $path = $root.'/candidates/candidate.tgz';
        $pack = NpmPackFixture::make($path, '@particle-academy/fancy-pty', '0.5.1',
            ['dist/index.cjs' => 'exports.open = function open() { return "real"; };'], ['main' => 'dist/index.cjs']);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $pack['name'],
            'commit' => str_repeat('b', 40), 'version' => '0.5.1', 'integrity' => $pack['integrity'], 'tarball' => $path];
        $entry['artifact'] = (new FixtureCandidateHistory($root))->snapshot($entry);
        File::put($root.'/registry.json', json_encode(['fancy-pty' => $entry]));

        return (new TerminalFixtureInstaller)->ensure('pty');
    }
}
