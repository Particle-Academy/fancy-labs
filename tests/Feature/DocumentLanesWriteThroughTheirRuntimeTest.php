<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocTools;
use App\Lab\Lanes\DocRuntime;
use App\Lab\Lanes\ProcessDocRuntime;
use RuntimeException;
use Tests\TestCase;

/**
 * A Documents lane writes, and reads back, through its own runtime.
 *
 * ## What is pinned
 *
 * - The Node lane hands the agent the NODE package's schema and writes with the
 *   Node writer; the file it produces is read back by the Node reader.
 * - A document that fails validation is an ANSWER (errors), not a crash; a writer
 *   that crashes is an exception, never an empty list that reads as "valid".
 * - The agent's `write_<kind>` tool goes through whatever runtime the lane names.
 */
final class DocumentLanesWriteThroughTheirRuntimeTest extends TestCase
{
    private const WORKBOOK = [
        'sheets' => [[
            'name' => 'Q3',
            'columns' => [['header' => 'Region', 'type' => 'string'], ['header' => 'Revenue', 'type' => 'number']],
            'rows' => [['North', 1250000.5], ['South', 980400.25]],
        ]],
    ];

    public function test_the_node_lane_writes_and_reads_back_with_the_node_ports(): void
    {
        $this->assertRuntimeRoundTrips(ProcessDocRuntime::node(), '@particle-academy/holy-sheet');
    }

    public function test_the_python_lane_writes_and_reads_back_with_the_python_ports(): void
    {
        if (! is_file(ProcessDocRuntime::venvPython((string) config('lab.lanes.python_venv')))) {
            // Said, not silent: the lane itself is refused at launch for the
            // same reason, and the suite names what would make this run.
            $this->markTestSkipped('The Python lanes virtualenv is not installed here; run `php artisan lab:lanes-install`.');
        }

        $this->assertRuntimeRoundTrips(ProcessDocRuntime::python(), 'fancy-holy-sheet');
    }

    public function test_a_crashed_writer_is_an_exception_not_an_empty_answer(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('could not validate');

        // An unknown kind makes the script exit 1. Reading that as `[]` would
        // report a document valid that no writer ever looked at.
        ProcessDocRuntime::node()->validate('not-a-kind', ['anything' => true]);
    }

    public function test_the_write_tool_goes_through_the_lanes_runtime(): void
    {
        $dir = storage_path('framework/testing/lane-tools-'.bin2hex(random_bytes(3)));
        $artifacts = new Artifacts($dir);
        $tools = new DocTools($artifacts, ProcessDocRuntime::node());

        $describe = $tools->describeFor(DocTools::KIND_WORKBOOK);
        $this->assertStringContainsString('@particle-academy/holy-sheet', $describe->description());

        $receipt = json_decode((string) $tools->forKind(DocTools::KIND_WORKBOOK)[0]->handle(schema: self::WORKBOOK), true);

        $this->assertTrue($receipt['written'], json_encode($receipt));
        $this->assertSame(1, $artifacts->count());
        $this->assertFileExists($artifacts->latest()['path']);

        // Rejected documents come back as errors the agent can act on.
        $rejected = json_decode((string) $tools->forKind(DocTools::KIND_WORKBOOK)[0]->handle(schema: ['sheets' => 'nope']), true);
        $this->assertFalse($rejected['written']);
        $this->assertNotEmpty($rejected['errors']);
        $this->assertSame(1, $artifacts->count(), 'A rejected document must not be recorded as written.');
    }

    private function assertRuntimeRoundTrips(DocRuntime $runtime, string $package): void
    {
        $this->assertSame($package, $runtime->package(DocTools::KIND_WORKBOOK)['name']);
        $this->assertNotNull($runtime->package(DocTools::KIND_WORKBOOK)['version']);
        $this->assertNotEmpty($runtime->schema(DocTools::KIND_WORKBOOK));

        $this->assertSame([], $runtime->validate(DocTools::KIND_WORKBOOK, self::WORKBOOK));
        $this->assertNotEmpty($runtime->validate(DocTools::KIND_WORKBOOK, ['sheets' => 'nope']));

        $path = storage_path('framework/testing/'.$runtime->name().'-'.bin2hex(random_bytes(3)).'.xlsx');
        @mkdir(dirname($path), 0o775, true);

        $this->assertSame([], $runtime->write(DocTools::KIND_WORKBOOK, self::WORKBOOK, $path));
        $this->assertFileExists($path);

        $read = $runtime->read(DocTools::KIND_WORKBOOK, $path);
        $this->assertSame('Q3', $read['sheets'][0]['name'] ?? null);
        $this->assertSame('North', $read['sheets'][0]['cells']['A2']['value'] ?? null);

        @unlink($path);
    }
}
