<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentChat\AgentChatFixture;
use App\Lab\AgentChat\AgentChatRunner;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\SharedNpmCandidates;
use App\Lab\LaravelJobs\JobBoardPeerRuntime;
use App\Lab\Sidecar\SidecarCandidates;
use App\Lab\Template\BuilderFixture;
use App\Lab\Template\TemplateBuilderRunner;
use Illuminate\Support\Facades\File;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class SharedNpmCandidateTest extends TestCase
{
    private string $root;

    private string $boardBase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/shared-npm-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab.certify.candidates' => $this->root.'/candidates.json', 'lab.kit_site.root' => $this->root.'/site',
            'lab.shared_npm.root' => $this->root.'/cores', 'lab.laravel_jobs.root' => $this->root.'/jobs']);
        $this->state([]);
        $this->assertStringStartsWith(base_path('app'), (new \ReflectionClass(AgentChatFixture::class))->getFileName());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function cores(): array
    {
        return array_map(static fn (string $name): array => [$name], ['fancy-file-commons', 'fancy-doc-commons', 'fancy-auto-common']);
    }

    #[DataProvider('cores')]
    public function test_a_transitive_core_has_a_retained_fixture_route(string $repo): void
    {
        $this->assertSame($this->root.'/cores/candidates', (new SidecarCandidates)->root($repo));
    }

    public function test_the_agent_chat_cache_binds_the_selected_shared_core(): void
    {
        $fixture = new AgentChatFixture($this->root.'/chat');
        $released = $fixture->key();
        $this->state(['fancy-file-commons' => $this->core('a')]);
        $first = $fixture->key();
        $this->assertNotSame($released, $first);
        $this->state(['fancy-file-commons' => $this->core('b')]);
        $this->assertNotSame($first, $fixture->key());
        $this->state([]);
        $this->assertSame($released, $fixture->key());
    }

    public function test_the_template_builder_cache_binds_the_selected_shared_core(): void
    {
        $fixture = new BuilderFixture($this->root.'/template');
        $released = $fixture->key();
        $this->state(['fancy-file-commons' => $this->core('a')]);
        $this->assertNotSame($released, $fixture->key());
    }

    public function test_job_board_executes_the_selected_transitive_core_without_changing_its_source(): void
    {
        $entry = $this->board();
        $history = new FixtureCandidateHistory($this->root.'/jobs/candidates');
        $before = $history->snapshot($entry);
        $this->state(['job-board' => $entry]);
        $this->assertSame('released', $this->probe());
        $this->state(['job-board' => $entry, 'fancy-file-commons' => $this->core('a')]);
        $this->assertSame('candidate-a', $this->probe());
        $this->assertSame($before, $history->snapshot($entry));
        $this->state(['job-board' => $entry]);
        $this->assertSame('released', $this->probe());
    }

    public static function browserFixtures(): array
    {
        return [['agent-chat', 'AC_APP_ROOT'], ['template-builder', 'TB_APP_ROOT']];
    }

    #[DataProvider('browserFixtures')]
    public function test_browser_resolution_binds_transitive_imports_to_the_selected_core(string $lane, string $variable): void
    {
        $fixture = $this->root.'/config-'.$lane;
        File::ensureDirectoryExists($fixture.'/app');
        $name = '@particle-academy/fancy-auto-common';
        $root = $fixture.'/node_modules/'.$name;
        $consumer = $fixture.'/node_modules/fixture-nested-consumer';
        foreach ([$root => 'selected', $consumer.'/node_modules/'.$name => 'released'] as $dir => $label) {
            File::ensureDirectoryExists($dir);
            File::put($dir.'/package.json', json_encode(['name' => $name, 'type' => 'module', 'main' => './root.js',
                'exports' => ['.' => './root.js', './react' => './react-entry.js']]));
            File::put($dir.'/root.js', 'export const rootValue=()=>"'.$label.'-root";');
            File::put($dir.'/react-entry.js', 'export const reactValue=()=>"'.$label.'-react";');
        }
        File::put($consumer.'/package.json', '{"name":"fixture-nested-consumer","type":"module","main":"./index.js"}');
        File::put($consumer.'/index.js', 'import {rootValue} from "'.$name.'";import {reactValue} from "'.$name.'/react";export const values=()=>[rootValue(),reactValue()];');
        File::put($fixture.'/app/index.html', '<!doctype html><script type="module" src="/main.js"></script>');
        File::put($fixture.'/app/main.js', 'import {rootValue} from "'.$name.'";import {reactValue} from "'.$name.'/react";import {values} from "fixture-nested-consumer";globalThis.coreValues=[rootValue(),reactValue(),...values()];');
        $manifest = ['private' => true, 'type' => 'module', 'dependencies' => [$name => 'file:./selected.tgz'], 'overrides' => [$name => '$'.$name]];
        foreach ([true, false] as $selected) {
            $manifest['overrides'] = $selected ? [$name => '$'.$name] : [];
            File::put($fixture.'/package.json', json_encode($manifest));
            $build = new Process([(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/'.$lane.'/vite.config.mjs')],
                base_path(), [$variable => $fixture.'/app', str_replace('APP_ROOT', 'OUT', $variable) => $fixture.'/dist', 'NO_COLOR' => '1'], null, 60);
            $build->run();
            $this->assertSame(0, $build->getExitCode(), $build->getErrorOutput().$build->getOutput());
            $scripts = glob($fixture.'/dist/assets/*.js');
            $this->assertCount(1, $scripts);
            // The real client bundle only needs the module-preload feature check;
            // the fixture's functions themselves are ordinary JavaScript.
            $probe = new Process([(string) config('lab.lanes.node'), '--input-type=module', '--eval',
                'import{readFileSync}from"node:fs";import{runInNewContext}from"node:vm";const c={document:{createElement:()=>({relList:{supports:()=>true}})}};runInNewContext(readFileSync(process.argv[1],"utf8"),c);process.stdout.write(JSON.stringify(c.coreValues));', $scripts[0]],
                $fixture, null, null, 20);
            $probe->mustRun();
            $this->assertSame(['selected-root', 'selected-react', $selected ? 'selected-root' : 'released-root', $selected ? 'selected-react' : 'released-react'], json_decode($probe->getOutput(), true));
        }
    }

    public function test_an_import_without_measured_execution_earns_no_core_credit(): void
    {
        $entry = $this->board();
        $this->state(['job-board' => $entry, 'fancy-file-commons' => $this->core('a')]);
        $this->probe();
        $selection = JobBoardPeerRuntime::selection($this->boardBase);
        $this->assertSame([], SharedNpmCandidates::usage($this->boardBase, [], [], $selection['cores'], null));
        $used = SharedNpmCandidates::usage($this->boardBase, ['@particle-academy/fancy-file-commons'], [], $selection['cores'], null);
        $this->assertSame([['repo' => 'fancy-file-commons', 'name' => '@particle-academy/fancy-file-commons', 'ecosystem' => 'npm',
            'version' => '0.5.1', 'reference' => str_repeat('a', 40)]], $used);
    }

    public static function corruptions(): array
    {
        return array_map(static fn (string $part): array => [$part], ['file', 'extra-file', 'outer-integrity', 'hidden-version', 'release-resolution', 'missing-ledger-copy', 'nested-release', 'archive', 'selection']);
    }

    #[DataProvider('corruptions')]
    public function test_no_changed_copy_ledger_or_selection_can_earn_candidate_credit(string $part): void
    {
        $entry = $this->board();
        $core = $this->core('a');
        $this->state(['job-board' => $entry, 'fancy-file-commons' => $core]);
        $this->probe();
        $selection = JobBoardPeerRuntime::selection($this->boardBase);
        $base = $this->boardBase;
        $package = 'node_modules/'.$core['name'];
        if ($part === 'file' || $part === 'extra-file') {
            File::put($base.'/'.$package.'/'.($part === 'file' ? 'index.js' : 'stale.js'), 'released or stale bytes');
        } elseif ($part === 'nested-release') {
            $nested = $base.'/node_modules/consumer/node_modules/'.$core['name'];
            File::ensureDirectoryExists($nested);
            File::copyDirectory($base.'/'.$package, $nested);
            File::put($nested.'/index.js', 'export const value=()=>"released";');
        } elseif ($part === 'archive') {
            File::append($core['tarball'], 'tampered');
        } elseif ($part === 'selection') {
            $this->state(['job-board' => $entry]);
        } else {
            $file = $part === 'hidden-version' ? 'node_modules/.package-lock.json' : 'package-lock.json';
            $lock = json_decode(File::get($base.'/'.$file), true);
            match ($part) {
                'outer-integrity' => $lock['packages'][$package]['integrity'] = 'sha512-other',
                'hidden-version' => $lock['packages'][$package]['version'] = '0.5.0',
                'release-resolution' => $lock['packages'][$package]['resolved'] = 'https://registry.npmjs.org/released.tgz',
                'missing-ledger-copy' => $lock['packages'] = [],
            };
            File::put($base.'/'.$file, json_encode($lock));
        }
        $this->expectException(\RuntimeException::class);
        SharedNpmCandidates::usage($base, [$core['name']], [], $selection['cores'], null);
    }

    public function test_nested_transitive_imports_execute_the_candidate_and_keep_other_resolved_bytes(): void
    {
        $entry = $this->board();
        $source = $entry['path'].'/runtime';
        $core = '@particle-academy/fancy-file-commons';
        $nested = 'node_modules/@particle-academy/job-board/node_modules/'.$core;
        File::ensureDirectoryExists($source.'/'.$nested);
        File::copyDirectory($source.'/node_modules/'.$core, $source.'/'.$nested);
        File::ensureDirectoryExists($source.'/node_modules/'.$core.'/node_modules/keep');
        File::put($source.'/node_modules/'.$core.'/node_modules/keep/index.js', 'keep exact nested dependency');
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode(File::get($source.'/'.$file), true);
            $lock['packages'][$nested] = $lock['packages']['node_modules/'.$core];
            $lock['packages']['node_modules/'.$core.'/node_modules/keep'] = ['version' => '1.0.0'];
            File::put($source.'/'.$file, json_encode($lock));
        }
        $history = new FixtureCandidateHistory($this->root.'/jobs/candidates');
        $entry['artifact'] = $history->snapshot($entry);
        $this->state(['job-board' => $entry, 'fancy-file-commons' => $this->core('a')]);
        $this->assertSame('candidate-a', $this->probe());
        $this->assertSame('keep exact nested dependency', File::get($this->boardBase.'/node_modules/'.$core.'/node_modules/keep/index.js'));
        $this->assertSame($entry['artifact'], $history->snapshot($entry));
        $this->assertCount(2, SharedNpmCandidates::locations($this->boardBase, $core));
    }

    public function test_a_website_selection_does_not_silently_select_or_block_the_fixture(): void
    {
        File::ensureDirectoryExists(config('lab.kit_site.root'));
        File::put(config('lab.kit_site.root').'/candidates.json', '{"fancy-file-commons":{"commit":"stale"}}');
        $this->assertSame([], SharedNpmCandidates::selected());
    }

    public function test_the_archive_reader_itself_refuses_changed_bytes_before_consulting_mutable_state(): void
    {
        $core = $this->core('a');
        File::append($core['tarball'], 'changed outside the registry');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('archive is absent or changed');
        SharedNpmCandidates::verify($core);
    }

    public static function browserRunners(): array
    {
        return [[AgentChatRunner::class], [TemplateBuilderRunner::class]];
    }

    #[DataProvider('browserRunners')]
    public function test_each_browser_runner_records_only_its_measured_selected_core(string $runner): void
    {
        $entry = $this->board();
        $core = $this->core('a');
        $this->state(['job-board' => $entry, 'fancy-file-commons' => $core]);
        $this->probe();
        $cores = SharedNpmCandidates::selected();
        $method = new \ReflectionMethod($runner, 'npmUsed');
        $arguments = [$this->boardBase, [$core['name']], null];
        if ($runner === TemplateBuilderRunner::class) {
            $arguments[] = null;
        }
        $arguments[] = $cores;
        $used = $method->invoke(new $runner, ...$arguments);
        $this->assertSame(str_repeat('a', 40), array_column($used, 'reference', 'repo')['fancy-file-commons']);
        $arguments[1] = [];
        $this->assertSame([], $method->invoke(new $runner, ...$arguments));
        $arguments[1] = [$core['name']];
        $this->state(['job-board' => $entry]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('selection changed');
        $method->invoke(new $runner, ...$arguments);
    }

    public function test_selected_cores_with_changed_dependency_requirements_refuse_instead_of_resolving_other_packages(): void
    {
        $entry = $this->board();
        $core = $this->core('a');
        $source = $entry['path'].'/runtime';
        $manifest = json_decode(File::get($source.'/node_modules/'.$core['name'].'/package.json'), true);
        $manifest['dependencies'] = ['keep' => '^1.0'];
        File::put($source.'/node_modules/'.$core['name'].'/package.json', json_encode($manifest));
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/jobs/candidates'))->snapshot($entry);
        $this->state(['job-board' => $entry, 'fancy-file-commons' => $core]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('changes resolved dependency requirements');
        $this->probe();
    }

    public function test_multiple_shared_cores_and_a_react_peer_keep_the_retained_runtime_and_each_selection(): void
    {
        $entry = $this->board();
        $source = $entry['path'].'/runtime';
        $react = '@particle-academy/react-fancy';
        File::ensureDirectoryExists($source.'/node_modules/'.$react);
        File::put($source.'/node_modules/'.$react.'/package.json', json_encode(['name' => $react, 'version' => '6.0.0']));
        File::put($source.'/node_modules/'.$react.'/index.js', 'released peer');
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode(File::get($source.'/'.$file), true);
            $lock['packages']['node_modules/'.$react] = ['version' => '6.0.0'];
            File::put($source.'/'.$file, json_encode($lock));
        }
        $history = new FixtureCandidateHistory($this->root.'/jobs/candidates');
        $entry['artifact'] = $history->snapshot($entry);
        $path = $this->root.'/site/peer.tgz';
        $pack = NpmPackFixture::make($path, $react, '6.1.0', ['index.js' => 'selected peer']);
        $peer = ['name' => $react, 'commit' => str_repeat('d', 40), 'version' => '6.1.0', 'tarball' => $path, 'integrity' => $pack['integrity']];
        File::put($this->root.'/site/candidates.json', json_encode(['react-fancy' => $peer]));
        $state = ['job-board' => $entry];
        foreach (['fancy-file-commons', 'fancy-doc-commons', 'fancy-auto-common'] as $repo) {
            $state[$repo] = $this->core('a', $repo);
        }
        $this->state($state);
        $this->assertSame('candidate-a', $this->probe());
        $selection = JobBoardPeerRuntime::selection($this->boardBase);
        $this->assertSame(str_repeat('d', 40), $selection['peer']['commit']);
        $this->assertCount(3, $selection['cores']);
        $this->assertSame('selected peer', File::get($this->boardBase.'/node_modules/'.$react.'/index.js'));
        $this->assertSame($entry['artifact'], $history->snapshot($entry));
        $this->assertSame($state, json_decode(File::get(config('lab.certify.candidates')), true));
    }

    private function core(string $letter, string $repo = 'fancy-file-commons'): array
    {
        $path = $this->root.'/cores/candidates/'.$letter.'/'.$repo.'.tgz';
        $pack = NpmPackFixture::make($path, '@particle-academy/'.$repo, '0.5.1',
            ['index.js' => 'export const value=()=>"candidate-'.$letter.'";'], ['type' => 'module', 'main' => 'index.js', 'exports' => './index.js']);
        $entry = ['ecosystem' => 'npm', 'kind' => 'fixture-tarball', 'name' => $pack['name'], 'version' => $pack['version'],
            'commit' => str_repeat($letter, 40), 'tarball' => $path, 'integrity' => $pack['integrity']];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/cores/candidates'))->snapshot($entry);

        return $entry;
    }

    private function board(): array
    {
        $path = $this->root.'/jobs/candidates/board';
        $runtime = $path.'/runtime';
        $core = '@particle-academy/fancy-file-commons';
        $pack = NpmPackFixture::make($this->root.'/released.tgz', $core, '0.5.0', ['index.js' => 'export const value=()=>"released";'],
            ['type' => 'module', 'main' => 'index.js', 'exports' => './index.js']);
        $archive = new PharData($this->root.'/released.tgz');
        File::ensureDirectoryExists($runtime.'/node_modules/'.$core);
        foreach (['package.json', 'index.js'] as $file) {
            File::put($runtime.'/node_modules/'.$core.'/'.$file, $archive['package/'.$file]->getContent());
        }
        $board = '@particle-academy/job-board';
        File::ensureDirectoryExists($runtime.'/node_modules/'.$board);
        File::put($runtime.'/package.json', json_encode(['private' => true, 'type' => 'module']));
        File::put($runtime.'/node_modules/'.$board.'/package.json', json_encode(['name' => $board, 'version' => '1.0.0', 'type' => 'module', 'exports' => './index.js']));
        File::put($runtime.'/node_modules/'.$board.'/index.js', 'export {value} from "'.$core.'";');
        $records = ['node_modules/'.$board => ['version' => '1.0.0', 'resolved' => 'git+https://github.com/Particle-Academy/job-board.git#'.str_repeat('c', 40)],
            'node_modules/'.$core => ['version' => '0.5.0', 'integrity' => $pack['integrity'], 'resolved' => 'https://registry.npmjs.org/example.tgz']];
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            File::put($runtime.'/'.$file, json_encode(['lockfileVersion' => 3, 'packages' => $records]));
        }
        $entry = ['ecosystem' => 'npm', 'kind' => 'isolated-npm', 'name' => $board, 'version' => '1.0.0', 'commit' => str_repeat('c', 40), 'path' => $path];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/jobs/candidates'))->snapshot($entry);

        return $entry;
    }

    private function probe(): string
    {
        $base = (new FixtureRuntime($this->root.'/shared'))->npmBase('job-board');
        $this->boardBase = $base;
        $process = new Process([(string) config('lab.lanes.node'), '--input-type=module', '--eval',
            'import {value} from "@particle-academy/job-board";process.stdout.write(value());'], $base, null, null, 20);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process->getOutput();
    }

    private function state(array $entries): void
    {
        File::put(config('lab.certify.candidates'), json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
