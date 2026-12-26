<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Attention\OwnerAttention;
use App\Lab\Navigation\LabMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class RetiredCouncilSurfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_voting_pages_and_apis_are_not_mounted_even_for_the_owner(): void
    {
        config(['council.owners' => ['owner@example.test']]);
        foreach (['/council', '/council/members', '/council/changes/CC-example-0001', '/council/api/v1/changes',
            '/council/api/v1/consumers', '/council/api/v1/feed', '/records/council'] as $path) {
            $this->getJson($path)->assertNotFound();
        }
        $this->postJson('/council/api/v1/changes/CC-example-0001/owner/approve-initiation')->assertNotFound();
        $this->assertSame([], collect(Route::getRoutes())->map(fn ($r) => $r->getName())
            ->filter(fn ($name) => is_string($name) && str_starts_with($name, 'council.'))->values()->all());
        $this->assertDirectoryDoesNotExist(resource_path('js/Pages/Council'));
    }

    public function test_no_page_menu_or_attention_item_links_to_the_retired_surface(): void
    {
        $this->assertSame([], array_values(array_filter(LabMenu::linkedRoutes(), fn ($name) => str_contains($name, 'council'))));
        $this->assertArrayNotHasKey('council', OwnerAttention::SOURCES);
        $linked = [];
        foreach (File::allFiles(resource_path('js')) as $file) {
            if (preg_match('~[\'"`](/(?:records/)?council)(?:[/#?\'"`])~', $file->getContents()) === 1) {
                $linked[] = $file->getRelativePathname();
            }
        }
        $this->assertSame([], $linked, 'No surviving page may link to the retired council surface.');
    }
}
