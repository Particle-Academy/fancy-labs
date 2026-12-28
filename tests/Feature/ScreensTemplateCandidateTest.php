<?php

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\ScreensTemplate\ScreensTemplateFixture;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

final class ScreensTemplateCandidateTest extends TestCase
{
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
