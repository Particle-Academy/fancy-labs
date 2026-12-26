<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentFlo\AgentFloRunner;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class AgentFloCaptureExitTest extends TestCase
{
    public function test_a_real_failed_child_cannot_hide_behind_plausible_json(): void
    {
        $this->assertTrue(class_exists(AgentFloRunner::class), 'The agent-flo runner is missing.');
        $root = storage_path('framework/testing/agent-flo-exit-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root.'/host/app');
        File::put($root.'/host/app/run-capture.php', <<<'PHP'
<?php
$job = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
file_put_contents($job['run_dir'].'/agent-flo-result.json', json_encode(['schema' => 'agent-flo-matrix-v1', 'marker' => 'plausible'], JSON_THROW_ON_ERROR));
exit(7);
PHP);
        config(['lab.kit_site.php' => PHP_BINARY, 'lab.agent_flo.timeout' => 15]);
        try {
            $capture = (new AgentFloRunner)->capture(['dir' => $root.'/host', 'candidate' => []], $root.'/run');
            $this->assertSame(7, $capture['exit']);
            $this->assertSame('plausible', $capture['matrix']['marker']);
            $this->assertStringContainsString('exit 7', File::get($root.'/run/agent-flo-driver.log'));
            $this->assertFileExists($root.'/run/agent-flo-job.json');
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_an_existing_capture_is_preserved_instead_of_overwritten(): void
    {
        $this->assertTrue(class_exists(AgentFloRunner::class), 'The agent-flo runner is missing.');
        $root = storage_path('framework/testing/agent-flo-existing-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($root);
        File::put($root.'/agent-flo-result.json', 'kept evidence');
        try {
            try {
                (new AgentFloRunner)->capture(['dir' => $root.'/host', 'candidate' => []], $root);
                $this->fail('Existing capture must refuse.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('preserved', $error->getMessage());
            }
            $this->assertSame('kept evidence', File::get($root.'/agent-flo-result.json'));
        } finally {
            File::deleteDirectory($root);
        }
    }
}
