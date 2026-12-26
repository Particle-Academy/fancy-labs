<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\ProcessFlowRuntime;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

final class RustRunIdentityTest extends TestCase
{
    public function test_the_run_preserves_the_identity_from_its_own_response(): void
    {
        $identity = self::lockedIdentity();
        $runtime = $this->respondingRuntime(self::answer($identity));

        $result = $runtime->run([], []);

        $this->assertSame($identity, $result['engine_identity'] ?? null);
    }

    #[DataProvider('invalidIdentities')]
    public function test_a_missing_or_different_identity_cannot_be_judged_as_the_pinned_rust_engine(?array $replacement): void
    {
        $identity = $replacement === null ? null : array_replace(self::lockedIdentity(), $replacement);
        $runtime = $this->respondingRuntime(self::answer($identity));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rust run identity');
        $runtime->run([], []);
    }

    public static function invalidIdentities(): array
    {
        return [
            'missing' => [null],
            'PHP with the same output' => [['runtime' => 'php']],
            'different engine' => [['name' => 'another-flow']],
            'different version' => [['version' => '0.0.0']],
            'different commit' => [['commit' => str_repeat('a', 40)]],
        ];
    }

    public static function lockedIdentity(): array
    {
        preg_match('/name = "fancy-flow"\nversion = "([^"]+)"\nsource = "[^"]+#([0-9a-f]{40})"/',
            str_replace("\r\n", "\n", (string) file_get_contents(base_path('lanes/rust/Cargo.lock'))), $lock);
        self::assertCount(3, $lock);

        return ['runtime' => 'rust', 'name' => 'fancy-flow', 'version' => $lock[1], 'commit' => $lock[2]];
    }

    private function respondingRuntime(array $answer): ProcessFlowRuntime
    {
        // Exercise the real subprocess JSON boundary with a controlled producer.
        // The native lane test separately runs the actual compiled Rust driver.
        $file = tempnam(storage_path('framework/testing'), 'rust-protocol-');
        $json = json_encode($answer, JSON_THROW_ON_ERROR);
        File::put($file, '<?php if (($argv[1] ?? null) !== "run") { exit(9); } echo '.var_export($json, true).';');
        $this->beforeApplicationDestroyed(static fn () => unlink($file));
        $class = new ReflectionClass(ProcessFlowRuntime::class);
        $runtime = $class->newInstanceWithoutConstructor();
        $class->getConstructor()->invoke($runtime, 'rust', [PHP_BINARY, $file]);

        return $runtime;
    }

    private static function answer(?array $identity): array
    {
        return [
            'ok' => true, 'errors' => [], 'warnings' => [], 'paused' => false, 'paused_detail' => null,
            'outputs' => [], 'unsupported' => [], 'snapshots' => [], 'snapshots_omitted' => 0,
            ...($identity === null ? [] : ['engine_identity' => $identity]),
        ];
    }
}
