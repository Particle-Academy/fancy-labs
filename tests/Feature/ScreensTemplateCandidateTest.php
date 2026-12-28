<?php

namespace Tests\Feature;

use App\Lab\Certify\BenchmarkCandidates;
use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\ScreensTemplate\ScreensTemplateFixture;
use App\Lab\ScreensTemplate\ScreensTemplateRunner;
use App\Lab\Tests\TestSpec;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

final class ScreensTemplateCandidateTest extends TestCase
{
    public function test_cli_preflight_names_the_candidate_and_checks_its_original_bytes(): void
    {
        $root = storage_path('framework/testing/screens-template-preflight-'.bin2hex(random_bytes(4)));
        $path = $root.'/composer/candidate';
        File::ensureDirectoryExists($path.'/php/src');
        File::ensureDirectoryExists($path.'/src');
        config(['lab.template.root' => $root, 'lab.certify.candidates' => $root.'/candidates.json']);
        File::put($root.'/candidates.json', '{}');
        $test = ['id' => 1, 'lab' => TestSpec::LAB_SITES, 'kind' => ScreensTemplateRunner::KIND];
        try {
            $this->assertSame(['fancy-template'], BenchmarkCandidates::declared(ScreensTemplateRunner::KIND));
            $preflight = new BenchmarkCandidates;
            $missing = $preflight->assess($test, []);
            $this->assertTrue($missing['determined']);
            $this->assertSame(['fancy-template'], $missing['missing']);
            foreach (['composer.json' => '{}', 'package.json' => '{}', 'src/index.ts' => 'selected source', 'php/src/Template.php' => '<?php // selected source'] as $name => $bytes) {
                File::put($path.'/'.$name, $bytes);
            }
            $entry = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-template', 'commit' => str_repeat('a', 40), 'path' => $path, 'version' => '0.5.0'];
            $entry['artifact'] = (new FixtureCandidateHistory($root))->snapshot($entry);
            File::put($root.'/candidates.json', json_encode(['fancy-template' => $entry], JSON_THROW_ON_ERROR));
            $ready = $preflight->assess($test, []);
            $this->assertTrue($ready['determined']);
            $this->assertSame([], $ready['missing']);
            $this->assertSame(['fancy-template'], array_column($ready['required'], 'repo'));
            File::put($path.'/src/index.ts', 'changed source');
            $this->assertSame(['fancy-template'], $preflight->assess($test, [])['missing']);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_a_missing_or_modified_candidate_refuses_before_building(): void
    {
        $installer = $this->mock(CandidateInstaller::class);
        $installer->shouldReceive('state')->once()->andReturn([]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exact fancy-template candidate');
        ScreensTemplateFixture::selected();
    }

    public function test_the_installed_candidate_entry_and_its_original_bytes_are_both_required(): void
    {
        $root = storage_path('framework/testing/screens-template-candidate-'.bin2hex(random_bytes(4)));
        $path = $root.'/composer/candidate';
        File::ensureDirectoryExists($path.'/php/src');
        File::ensureDirectoryExists($path.'/src');
        File::put($path.'/composer.json', '{"name":"particle-academy/fancy-template"}');
        File::put($path.'/package.json', '{"name":"@particle-academy/fancy-template"}');
        File::put($path.'/src/index.ts', 'export const candidate = true;');
        File::put($path.'/php/src/Template.php', '<?php // candidate');
        config(['lab.template.root' => $root]);
        $entry = ['kind' => 'host-path', 'ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-template', 'commit' => str_repeat('a', 40), 'path' => $path, 'version' => '0.5.0'];
        $entry['artifact'] = (new FixtureCandidateHistory($root))->snapshot($entry);
        $this->mock(CandidateInstaller::class)->shouldReceive('state')->andReturn(['fancy-template' => $entry]);
        try {
            $this->assertSame($entry, ScreensTemplateFixture::selected());
            File::put($path.'/src/index.ts', 'export const candidate = false;');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('changed');
            ScreensTemplateFixture::selected();
        } finally {
            File::deleteDirectory($root);
        }
    }
}
