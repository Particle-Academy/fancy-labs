<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\HttpGuard\HttpGuardRunner;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class HttpGuardNormaliserExitTest extends TestCase
{
    public static function exits(): array
    {
        return ['success' => [0], 'failed after JSON' => [7]];
    }

    #[DataProvider('exits')]
    public function test_capture_retains_and_checks_the_real_normaliser_exit(int $exit): void
    {
        $original = base_path();
        $root = storage_path('framework/testing/normaliser-exit-'.bin2hex(random_bytes(5)));
        foreach (['lanes/http-guard', 'resources/kit-site'] as $dir) {
            File::ensureDirectoryExists($root.'/'.$dir);
        }
        File::copy($original.'/lanes/http-guard/scenarios.json', $root.'/lanes/http-guard/scenarios.json');
        File::put($root.'/resources/kit-site/record-classes.php', '<?php // no-op recorder');
        // No HTTP traffic is needed to exercise the normaliser's independent exit check.
        File::put($root.'/lanes/http-guard/laravel-host.php', '<?php exit(0);');
        File::put($root.'/lanes/http-guard/normalise.mjs', str_replace('__EXIT__', (string) $exit, <<<'JS'
import fs from 'node:fs';
fs.writeFileSync(process.argv[3],JSON.stringify({outputs:[],errors:[],package:'@particle-academy/fancy-http-errors',version:'controlled'}));
console.error('controlled normaliser diagnostic');
process.exit(__EXIT__);
JS));
        $this->app->setBasePath($root);
        config(['lab.kit_site.php' => PHP_BINARY, 'lab.http_guard.timeout' => 10, 'lab.certify.candidates' => $root.'/empty-candidates.json']);
        try {
            $result = (new HttpGuardRunner)->capture($root, $root.'/run');
            $this->assertSame('controlled', $result['versions']['npm']['version']);
            $errors = array_values(array_filter($result['errors'], static fn (string $e): bool => str_contains($e, 'normaliser exited')));
            $this->assertCount($exit === 0 ? 0 : 1, $errors, 'Plausible JSON cannot hide a failed normaliser.');
            if ($exit !== 0) {
                $this->assertStringContainsString('7', $errors[0]);
            }
            $log = $root.'/run/http-guard-normalise.log';
            $this->assertFileExists($log);
            $this->assertStringStartsWith('exit '.$exit."\n", File::get($log));
            $this->assertStringContainsString('controlled normaliser diagnostic', File::get($log));
        } finally {
            $this->app->setBasePath($original);
            File::deleteDirectory($root);
        }
    }
}
