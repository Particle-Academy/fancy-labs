<?php

declare(strict_types=1);

use App\Lab\KitSite\KitSiteHost;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class);

/*
| A Composer package of the kit (fancy-cms) as a site-project candidate: kept as
| a source tree, required by the host through a path repository. Until
| 2026-11-12 only npm and starter candidates reached the host, so a PHP
| release candidate could not be lab-run inside a kit site at all.
*/

beforeEach(function () {
    $this->root = storage_path('framework/testing/composer-candidate-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($this->root.'/candidates/composer/fancy-cms-a987bfee697b');
    config(['lab.kit_site.root' => $this->root]);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

function composerCandidateHost(string $root): KitSiteHost
{
    $host = new KitSiteHost;
    $host->saveCandidates([
        'fancy-cms' => ['name' => 'particle-academy/fancy-cms', 'kind' => 'composer', 'commit' => 'a987bfee697b2eccee2ccadb08fb002b9dcc0972',
            'path' => $root.'/candidates/composer/fancy-cms-a987bfee697b', 'version' => '0.8.1', 'source' => 'local:repos/fancy-cms'],
        'react-fancy' => ['name' => '@particle-academy/react-fancy', 'commit' => 'dddddddddddddddddddddddddddddddddddddddd', 'tarball' => $root.'/candidates/react-fancy.tgz',
            'integrity' => 'sha512-eA==', 'version' => '6.21.0', 'lockfile' => false, 'source' => 'github'],
    ]);

    return $host;
}

test('a composer candidate is required through a path repository, never installed as a tarball', function () {
    $host = composerCandidateHost($this->root);
    $path = str_replace('\\', '/', $this->root.'/candidates/composer/fancy-cms-a987bfee697b');

    expect(array_keys($host->candidateInstalls('npm')))->toBe(['react-fancy'])
        ->and($host->composerInstalls('composer'))->toBe(['fancy-cms' => [
            ['composer', 'config', 'repositories.lab-fancy-cms', json_encode(['type' => 'path', 'url' => $path,
                'options' => ['symlink' => false, 'versions' => ['particle-academy/fancy-cms' => 'dev-lab-candidate']]], JSON_UNESCAPED_SLASHES)],
            ['composer', 'require', '--no-interaction', '--no-progress', 'particle-academy/fancy-cms:dev-lab-candidate'],
        ]]);
});

test('a composer candidate changes the host key, so the next lane builds with it', function () {
    $host = new KitSiteHost;
    $host->saveCandidates([]);
    $before = (string) json_encode($host->candidates());
    composerCandidateHost($this->root);

    expect((string) json_encode($host->candidates()))->not->toBe($before);
});

test('a composer candidate whose source tree is gone fails with a fix', function () {
    $host = composerCandidateHost($this->root);
    File::deleteDirectory($this->root.'/candidates/composer/fancy-cms-a987bfee697b');

    $host->composerInstalls('composer');
})->throws(RuntimeException::class, 'lab:install-candidate fancy-cms --restore --into=site-project');

test('--list shows a composer candidate by its path, and unknown restore history preserves its tree', function () {
    composerCandidateHost($this->root);

    $this->artisan('lab:install-candidate', ['package' => 'fancy-cms', '--list' => true, '--into' => 'site-project'])
        ->expectsOutputToContain('(composer path:')
        ->assertSuccessful();
    $this->artisan('lab:install-candidate', ['package' => 'fancy-cms', '--restore' => true, '--into' => 'site-project'])->assertFailed();

    expect(is_dir($this->root.'/candidates/composer/fancy-cms-a987bfee697b'))->toBeTrue()
        ->and(array_keys((new KitSiteHost)->candidates()))->toBe(['fancy-cms', 'react-fancy']);
});
