<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Terminal\TerminalFixture;
use Illuminate\Support\Facades\File;
use PharData;

/** Replace external npm only; pack files and both installed lock records are real. */
final class TerminalFixtureInstaller extends TerminalFixture
{
    protected function install(string $directory, array $selected, callable $say): void
    {
        $locks = ['packages' => []];
        foreach ($selected as $entry) {
            $archive = new PharData($entry['tarball']);
            foreach ($entry['files'] as $file => $digest) {
                $path = $directory.'/node_modules/'.$entry['name'].'/'.$file;
                File::ensureDirectoryExists(dirname($path));
                File::put($path, $archive['package/'.$file]->getContent());
            }
            $locks['packages']['node_modules/'.$entry['name']] = ['version' => $entry['version'], 'integrity' => $entry['integrity']];
        }
        File::put($directory.'/package-lock.json', json_encode($locks));
        File::put($directory.'/node_modules/.package-lock.json', json_encode($locks));
    }
}
