<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\AgentChat\AgentChatRunner;
use App\Lab\Cli\CliRunner;
use App\Lab\Cowork\CoworkRunner;
use App\Lab\FunLab\FunLabRunner;
use App\Lab\KitSite\KitCopilotRunner;
use App\Lab\KitSite\KitSiteRunner;
use App\Lab\KitSite\KitSiteServer;
use App\Lab\Lanes\LaneProcess;
use App\Lab\Map\MapRunner;
use App\Lab\Passkeys\PasskeysRunner;
use App\Lab\Pixel\PixelRunner;
use App\Lab\Sidecar\SidecarRunner;
use App\Lab\Sign\SignRunner;
use App\Lab\Template\TemplateBuilderRunner;
use App\Lab\Template\TemplateRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/** Audit controls for already guarded paths: real children, not fabricated exit codes. */
final class DriverExitGuardTest extends TestCase
{
    public static function drivers(): array
    {
        $paths = [
            'passkeys' => [PasskeysRunner::class, 'lanes/passkeys/driver.mjs', 'drive'],
            'cowork' => [CoworkRunner::class, 'lanes/cowork/driver.mjs', 'drive'],
            'sign' => [SignRunner::class, 'lanes/sign/driver.mjs', 'drive'],
            'agent-chat' => [AgentChatRunner::class, 'lanes/agent-chat/driver.mjs', 'drive'],
            'cli' => [CliRunner::class, 'lanes/cli/driver.mjs', 'drive'],
            'template-builder' => [TemplateBuilderRunner::class, 'lanes/template-builder/driver.mjs', 'drive'],
            'template' => [TemplateRunner::class, 'lanes/template/quote.php', 'drive'],
            'pixel' => [PixelRunner::class, 'lanes/pixel/driver.mjs', 'drive'],
            'map' => [MapRunner::class, 'lanes/map/driver.mjs', 'drive'],
            'detector' => [PixelRunner::class, 'lanes/pixel/detect.php', 'detect'],
            'sidecar' => [SidecarRunner::class, 'lanes/sidecar/host-driver.php', 'drive'],
            'copilot' => [KitCopilotRunner::class, 'lanes/node/kit-site/copilot.mjs', 'drive'],
            'inspector' => [KitSiteRunner::class, 'lanes/node/kit-site/inspect.mjs', 'inspect'],
            'fun-lab' => [FunLabRunner::class, 'lanes/fun-lab/controlled.php', 'drive'],
        ];
        $cases = [];
        foreach ($paths as $name => [$class, $script, $method]) {
            foreach ([0, 7] as $exit) {
                $cases[$name.' exit '.$exit] = [$name, $class, $script, $method, $exit];
            }
        }

        return $cases;
    }

    #[DataProvider('drivers')]
    public function test_audit_of_driver_exit_guards(string $name, string $class, string $script, string $method, int $exit): void
    {
        $original = base_path();
        $root = storage_path('framework/testing/driver-audit-'.bin2hex(random_bytes(5)));
        foreach ([dirname($script), 'resources/kit-site', 'host/vendor/composer', 'run'] as $dir) {
            File::ensureDirectoryExists($root.'/'.$dir);
        }
        File::put($root.'/resources/kit-site/record-classes.php', '<?php // no-op recorder');
        File::copy($original.'/resources/kit-site/hidden-islands.json', $root.'/resources/kit-site/hidden-islands.json');
        File::put($root.'/host/vendor/composer/installed.json', '{"packages":[]}');
        File::put($root.'/'.$script, str_replace('__EXIT__', (string) $exit, <<<'PHP'
<?php
file_put_contents($argv[array_key_last($argv)], json_encode(['marker'=>'real child output','errors'=>[]]));
exit(__EXIT__);
PHP));
        $this->app->setBasePath($root);
        config(['lab.lanes.node' => PHP_BINARY, 'lab.kit_site.php' => PHP_BINARY]);
        $run = $root.'/run';
        $host = $root.'/host';
        $args = match ($name) {
            'template', 'pixel', 'map' => [$run, $host],
            'detector' => [$run, $host, []],
            'sidecar' => [$host, $run, 1, ['current' => 'test key', 'previous' => 'old test key'], ['current' => 'current', 'previous' => 'previous'], ['request_id_prefix' => 'audit', 'accept_until' => 1], $root.'/scratch'],
            'copilot' => ['http://127.0.0.1', $host, $run, ['page' => '/', 'bridges' => [], 'steps' => []], new KitSiteServer($host, $run)],
            'inspector' => ['http://127.0.0.1', $host, $run, ['pages' => []], ['acceptance' => []], new KitSiteServer($host, $run)],
            'fun-lab' => [$run, 'job.json', 'result.json', 'driver.log', [], [PHP_BINARY, $root.'/'.$script], $root, []],
            default => [$run, []],
        };
        try {
            $result = (new ReflectionMethod($class, $method))->invoke(new $class, ...$args);
            $this->assertSame('real child output', $result['marker'] ?? null, 'The output must have been accepted as JSON, not rejected as absent.');
            $this->assertCount($exit === 0 ? 0 : 1, $result['errors']);
            if ($exit !== 0) {
                $this->assertStringContainsString('7', $result['errors'][0]);
            }
        } finally {
            $this->app->setBasePath($original);
            File::deleteDirectory($root);
        }
    }

    public function test_documents_and_flow_wrapper_refuses_json_from_a_failed_real_child(): void
    {
        $file = storage_path('framework/testing/json-exit-'.bin2hex(random_bytes(5)).'.php');
        File::ensureDirectoryExists(dirname($file));
        File::put($file, '<?php echo "{\"valid\":true}"; exit(7);');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('exit 7');
            LaneProcess::json('documents/flow audit', [PHP_BINARY, $file]);
        } finally {
            File::delete($file);
        }
    }
}
