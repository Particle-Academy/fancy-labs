<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\ScreensTemplate\ScreensTemplateFixture;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Template\BuilderFixture;
use App\Lab\Template\ExpressionCandidate;
use App\Lab\Template\TemplateHost;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\NpmPackFixture;
use Tests\TestCase;

final class TemplateExpressionCandidateTest extends TestCase
{
    private string $root;

    private array $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/template-expression-'.bin2hex(random_bytes(5)));
        $path = $this->root.'/candidates/expression';
        File::ensureDirectoryExists($path.'/php/src');
        File::put($path.'/composer.json', json_encode(['name' => 'particle-academy/fancy-expr', 'autoload' => ['psr-4' => ['FancyExpr\\' => 'php/src/']]]));
        File::put($path.'/php/src/Expr.php', '<?php namespace FancyExpr; class Expr {}');
        $pack = NpmPackFixture::make($this->root.'/candidates/expr.tgz', '@particle-academy/fancy-expr', '0.2.1', ['dist/index.js' => 'export function evaluate() { return true; }']);
        $this->candidate = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-expr',
            'commit' => str_repeat('e', 40), 'version' => '0.2.1', 'path' => $path,
            'npm' => ['kind' => 'fixture-tarball', 'name' => '@particle-academy/fancy-expr', 'version' => '0.2.1',
                'tarball' => $this->root.'/candidates/expr.tgz', 'integrity' => $pack['integrity']]];
        $this->candidate['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->candidate);
        config(['lab.template.root' => $this->root, 'lab.certify.candidates' => $this->root.'/state.json',
            'lab.kit_site.root' => $this->root.'/kit', 'lab.kit_site.starter' => base_path()]);
        $this->state();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function state(?array $entry = null): void
    {
        $state = ['laravel-courses' => ['kind' => 'host-path', 'name' => 'particle-academy/laravel-courses', 'commit' => str_repeat('b', 40), 'path' => $this->root.'/courses']];
        if ($entry !== null) {
            $state['fancy-expr'] = $entry;
        }
        File::put($this->root.'/state.json', json_encode($state, JSON_THROW_ON_ERROR));
    }

    public function test_the_installer_supports_expression_candidates_without_shared_dependencies(): void
    {
        $this->assertSame(['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-expr', 'repo' => 'fancy-expr'],
            (new CandidateInstaller($this->root))->resolve('fancy-expr'));
    }

    public function test_optional_expression_selection_reaches_both_composer_hosts_and_the_browser_cache(): void
    {
        $template = new TemplateHost;
        $courses = SidecarHost::forLaravelHost('laravel-courses', $this->root.'/host');
        $builder = new BuilderFixture;
        $plain = [$template->key(), $courses->key(), $builder->key()];
        $this->state($this->candidate);
        $this->assertSame($this->candidate['commit'], $template->labCandidatesRecord()['fancy-expr']['commit'] ?? null);
        $this->assertSame($this->candidate['commit'], $courses->labCandidatesRecord()['fancy-expr']['commit'] ?? null);
        $this->assertContains('particle-academy/fancy-expr:dev-lab-candidate as 0.2.1', $courses->composerRequirements());
        foreach ([$template->key(), $courses->key(), $builder->key()] as $i => $key) {
            $this->assertNotSame($plain[$i], $key);
        }
        $this->assertArrayNotHasKey('fancy-expr', SidecarHost::forLaravelHost('fancy-live', $this->root)->labCandidatesRecord());
        $this->state();
        $this->assertSame($plain, [$template->key(), $courses->key(), $builder->key()]);
    }

    public function test_changed_expression_bytes_refuse_instead_of_falling_back(): void
    {
        $this->state($this->candidate);
        File::append($this->candidate['path'].'/php/src/Expr.php', ' // changed');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('fancy-expr');
        (new TemplateHost)->key();
    }

    public function test_the_courses_host_also_substitutes_the_selected_template_commit(): void
    {
        $path = $this->root.'/candidates/template';
        File::ensureDirectoryExists($path.'/php/src');
        File::put($path.'/composer.json', '{"name":"particle-academy/fancy-template"}');
        File::put($path.'/php/src/Template.php', '<?php // selected template');
        $entry = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-template',
            'commit' => str_repeat('a', 40), 'version' => '0.6.0', 'path' => $path];
        $entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($entry);
        $state = json_decode(File::get($this->root.'/state.json'), true, flags: JSON_THROW_ON_ERROR);
        $state['fancy-template'] = $entry;
        File::put($this->root.'/state.json', json_encode($state, JSON_THROW_ON_ERROR));
        $host = SidecarHost::forLaravelHost('laravel-courses', $this->root.'/host');
        $this->assertSame($entry['commit'], $host->labCandidatesRecord()['fancy-template']['commit'] ?? null);
        $this->assertContains('particle-academy/fancy-template:dev-lab-candidate as 0.6.0', $host->composerRequirements());
    }

    public function test_a_loaded_release_or_a_tampered_copy_cannot_credit_the_selected_expression(): void
    {
        $this->state($this->candidate);
        $selected = ExpressionCandidate::selected();
        $host = $this->root.'/host';
        File::copyDirectory($this->candidate['path'], $host.'/vendor/particle-academy/fancy-expr');
        $used = [['repo' => 'fancy-expr', 'reference' => $this->candidate['commit']]];
        ExpressionCandidate::verifyPhp($host, $used, $selected);
        foreach ([[], [['repo' => 'fancy-expr', 'reference' => str_repeat('b', 40)]]] as $wrong) {
            try {
                ExpressionCandidate::verifyPhp($host, $wrong, $selected);
                $this->fail('A different or unloaded expression must not earn credit.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('selected fancy-expr', $error->getMessage());
            }
        }
        File::append($host.'/vendor/particle-academy/fancy-expr/php/src/Expr.php', ' // wrong');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bytes');
        ExpressionCandidate::verifyPhp($host, $used, $selected);
    }

    public function test_the_saved_screen_composer_manifest_substitutes_the_expression_without_changing_the_template(): void
    {
        $this->state($this->candidate);
        $selected = ExpressionCandidate::selected();
        $template = ['name' => 'particle-academy/fancy-template', 'version' => '0.6.0'];
        $manifest = ScreensTemplateFixture::composerManifest($template, $this->root.'/template', $selected);
        $this->assertSame('dev-main as 0.6.0', $manifest['require']['particle-academy/fancy-template']);
        $this->assertSame('dev-main as 0.2.1', $manifest['require']['particle-academy/fancy-expr']);
        $this->assertSame(str_replace('\\', '/', $selected['path']), $manifest['repositories'][1]['url']);
        $this->assertFalse($manifest['repositories'][1]['options']['symlink']);
    }

    public function test_npm_candidate_credit_checks_both_ledgers_and_the_installed_bytes(): void
    {
        $this->state($this->candidate);
        $selected = ExpressionCandidate::selected();
        $host = $this->root.'/node';
        (new \PharData($this->candidate['npm']['tarball']))->extractTo($host.'/unpack');
        File::copyDirectory($host.'/unpack/package', $host.'/node_modules/@particle-academy/fancy-expr');
        $lock = ['packages' => ['node_modules/@particle-academy/fancy-expr' => ['version' => '0.2.1', 'integrity' => $this->candidate['npm']['integrity']]]];
        File::put($host.'/package-lock.json', json_encode($lock));
        File::put($host.'/node_modules/.package-lock.json', json_encode($lock));
        ExpressionCandidate::verifyNpm($host, $selected);
        $this->assertSame([], ExpressionCandidate::npmUsage($host, [], [], $selected), 'An installed package earns nothing without measured execution.');
        $used = ExpressionCandidate::npmUsage($host, ['@particle-academy/fancy-expr'], [], $selected);
        $this->assertSame([$selected['commit']], array_column($used, 'reference'));
        $lock['packages']['node_modules/@particle-academy/fancy-template/node_modules/@particle-academy/fancy-expr'] = ['version' => '0.2.0'];
        File::put($host.'/node_modules/.package-lock.json', json_encode($lock));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('constraints');
        ExpressionCandidate::verifyNpm($host, $selected);
    }

    public function test_the_saved_screen_contract_cannot_require_an_import_only_expression_dependency(): void
    {
        $result = (new CoverageApplicability)->assess('fancy-expr',
            ['lab' => 'sites', 'kind' => 'screens-template', 'slug' => 'screens-template-v1'],
            [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'screens-template-v1', 'model' => null]]);
        $this->assertFalse($result['can_load'], 'The saved document never calls the expression evaluator; imports cannot create a requirement.');
    }
}
