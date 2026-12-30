<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\TeachersAidExecution;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class TeachersAidExecutionTest extends TestCase
{
    public static function badWitnesses(): array
    {
        return ['import only' => ['missing'], 'wrong nonce' => ['nonce'], 'wrong source' => ['source'], 'outside handler' => ['handler'],
            'changed return' => ['return'], 'replayed index' => ['index'], 'partial inventory' => ['partial'], 'extra witness' => ['extra']];
    }

    #[DataProvider('badWitnesses')]
    public function test_imports_foreign_or_incomplete_method_returns_never_count(string $defect): void
    {
        [$host, $selected, $live] = $this->fixture();
        try {
            if ($defect === 'missing') {
                $live['normal']['body'] = '{}';
            } elseif ($defect === 'partial') {
                unset($live['legacy']);
            } else {
                $body = json_decode($live['normal']['body'], true);
                if ($defect === 'nonce') {
                    $body['execution'][0]['nonce_sha256'] = str_repeat('0', 64);
                } elseif ($defect === 'source') {
                    $body['execution'][0]['file'] = $host.'/outside.php';
                } elseif ($defect === 'handler') {
                    $body['execution'][0]['owner'] = 'App\\Outside';
                } elseif ($defect === 'return') {
                    $body['execution'][1]['returned'] = ['invented' => true];
                } elseif ($defect === 'index') {
                    $body['execution'][1]['index'] = 0;
                } elseif ($defect === 'extra') {
                    $body['execution'][] = $body['execution'][0];
                }
                $live['normal']['body'] = json_encode($body);
            }
            $this->expectException(RuntimeException::class);
            TeachersAidExecution::verify($live, $host, $selected, str_repeat('a', 64), 512);
        } finally {
            File::deleteDirectory($host);
        }
    }

    public function test_the_original_selected_methods_and_tool_returns_are_all_required(): void
    {
        [$host, $selected, $live] = $this->fixture();
        try {
            $result = TeachersAidExecution::verify($live, $host, $selected, str_repeat('a', 64), 512);
            $this->assertSame(['apply', 'legacy', 'respond', 'tool'], $result['kinds']);
            $this->assertSame(4, $result['records']);
        } finally {
            File::deleteDirectory($host);
        }
    }

    private function fixture(): array
    {
        $host = storage_path('framework/testing/teacher-witness-'.bin2hex(random_bytes(5)));
        $files = [];
        foreach (['Agent/TeachersAid', 'Agent/TurnResult', 'Agent/CourseAuthoringTools', 'Chat/ToolDefinition', 'Plan/PlanApplier'] as $name) {
            $relative = 'src/'.$name.'.php';
            $file = $host.'/vendor/particle-academy/teachers-aid/'.$relative;
            File::ensureDirectoryExists(dirname($file));
            File::put($file, '<?php /* Synthetic method witness bytes; not native execution. */');
            $files[$relative] = hash_file('sha256', $file);
        }
        $witness = static function (string $kind, string $class, string $method, string $file, mixed $value, int $index, string $scenario) use ($host): array {
            $path = $host.'/vendor/particle-academy/teachers-aid/src/'.$file.'.php';

            return ['kind' => $kind, 'class' => 'ParticleAcademy\\TeachersAid\\'.$class, 'method' => $method, 'file' => $path,
                'sha256' => hash_file('sha256', $path), 'returned' => $value, 'index' => $index, 'scenario' => $scenario, 'nonce_sha256' => hash('sha256', str_repeat('a', 64))];
        };
        $tool = $witness('tool', 'Chat\\ToolDefinition', 'run', 'Chat/ToolDefinition', 'proposed', 0, 'normal');
        $tool += ['name' => 'propose_course', 'arguments' => ['title' => 'Fixture'], 'owner' => 'ParticleAcademy\\TeachersAid\\Agent\\CourseAuthoringTools',
            'owner_file' => $host.'/vendor/particle-academy/teachers-aid/src/Agent/CourseAuthoringTools.php', 'owner_sha256' => $files['src/Agent/CourseAuthoringTools.php']];
        $live = [
            'normal' => ['body' => json_encode(['scenario' => 'normal', 'turn' => ['reply' => 'proposed'], 'tool_calls' => [['name' => 'propose_course', 'arguments' => ['title' => 'Fixture'], 'result' => 'proposed']],
                'execution' => [$tool, $witness('respond', 'Agent\\TeachersAid', 'respondTo', 'Agent/TeachersAid', ['reply' => 'proposed'], 1, 'normal')]])],
            'apply' => ['body' => json_encode(['refs' => ['course' => 1], 'execution' => [$witness('apply', 'Plan\\PlanApplier', 'apply', 'Plan/PlanApplier', ['course' => 1], 0, 'apply')]])],
            'legacy' => ['body' => json_encode(['wire' => ['reply' => 'old'], 'execution' => [$witness('legacy', 'Agent\\TurnResult', 'toArray', 'Agent/TurnResult', ['reply' => 'old'], 0, 'legacy')]])],
        ];

        return [$host, ['files' => $files], $live];
    }

    public function test_every_reported_tool_call_needs_its_own_method_return_witness(): void
    {
        [$host, $selected, $live] = $this->fixture();
        try {
            $this->assertSame(4, TeachersAidExecution::verify($live, $host, $selected, str_repeat('a', 64), 512)['records']);
            $body = json_decode($live['normal']['body'], true);
            $body['tool_calls'][] = $body['tool_calls'][0];
            $live['normal']['body'] = json_encode($body);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('tool return inventory is incomplete');
            TeachersAidExecution::verify($live, $host, $selected, str_repeat('a', 64), 512);
        } finally {
            File::deleteDirectory($host);
        }
    }
}
