<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\FlowUx\AutoCommonCandidate;
use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class FlowUxSelectionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/flow-ux-selection-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root.'/site/candidates');
        config(['lab.kit_site.root' => $this->root.'/site', 'lab.certify.candidates' => $this->root.'/state.json']);
        File::put($this->root.'/state.json', '{}');
    }

    protected function tearDown(): void
    {
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_unselected_unrelated_candidates_do_not_change_the_plain_flow_runtime(): void
    {
        File::put($this->root.'/state.json', json_encode(['other-package' => ['commit' => 'stale']]));
        File::put($this->root.'/site/candidates.json', json_encode(['other-package' => ['tarball' => 'missing']]));
        $this->assertNull(AutoCommonCandidate::selected());
    }

    public function test_a_shared_candidate_without_the_exact_packed_peer_never_falls_back(): void
    {
        File::put($this->root.'/state.json', json_encode(['fancy-auto-common' => ['commit' => str_repeat('a', 40)]]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('--into=site-project');
        AutoCommonCandidate::selected();
    }

    public function test_conflicting_shared_and_packed_candidates_refuse(): void
    {
        $entry = ['name' => '@particle-academy/fancy-auto-common', 'commit' => str_repeat('a', 40)];
        File::put($this->root.'/site/candidates.json', json_encode(['fancy-auto-common' => $entry]));
        File::put($this->root.'/state.json', json_encode(['fancy-auto-common' => array_replace($entry, ['commit' => str_repeat('b', 40)])]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('conflict');
        AutoCommonCandidate::selected();
    }

    public function test_the_selected_artifact_must_stay_inside_the_retained_candidate_store(): void
    {
        $file = $this->root.'/outside.tgz';
        File::put($file, 'outside artifact');
        $entry = ['name' => '@particle-academy/fancy-auto-common', 'version' => '0.2.1', 'commit' => str_repeat('a', 40),
            'tarball' => $file, 'integrity' => 'sha512-'.base64_encode(hash_file('sha512', $file, true))];
        File::put($this->root.'/site/candidates.json', json_encode(['fancy-auto-common' => $entry]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('candidate directory');
        AutoCommonCandidate::selected();
    }
}
