<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Lanes\FlowRuntime;
use LogicException;
use Throwable;

final class SequencedFlowRuntime implements FlowRuntime
{
    public int $calls = 0;

    public function __construct(private array $results) {}

    public function name(): string
    {
        return 'node';
    }

    public function package(): array
    {
        return [];
    }

    public function executableKinds(): ?array
    {
        return null;
    }

    public function run(array $schema, array $initialInputs): array
    {
        $this->calls++;
        $next = array_shift($this->results);
        if ($next instanceof Throwable) {
            throw $next;
        }
        if (! is_array($next)) {
            throw new LogicException('Unexpected extra Flow runtime call.');
        }

        return $next;
    }

    public static function root(string $reference = 'a'): array
    {
        return ['repo' => 'fancy-flow', 'ecosystem' => 'npm', 'name' => '@particle-academy/fancy-flow',
            'version' => '1.0.0', 'reference' => str_repeat($reference, 40)];
    }

    public static function measured(string $marker = 'one'): array
    {
        $root = self::root();

        return self::answer() + ['engine_evidence' => $root + ['provenance' => 'flow-v8-executed',
            'used_packages' => [$root], 'measurement' => ['schema' => 'v8-functions-v2', 'phase' => 'graph',
                'files' => 1, 'packages' => [$root['name']], 'sources' => [['path' => $marker, 'functions' => [['name' => 'run', 'count' => 1]]]]]]];
    }

    public static function answer(): array
    {
        return ['ok' => true, 'errors' => [], 'warnings' => [], 'paused' => false, 'paused_detail' => null,
            'outputs' => ['answer' => 42], 'unsupported' => [], 'snapshots' => [], 'snapshots_omitted' => 0];
    }
}
