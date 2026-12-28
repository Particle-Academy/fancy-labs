<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\FmsHttpExecution;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Synthetic witnesses exercise validation only; native parent execution is a separate gate. */
final class FmsHttpExecutionTest extends TestCase
{
    private string $root;

    private array $selected;

    private array $events;

    private string $nonce;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/fms-witness-'.bin2hex(random_bytes(5)));
        $package = $this->root.'/host/vendor/particle-academy/laravel-fms';
        foreach (['src/Services/FeatureManager.php', 'src/Http/Middleware/RequireFeature.php'] as $file) {
            File::ensureDirectoryExists(dirname($package.'/'.$file));
            File::put($package.'/'.$file, '<?php // synthetic unit witness source');
        }
        $this->nonce = str_repeat('d', 64);
        $this->selected = ['commit' => str_repeat('a', 40), 'files' => []];
        foreach (['src/Services/FeatureManager.php', 'src/Http/Middleware/RequireFeature.php'] as $file) {
            $this->selected['files'][$file] = hash_file('sha256', $package.'/'.$file);
        }
        $this->events = [];
        foreach (['canAccess' => true, 'isEntitled' => true, 'canConsume' => true, 'remaining' => 3] as $method => $value) {
            $this->events[] = $this->event('ParticleAcademy\\Fms\\Services\\FeatureManager', $method, 'src/Services/FeatureManager.php', 'one', 'quota-one-0', 'exports', $value);
        }
        foreach (['one' => 200, 'two' => 403] as $subject => $status) {
            $this->events[] = $this->event('ParticleAcademy\\Fms\\Http\\Middleware\\RequireFeature', 'handle', 'src/Http/Middleware/RequireFeature.php', $subject, $subject === 'one' ? 'allow-one' : 'deny-two', 'reports', ['status' => $status]);
        }
    }

    private function event(string $class, string $method, string $file, string $subject, string $action, string $feature, mixed $value): array
    {
        $path = realpath($this->root.'/host/vendor/particle-academy/laravel-fms/'.$file);

        return ['schema' => 'flabs.fms-parent-return.v1', 'index' => count($this->events) + 1, 'nonce_sha256' => hash('sha256', $this->nonce),
            'class' => $class, 'method' => $method, 'file' => $path, 'sha256' => hash_file('sha256', $path),
            'subject' => $subject, 'action' => $action, 'feature' => $feature, 'value' => $value];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_only_verified_parent_methods_from_the_selected_bytes_are_accepted(): void
    {
        $proof = FmsHttpExecution::verify($this->events, $this->root.'/host', $this->selected, $this->nonce, 64);
        $this->assertEqualsCanonicalizing(['canAccess', 'isEntitled', 'canConsume', 'remaining', 'handle'], $proof['methods']);
        $this->assertSame(6, $proof['records']);
    }

    public static function faults(): array
    {
        return ['no own calls' => ['none'], 'wrong run nonce' => ['nonce'], 'startup call' => ['phase'], 'wrong parent class' => ['class'],
            'repeated record index' => ['index'], 'outside package source' => ['path'], 'wrong file fingerprint' => ['hash'],
            'changed installed source' => ['bytes'], 'wrong return type' => ['type'], 'unknown subject' => ['subject'],
            'missing required parent method' => ['missing-method'], 'missing denied middleware call' => ['missing-denial'],
            'invalid bound' => ['bound'], 'record limit exceeded' => ['too-many']];
    }

    #[DataProvider('faults')]
    public function test_foreign_partial_or_unmeasured_witnesses_refuse(string $fault): void
    {
        $events = $this->events;
        $limit = 64;
        if ($fault === 'none') {
            $events = [];
        } elseif ($fault === 'nonce') {
            $events[0]['nonce_sha256'] = str_repeat('b', 64);
        } elseif ($fault === 'phase') {
            $events[0]['schema'] = 'provider-boot';
        } elseif ($fault === 'class') {
            $events[0]['class'] = 'App\\FixtureManager';
        } elseif ($fault === 'index') {
            $events[1]['index'] = 1;
        } elseif ($fault === 'path') {
            File::put($this->root.'/foreign.php', '<?php // foreign');
            $events[0]['file'] = realpath($this->root.'/foreign.php');
            $events[0]['sha256'] = hash_file('sha256', $events[0]['file']);
        } elseif ($fault === 'hash') {
            $events[0]['sha256'] = str_repeat('f', 64);
        } elseif ($fault === 'bytes') {
            File::append($events[0]['file'], ' changed');
        } elseif ($fault === 'type') {
            $events[0]['value'] = 'true';
        } elseif ($fault === 'subject') {
            $events[0]['subject'] = 'unknown';
        } elseif ($fault === 'missing-method') {
            $events = array_values(array_filter($events, static fn (array $event): bool => $event['method'] !== 'canConsume'));
            foreach ($events as $index => &$event) {
                $event['index'] = $index + 1;
            }
            unset($event);
        } elseif ($fault === 'missing-denial') {
            array_pop($events);
        } elseif ($fault === 'bound') {
            $limit = 0;
        } elseif ($fault === 'too-many') {
            $limit = 2;
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('FMS');
        FmsHttpExecution::verify($events, $this->root.'/host', $this->selected, $this->nonce, $limit);
    }
}
