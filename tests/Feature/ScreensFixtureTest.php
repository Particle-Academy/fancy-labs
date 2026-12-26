<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Screens\ScreensFixture;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class ScreensFixtureTest extends TestCase
{
    public function test_no_candidate_refuses_before_any_build_or_network_call(): void
    {
        $this->assertTrue(class_exists(ScreensFixture::class), 'The private screens fixture is missing.');
        $root = storage_path('framework/testing/screens-absent-'.bin2hex(random_bytes(6)));
        config(['lab.screens.root' => $root, 'lab.certify.candidates' => $root.'/registry.json']);
        try {
            (new ScreensFixture)->ensure();
            $this->fail('An absent screens candidate must refuse.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('No fancy-screens candidate', $error->getMessage());
            $this->assertDirectoryDoesNotExist($root);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
