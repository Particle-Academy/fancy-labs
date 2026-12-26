<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

final class PythonBehaviourRuntimeTest extends TestCase
{
    public function test_real_python_collector_contract(): void
    {
        $result = Process::path(base_path())->timeout(60)->run([(string) config('lab.lanes.python'), '-I', '-B', base_path('tests/python/test_behaviour_coverage.py')]);
        $this->assertSame(0, $result->exitCode(), $result->output().$result->errorOutput());
        $this->assertStringContainsString('Ran 15 tests', $result->errorOutput());
    }
}
