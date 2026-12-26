<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process as NativeProcess;
use Tests\Support\ScopedGitFixture;
use Tests\TestCase;
use Throwable;

/** Only remote transport is replaced; npm builds and packs the private source for real. */
final class ScreensCandidateBuildTest extends TestCase
{
    public static function lockfiles(): array
    {
        return [['package-lock.json'], [null]];
    }

    #[DataProvider('lockfiles')]
    public function test_screens_builds_privately_without_lifecycle_hooks_or_inherited_lab_credentials(?string $lockfile): void
    {
        $root = storage_path('framework/testing/screens-pack-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root.'/lab/node_modules');
        File::put($root.'/lab/node_modules/shared.txt', 'shared installation stays unchanged');
        File::put($root.'/lab/package.json', '{"private":true}');
        File::put($root.'/lab/package-lock.json', '{"lockfileVersion":3,"packages":{}}');
        config(['lab.screens.root' => $root.'/screens', 'lab.certify.candidates' => $root.'/registry.json']);
        $previous = getenv('LAB364_BUILD_CANARY');
        putenv('LAB364_BUILD_CANARY=owned-test-canary');
        $commands = [];
        $commit = str_repeat('a', 40);
        $hook = 'node hook.cjs';
        $manifest = json_encode(['name' => '@particle-academy/fancy-screens', 'version' => '0.0.0-fixture',
            'files' => ['dist'], 'scripts' => ['build' => 'node build.cjs', 'preinstall' => $hook, 'install' => $hook,
                'postinstall' => $hook, 'prepare' => $hook, 'prebuild' => $hook, 'postbuild' => $hook, 'prepack' => $hook, 'postpack' => $hook]], JSON_THROW_ON_ERROR);
        Process::fake(function (PendingProcess $pending) use (&$commands, $root, $manifest, $commit, $lockfile) {
            $command = array_values((array) $pending->command);
            $commands[] = $command;
            if (($metadata = ScopedGitFixture::bootstrap($pending)) !== null) {
                return $metadata;
            }
            if (strtolower(pathinfo((string) ($command[0] ?? ''), PATHINFO_FILENAME)) === 'git') {
                if (in_array('fetch', $command, true)) {
                    return Process::result('');
                }
                if (in_array('checkout', $command, true)) {
                    $dir = (string) $pending->path;
                    File::put($dir.'/package.json', $manifest);
                    File::put($dir.'/hook.cjs', 'require("node:fs").writeFileSync('.json_encode($root.'/forbidden-hook').',"ran");throw new Error("lifecycle hook executed");');
                    File::put($dir.'/build.cjs', 'if(process.env.LAB364_BUILD_CANARY!==undefined||process.env.DB_CONNECTION!=="sqlite"){throw new Error("candidate environment was not isolated");}'
                        .'const fs=require("node:fs");fs.mkdirSync("dist",{recursive:true});fs.writeFileSync("dist/index.js","export const built = true;");');
                    if ($lockfile !== null) {
                        $package = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
                        File::put($dir.'/'.$lockfile, json_encode(['name' => $package['name'], 'version' => $package['version'],
                            'lockfileVersion' => 3, 'packages' => ['' => ['name' => $package['name'], 'version' => $package['version']]]], JSON_THROW_ON_ERROR));
                    }

                    return Process::result('');
                }
                if (in_array('rev-parse', $command, true)) {
                    return Process::result($commit);
                }
                throw new RuntimeException('Unexpected Git operation; remote transport is forbidden.');
            }
            $process = new NativeProcess($command, (string) $pending->path,
                [...$pending->environment, 'NPM_CONFIG_OFFLINE' => 'true'], null, 60);
            $process->run();

            return Process::result($process->getOutput(), $process->getErrorOutput(), $process->getExitCode());
        });
        try {
            $installer = new CandidateInstaller($root.'/lab');
            $failure = null;
            try {
                $installer->install('fancy-screens', $commit);
            } catch (Throwable $error) {
                $failure = $error->getMessage();
            }
            self::assertNull($failure, 'The private script-free build must succeed: '.($failure ?? ''));
            self::assertFileDoesNotExist($root.'/forbidden-hook');
            self::assertSame('shared installation stays unchanged', File::get($root.'/lab/node_modules/shared.txt'));
            $entry = $installer->state()['fancy-screens'];
            self::assertSame($commit, $entry['commit']);
            $archive = new \PharData($entry['tarball']);
            self::assertSame($manifest, $archive['package/package.json']->getContent());
            self::assertSame('export const built = true;', $archive['package/dist/index.js']->getContent());
            foreach ([$lockfile === null ? 'install' : 'ci', 'build', 'pack'] as $operation) {
                $matching = array_values(array_filter($commands, static fn (array $command): bool => in_array($operation, $command, true)));
                self::assertCount(1, $matching, $operation);
                self::assertContains('--ignore-scripts', $matching[0], $operation);
            }
        } finally {
            putenv($previous === false ? 'LAB364_BUILD_CANARY' : 'LAB364_BUILD_CANARY='.$previous);
            File::deleteDirectory($root);
        }
    }
}
