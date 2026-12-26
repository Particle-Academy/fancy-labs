<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\KitSite\KitManifest;
use App\Lab\KitSite\LoadedClasses;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * PHP "loaded" is a first-party class that a served request declared, read
 * from the recording autoloader's log (resources/kit-site/record-classes.php).
 */
final class KitSiteCoverageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/kit-coverage-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/composer.lock', json_encode(['packages' => [
            ['name' => 'particle-academy/fancy-cms', 'autoload' => ['psr-4' => ['FancyCms\\' => 'src/']]],
            ['name' => 'particle-academy/fancy-seo', 'autoload' => ['psr-4' => ['FancySeo\\' => 'src/']]],
            ['name' => 'particle-academy/fancy-x-files', 'autoload' => ['psr-4' => ['ParticleAcademy\\XFiles\\' => 'src/']]],
            ['name' => 'laravel/framework', 'autoload' => ['psr-4' => ['Illuminate\\' => 'src/Illuminate/']]],
        ]]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_prefixes_are_the_first_party_psr4_roots_only(): void
    {
        // Longest first, so a nested root is matched before the one it sits in.
        $this->assertSame(['ParticleAcademy\\XFiles\\', 'FancyCms\\', 'FancySeo\\'], LoadedClasses::prefixes($this->dir));
    }

    public function test_a_package_counts_when_a_class_other_than_its_service_provider_loaded(): void
    {
        File::put($this->dir.'/classes.log', implode("\n", [
            'FancyCms\\Document\\PageDoc',
            'FancyCms\\FancyCmsServiceProvider',
            // Booted, never used: only its provider ran.
            'FancySeo\\FancySeoServiceProvider',
            'ParticleAcademy\\XFiles\\Registry',
            'ParticleAcademy\\XFiles\\Registry',
            'Illuminate\\Support\\Str',
        ])."\n");

        $result = LoadedClasses::packages($this->dir, $this->dir.'/classes.log');

        $this->assertSame(['particle-academy/fancy-cms', 'particle-academy/fancy-x-files'], $result['loaded']);
        $this->assertSame(['particle-academy/fancy-seo'], $result['booted_only']);
        $this->assertSame(4, $result['classes'], 'distinct first-party classes; Illuminate is not counted');
    }

    public function test_no_log_means_nothing_loaded(): void
    {
        $this->assertSame(['loaded' => [], 'booted_only' => [], 'classes' => 0], LoadedClasses::packages($this->dir, $this->dir.'/missing.log'));
    }

    public function test_every_published_first_party_package_is_installed_or_excluded_with_a_reason(): void
    {
        $status = [
            ['name' => '@particle-academy/react-fancy', 'state' => 'published'],
            ['name' => 'particle-academy/fancy-cms', 'state' => 'published'],
            ['name' => '@particle-academy/fancy-tui', 'state' => 'published'],
            ['name' => 'particle-academy/prism-harness', 'state' => 'published'],
            ['name' => '@particle-academy/brand-new-thing', 'state' => 'published'],
            ['name' => '@particle-academy/not-yet', 'state' => 'planned'],
        ];

        $this->assertSame(['@particle-academy/brand-new-thing'], KitManifest::unclassified($status));
    }

    public function test_the_manifest_never_both_installs_and_excludes_a_package(): void
    {
        $manifest = KitManifest::read();

        $this->assertNotSame([], $manifest['npm']);
        $this->assertContains('@particle-academy/react-fancy', $manifest['npm']);
        $this->assertContains('@particle-academy/fancy-cms-ui', $manifest['npm']);
        $this->assertContains('particle-academy/fancy-cms', $manifest['composer']);
        $this->assertSame([], array_intersect([...$manifest['npm'], ...$manifest['composer']], array_keys($manifest['excluded'])));
    }

    public function test_the_vendored_axe_core_is_the_unmodified_approved_release(): void
    {
        $file = resource_path('kit-site/axe/axe.min.js');

        $this->assertSame('20c09fe157a8a34a30e241aaa1fcdade657734f08ab379ecfbeb7d45cc46e878', hash_file('sha256', $file));
        $this->assertStringStartsWith('/*! axe v4.14.0', (string) file_get_contents($file, length: 20));
        $this->assertFileExists(resource_path('kit-site/axe/LICENSE'));
        $this->assertFileExists(resource_path('kit-site/axe/NOTICE'));
    }
}
