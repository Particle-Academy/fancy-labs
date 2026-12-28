<?php

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\ScreensTemplate\ScreensTemplateFixture;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

final class ScreensTemplateUsageTest extends TestCase
{
    private function fixture(): array
    {
        $root = storage_path('framework/testing/screens-template-usage-'.bin2hex(random_bytes(4)));
        $candidate = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-template', 'commit' => str_repeat('a', 40), 'version' => '0.5.0', 'path' => $root.'/candidate'];
        foreach (['composer.json' => '{"name":"particle-academy/fancy-template"}', 'package.json' => '{"name":"@particle-academy/fancy-template"}', 'php/src/Template.php' => '<?php // selected template', 'src/index.ts' => '// selected Node source'] as $name => $bytes) {
            File::ensureDirectoryExists(dirname($candidate['path'].'/'.$name));
            File::put($candidate['path'].'/'.$name, $bytes);
        }
        config(['lab.template.root' => $root]);
        $candidate['artifact'] = (new FixtureCandidateHistory($root))->snapshot($candidate);
        $this->mock(CandidateInstaller::class)->shouldReceive('state')->andReturn(['fancy-template' => $candidate]);
        $directory = $root.'/run';
        $fixture = ['dir' => $root.'/fixture', 'candidate' => $candidate, 'modules' => []];
        foreach (['php/vendor/particle-academy/fancy-template/php/src/Template.php' => '<?php // selected template', 'source/src/index.ts' => '// selected Node source', 'source/dist/index.js' => '// selected built Node source', 'browser/dist/index.html' => 'browser'] as $name => $bytes) {
            File::ensureDirectoryExists(dirname($fixture['dir'].'/'.$name));
            File::put($fixture['dir'].'/'.$name, $bytes);
        }
        foreach (['php/vendor/particle-academy/fancy-template/php/src', 'source/src', 'source/dist', 'browser/dist'] as $module) {
            $fixture['modules'][$module] = ScreensTemplateFixture::hashes($fixture['dir'].'/'.$module);
        }
        $capture = ScreensTemplateTest::capture();
        foreach (['php' => '/php/vendor/particle-academy/fancy-template/php/src/Template.php', 'node' => '/source/dist/index.js'] as $runtime => $name) {
            $capture[$runtime]['loaded'] = ['file' => $fixture['dir'].$name, 'sha256' => hash_file('sha256', $fixture['dir'].$name)];
        }
        File::ensureDirectoryExists($directory);
        File::put($directory.'/screens-template-result.json', json_encode($capture, JSON_THROW_ON_ERROR));

        return [$root, $capture, ['screens_template_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => 0, 'structural' => ['outcome' => 'pass']]];
    }

    public function test_both_loaded_runtimes_credit_the_same_selected_commit(): void
    {
        [$root, , $summary] = $this->fixture();
        try {
            $used = ScreensTemplateRunner::used($summary);
            $this->assertSame(['packagist', 'npm'], array_column($used, 'ecosystem'));
            $this->assertSame([str_repeat('a', 40), str_repeat('a', 40)], array_column($used, 'reference'));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_a_different_loaded_copy_cannot_credit_the_candidate_even_with_identical_bytes(): void
    {
        [$root, $capture, $summary] = $this->fixture();
        try {
            $other = $root.'/released.js';
            File::copy($capture['node']['loaded']['file'], $other);
            $capture['node']['loaded']['file'] = $other;
            File::put($summary['run_dir'].'/screens-template-result.json', json_encode($capture, JSON_THROW_ON_ERROR));
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('selected template runtime');
            ScreensTemplateRunner::used($summary);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_saved_receipts_are_rejudged_and_child_failure_never_earns_credit(): void
    {
        [$root, $capture, $summary] = $this->fixture();
        try {
            $this->assertSame([], ScreensTemplateRunner::used(array_replace($summary, ['driver_exit' => 1])));
            $capture['browser']['node']['title'] = 'wrong';
            File::put($summary['run_dir'].'/screens-template-result.json', json_encode($capture, JSON_THROW_ON_ERROR));
            $this->assertSame([], ScreensTemplateRunner::used($summary));
        } finally {
            File::deleteDirectory($root);
        }
    }
}
