<?php

declare(strict_types=1);

use App\Lab\Certify\SourceGit;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\Process as FacadeProcess;
use Symfony\Component\Process\Process;
use Tests\Support\CertifyWorkerProtocol;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;

uses(TestCase::class);

it('pins the application commit read to its explicit linked-worktree metadata', function () {
    $repository = new SourceGit(base_path());
    $command = $repository->command(['rev-parse', 'HEAD']);
    expect($command[0])->toBe('git')
        ->and(implode(' ', $command))->toContain('--git-dir=', '--work-tree=');
    $process = new Process($command, sys_get_temp_dir(), $repository->environment());
    $process->mustRun();
    expect(trim($process->getOutput()))->toMatch('/^[0-9a-f]{40}$/');
});

it('never exposes a mutating command through the source-read interface', function (string $operation) {
    $repository = new SourceGit(base_path());
    expect(fn () => $repository->command([$operation, 'origin/main']))
        ->toThrow(RuntimeException::class, 'read-only');
})->with(['reset', 'checkout', 'add', 'commit', 'push', 'fetch', '-c', '--git-dir=/elsewhere']);

it('observes the operation after explicit private metadata options', function () {
    expect(CertifyWorkerProtocol::gitOperation(['git', '--git-dir=/private/clone/.git', '--work-tree=/private/clone',
        '-c', 'user.name=fixture', 'commit', '-m', 'fixture']))->toBe('commit');
});

it('keeps the isolated candidate build environment when Git adds context isolation', function () {
    $seen = [];
    FacadeProcess::fake(function ($pending) use (&$seen) {
        $seen = $pending->environment;

        return FacadeProcess::result();
    });
    $candidate = new SidecarCandidates;
    (new ReflectionProperty($candidate, 'privateBuild'))->setValue($candidate, true);
    $path = storage_path('framework/testing/private-candidate-env');
    (new ReflectionMethod($candidate, 'run'))->invoke($candidate, ['git', 'status'], 'fixture', $path,
        ['GIT_CEILING_DIRECTORIES' => $path, 'GIT_DIR' => false]);
    expect($seen['DB_CONNECTION'] ?? null)->toBe('sqlite')
        ->and($seen['DB_DATABASE'] ?? null)->toBe($path.'/candidate-build.sqlite')
        ->and($seen['NPM_CONFIG_IGNORE_SCRIPTS'] ?? null)->toBe('true')
        ->and($seen['GIT_CEILING_DIRECTORIES'] ?? null)->toBe($path)
        ->and($seen['GIT_DIR'] ?? null)->toBeFalse();
});

it('refuses fixture initialization in the application checkout', function () {
    FacadeProcess::fake(fn ($pending) => ScopedGitFixture::bootstrap($pending));
    expect(fn () => FacadeProcess::path(base_path())->env([])->run([
        'git', '--git-dir='.base_path('.git'), '--work-tree='.base_path(), 'init',
    ]))->toThrow(RuntimeException::class, 'Only private testing metadata');
});
