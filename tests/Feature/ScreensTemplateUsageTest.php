<?php

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\ScreensTemplate\ScreensTemplateFixture;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use App\Lab\Template\ExpressionCandidate;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class ScreensTemplateUsageTest extends TestCase
{
    private function fixture(bool $expression = false): array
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
        if ($expression) {
            $path = $root.'/candidates/expression';
            File::ensureDirectoryExists($path.'/php/src');
            File::put($path.'/composer.json', '{"name":"particle-academy/fancy-expr"}');
            File::put($path.'/php/src/Expr.php', '<?php // selected expression');
            $pack = NpmPackFixture::make($root.'/candidates/expr.tgz', '@particle-academy/fancy-expr', '0.2.1', ['dist/index.js' => 'export function evaluate() { return true; }']);
            $entry = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-expr', 'commit' => str_repeat('e', 40), 'version' => '0.2.1', 'path' => $path,
                'npm' => ['name' => '@particle-academy/fancy-expr', 'version' => '0.2.1', 'kind' => 'fixture-tarball', 'tarball' => $root.'/candidates/expr.tgz', 'integrity' => $pack['integrity']]];
            $entry['artifact'] = (new FixtureCandidateHistory($root.'/candidates'))->snapshot($entry);
            config(['lab.certify.candidates' => $root.'/state.json']);
            File::put($root.'/state.json', json_encode(['fancy-expr' => $entry], JSON_THROW_ON_ERROR));
            $entry = ExpressionCandidate::selected();
            $fixture['expression'] = $entry;
            $php = $fixture['dir'].'/php';
            File::copyDirectory($path, $php.'/vendor/particle-academy/fancy-expr');
            $package = ['name' => $entry['name'], 'version' => '0.2.1', 'dist' => ['type' => 'path', 'url' => $path, 'reference' => 'retained']];
            File::ensureDirectoryExists($php.'/vendor/composer');
            File::put($php.'/composer.lock', json_encode(['packages' => [$package]]));
            File::put($php.'/vendor/composer/installed.json', json_encode(['packages' => [$package]]));
            File::put($php.'/lab-candidates.json', json_encode(['fancy-expr' => ExpressionCandidate::composerRecord($entry)]));
            $node = $fixture['dir'].'/source';
            (new \PharData($entry['npm']['tarball']))->extractTo($root.'/unpack');
            File::copyDirectory($root.'/unpack/package', $node.'/node_modules/@particle-academy/fancy-expr');
            $lock = json_encode(['packages' => ['node_modules/@particle-academy/fancy-expr' => ['version' => '0.2.1', 'integrity' => $entry['npm']['integrity']]]]);
            File::put($node.'/package-lock.json', $lock);
            File::put($node.'/node_modules/.package-lock.json', $lock);
            $phpFile = $php.'/vendor/particle-academy/fancy-expr/php/src/Expr.php';
            $nodeFile = $node.'/node_modules/@particle-academy/fancy-expr/dist/index.js';
            $capture['php']['expression'] = ['file' => $phpFile, 'sha256' => hash_file('sha256', $phpFile)];
            $capture['node']['expression'] = [['file' => $nodeFile, 'sha256' => hash_file('sha256', $nodeFile), 'functions' => ['evaluate']]];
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

    public static function expressionReceipts(): array
    {
        return ['selected runtimes' => ['selected'], 'import only' => ['unexecuted'], 'PHP class diagnostic' => ['php'],
            'Node import diagnostic' => ['node'], 'changed Node bytes' => ['tampered'], 'changed PHP bytes' => ['php-tampered']];
    }

    #[DataProvider('expressionReceipts')]
    public function test_expression_bytes_are_checked_without_crediting_import_or_class_diagnostics(string $mode): void
    {
        [$root, $capture, $summary] = $this->fixture(true);
        try {
            if ($mode === 'unexecuted') {
                $capture['node']['expression'][0]['functions'] = [];
            } elseif (in_array($mode, ['php', 'node'], true)) {
                $proof = $mode === 'php' ? $capture['php']['expression'] : $capture['node']['expression'][0];
                File::copy($proof['file'], $root.'/released-copy');
                if ($mode === 'php') {
                    $capture['php']['expression']['file'] = $root.'/released-copy';
                } else {
                    $capture['node']['expression'][0]['file'] = $root.'/released-copy';
                }
            } elseif ($mode === 'tampered') {
                File::append($capture['node']['expression'][0]['file'], '// changed');
            } elseif ($mode === 'php-tampered') {
                File::append($capture['php']['expression']['file'], '// changed');
            }
            File::put($summary['run_dir'].'/screens-template-result.json', json_encode($capture, JSON_THROW_ON_ERROR));
            if (in_array($mode, ['tampered', 'php-tampered'], true)) {
                $this->expectException(RuntimeException::class);
            }
            $used = ScreensTemplateRunner::used($summary);
            $this->assertSame(['packagist', 'npm'], array_column($used, 'ecosystem'));
            $this->assertSame(['fancy-template', 'fancy-template'], array_column($used, 'repo'));
            $this->assertSame([str_repeat('a', 40), str_repeat('a', 40)], array_column($used, 'reference'));
        } finally {
            File::deleteDirectory($root);
        }
    }
}
