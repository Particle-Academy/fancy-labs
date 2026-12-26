<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Advisor\AdvisorHost;
use App\Lab\Certify\CertificateGit;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\StarterArchive;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\ProviderKeys;
use Tests\TestCase;

final class AdvisorSourceGitTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/advisor-source-git-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        ProviderKeys::blankEnvironment();
        if (! $this->status()->isFailure() && ! $this->status()->isError()) {
            (new SafePaths(dirname($this->root)))->delete($this->root);
        }
        parent::tearDown();
    }

    public function test_the_current_committed_showcase_head_ignores_an_inherited_decoy_git_context(): void
    {
        [$source, $head] = $this->repository('source', 'source committed bytes');
        [$decoy] = $this->repository('decoy', 'decoy committed bytes');
        File::put($decoy.'/app.txt', 'unowned decoy bytes');
        $before = $this->sentinel($decoy);
        $host = $this->cachedHost($source, $head);
        $result = null;
        $failure = null;
        $this->environment([
            'GIT_DIR' => $decoy.'/.git', 'GIT_WORK_TREE' => $decoy, 'GIT_INDEX_FILE' => $decoy.'/.git/index',
        ], function () use ($source, &$result, &$failure): void {
            try {
                $result = (new AdvisorHost($source, $this->root.'/hosts'))->ensure();
            } catch (\Throwable $error) {
                $failure = $error;
            }
        });
        $this->assertSame($before, $this->sentinel($decoy));
        $this->assertNull($failure, $failure?->getMessage() ?? '');
        $this->assertSame($host, $result);
    }

    public function test_missing_nested_metadata_refuses_before_reusing_an_ancestor_head_cache(): void
    {
        [$parent, $head] = $this->repository('parent', 'parent committed bytes');
        [$source] = $this->repository('parent/showcase', 'nested committed bytes');
        File::put($parent.'/app.txt', 'unowned parent bytes');
        $before = $this->sentinel($parent);
        $this->cachedHost($source, $head);
        $metadata = realpath($source.'/.git');
        $this->assertNotFalse($metadata);
        $this->assertStringStartsWith(str_replace('\\', '/', realpath($this->root)).'/', str_replace('\\', '/', $metadata));
        File::deleteDirectory($source.'/.git');
        $failure = null;
        try {
            (new AdvisorHost($source, $this->root.'/hosts'))->ensure();
        } catch (\Throwable $error) {
            $failure = $error;
        }
        $this->assertSame($before, $this->sentinel($parent));
        $this->assertInstanceOf(RuntimeException::class, $failure, 'An ancestor cache must never hide missing source metadata.');
        $this->assertStringContainsString('metadata', $failure->getMessage());
    }

    public function test_the_real_archive_command_pins_source_metadata_and_archives_only_committed_bytes(): void
    {
        [$source, $head] = $this->repository('source', 'committed source bytes');
        File::put($source.'/app.txt', 'dirty bytes must not be archived');
        File::put($source.'/.env', 'synthetic environment must not be archived');
        File::ensureDirectoryExists($source.'/vendor');
        File::put($source.'/vendor/private.txt', 'synthetic dependency must not be archived');
        $destination = $this->root.'/archive';
        File::ensureDirectoryExists($destination);
        $commands = AdvisorHost::buildCommands($source, $head, $destination);
        $normal = str_replace('\\', '/', (string) realpath($source));
        $this->assertContains('--git-dir='.$normal.'/.git', $commands['archive']);
        $this->assertContains('--work-tree='.$normal, $commands['archive']);
        $this->assertNotContains('-C', $commands['archive']);
        $this->assertContains('--no-scripts', $commands['install']);
        $this->assertContains('--no-plugins', $commands['install']);
        $this->runCommand($commands['archive'], $destination, StarterArchive::environment($source) + AdvisorHost::environment($destination, false));
        $listing = $this->runCommand(['tar', '-tf', 'source.tar'], $destination);
        $this->assertStringContainsString('app.txt', $listing);
        $this->assertStringNotContainsString('.env', $listing);
        $this->assertStringNotContainsString('vendor/', $listing);
        $this->runCommand(['tar', '-xf', 'source.tar'], $destination);
        $this->assertSame('committed source bytes', File::get($destination.'/app.txt'));
        $this->assertSame('dirty bytes must not be archived', File::get($source.'/app.txt'));
    }

    public function test_the_head_read_child_receives_only_the_scrubbed_offline_environment(): void
    {
        [$source, $head] = $this->repository('source', 'committed source');
        $host = $this->cachedHost($source, $head);
        [$bin, $log] = $this->probeGit($head);
        $this->probeEnvironment($bin, function () use ($source, $host): void {
            $this->syntheticParent();
            $this->assertSame($host, (new AdvisorHost($source, $this->root.'/hosts'))->ensure());
        });
        $rows = $this->probeRows($log);
        $this->assertCount(1, $rows);
        $this->assertSame('rev-parse', $rows[0]['operation']);
        $this->assertFalse($rows[0]['provider_present']);
        $this->assertSame('sqlite', $rows[0]['database']);
        $this->assertSame('', $rows[0]['password']);
        $this->assertSame(str_replace('\\', '/', dirname(realpath($source))), str_replace('\\', '/', $rows[0]['ceiling']));
    }

    public function test_the_internal_starter_tree_read_receives_the_callers_scrubbed_environment(): void
    {
        [$source, $head] = $this->repository('source', 'committed source');
        [$bin, $log] = $this->probeGit($head);
        $this->probeEnvironment($bin, function () use ($source, $head): void {
            $this->syntheticParent();
            StarterArchive::command($source, $head, $this->root.'/source.tar', AdvisorHost::environment($this->root, false));
        });
        $rows = $this->probeRows($log);
        $this->assertCount(1, $rows);
        $this->assertSame('ls-tree', $rows[0]['operation']);
        $this->assertFalse($rows[0]['provider_present']);
        $this->assertSame('sqlite', $rows[0]['database']);
        $this->assertSame('', $rows[0]['password']);
        $this->assertSame(str_replace('\\', '/', dirname(realpath($source))), str_replace('\\', '/', $rows[0]['ceiling']));
    }

    private function repository(string $relative, string $bytes): array
    {
        $path = $this->root.'/'.$relative;
        File::ensureDirectoryExists($path);
        $this->git($path, ['init', '-q', '-b', 'main']);
        File::put($path.'/app.txt', $bytes);
        $this->git($path, ['add', '--', 'app.txt']);
        $this->git($path, ['-c', 'user.name=fixture', '-c', 'user.email=fixture@example.test', 'commit', '-q', '-m', 'source fixture']);

        return [$path, trim($this->git($path, ['rev-parse', 'HEAD']))];
    }

    private function git(string $path, array $arguments): string
    {
        return $this->runCommand(['git', '--git-dir='.$path.'/.git', '--work-tree='.$path, ...$arguments], $path, CertificateGit::environmentFor($path));
    }

    private function sentinel(string $path): array
    {
        return ['head' => trim($this->git($path, ['rev-parse', 'HEAD'])), 'dirty' => hash_file('sha256', $path.'/app.txt'),
            'status' => $this->git($path, ['status', '--porcelain=v1'])];
    }

    private function cachedHost(string $source, string $head): array
    {
        $key = substr(hash('sha256', $head.'|advisor-http-v1'), 0, 20);
        $dir = $this->root.'/hosts/hosts/'.$key;
        File::ensureDirectoryExists($dir.'/vendor');
        File::put($dir.'/vendor/autoload.php', '<?php');
        $info = ['dir' => $dir, 'commit' => $head, 'key' => $key];
        File::put($dir.'/.advisor-host.json', json_encode($info, JSON_THROW_ON_ERROR));

        return $info;
    }

    private function environment(array $values, callable $run): void
    {
        $before = [];
        foreach ($values as $name => $value) {
            $before[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        try {
            $run();
        } finally {
            foreach ($before as $name => [$value,$env,$server]) {
                putenv($value === false ? $name : $name.'='.$value);
                if ($env === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $env;
                }
                if ($server === null) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $server;
                }
            }
            ProviderKeys::blankEnvironment();
            putenv('DB_PASSWORD=');
            $_ENV['DB_PASSWORD'] = $_SERVER['DB_PASSWORD'] = '';
        }
    }

    private function syntheticParent(): void
    {
        putenv('ANTHROPIC_API_KEY=fixture-advisor-source-git-provider');
        $_ENV['ANTHROPIC_API_KEY'] = $_SERVER['ANTHROPIC_API_KEY'] = 'fixture-advisor-source-git-provider';
        putenv('DB_PASSWORD=fixture-advisor-source-git-password');
        $_ENV['DB_PASSWORD'] = $_SERVER['DB_PASSWORD'] = 'fixture-advisor-source-git-password';
    }

    private function probeEnvironment(string $bin, callable $run): void
    {
        // Symfony caches the first Windows executable lookup. The real fixture
        // Git already ran above; discard only that lookup while the shim owns
        // PATH, then restore the cache and environment before another test runs.
        $property = new \ReflectionProperty(Process::class, 'executables');
        $cached = $property->getValue();
        $temporary = $cached;
        unset($temporary['git']);
        $property->setValue(null, $temporary);
        try {
            $this->environment(['PATH' => DIRECTORY_SEPARATOR === '\\' ? $bin : $bin.PATH_SEPARATOR.getenv('PATH'),
                'PATHEXT' => '.CMD;.EXE;.BAT;.COM'], $run);
        } finally {
            $property->setValue(null, $cached);
        }
    }

    private function probeGit(string $head): array
    {
        $bin = $this->root.'/probe-bin';
        $log = $this->root.'/git-probe.jsonl';
        File::ensureDirectoryExists($bin);
        $body = <<<'PHP'
<?php
$operation = in_array('rev-parse',$argv,true) ? 'rev-parse' : (in_array('ls-tree',$argv,true) ? 'ls-tree' : 'unexpected');
$entry = ['operation'=>$operation,'provider_present'=>(string)getenv('ANTHROPIC_API_KEY')!=='',
    'database'=>(string)getenv('DB_CONNECTION'),'password'=>(string)getenv('DB_PASSWORD'),
    'ceiling'=>(string)getenv('GIT_CEILING_DIRECTORIES')];
file_put_contents(@LOG@,json_encode($entry)."\n",FILE_APPEND);
if($operation==='rev-parse') echo @HEAD@."\n";
elseif($operation!=='ls-tree') exit(91);
PHP;
        $body = str_replace(['@LOG@', '@HEAD@'], [var_export($log, true), var_export($head, true)], $body);
        File::put($bin.'/probe.php', $body);
        File::put($bin.'/git.cmd', '@echo off'."\r\n".'"'.PHP_BINARY.'" "'.$bin.'/probe.php" %*'."\r\n");
        File::put($bin.'/git', "#!/usr/bin/env php\n".$body);
        if (DIRECTORY_SEPARATOR !== '\\') {
            chmod($bin.'/git', 0755);
        }

        return [$bin, $log];
    }

    private function probeRows(string $log): array
    {
        $this->assertFileExists($log, 'The actual Git child must reach the owned observation shim.');

        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", File::get($log)))));
    }

    private function runCommand(array $command, string $cwd, array $environment = []): string
    {
        $process = new Process($command, $cwd, $environment, timeout: 20);
        $process->mustRun();

        return $process->getOutput();
    }
}
