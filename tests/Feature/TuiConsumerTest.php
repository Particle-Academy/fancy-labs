<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\CertifiedPackages;
use App\Lab\Certify\LabCertification;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tui\TuiChecks;
use App\Lab\Tui\TuiRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TuiConsumerTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_tui_is_an_installable_packed_consumer_candidate(): void
    {
        $this->assertSame(['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-tui', 'repo' => 'fancy-tui'], (new CandidateInstaller)->resolve('fancy-tui'));
        $this->assertSame('writer', CertifiedPackages::find('fancy-tui')['role']);
        $tests = new LabTests;
        $test = $tests->findBySlug(TuiRunner::REFERENCE);
        $this->assertNotNull($test);
        $this->assertSame('awaiting_approval', $test['status']);
        $lanes = (new TestLanes)->forTest($test['id']);
        $this->assertCount(1, $lanes);
        $this->assertSame(['php', 'reference', null, TuiRunner::REFERENCE], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        $this->assertContains(TuiRunner::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $tests->approveAsAgent($test['id'], 'consumer-review', 'Zero-paid real terminal consumer');
        $plan = (new LabCertification)->plan('fancy-tui');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'));
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
    }

    public function test_the_named_terminal_reference_admits_no_model_or_other_runtime(): void
    {
        $definition = ['lab' => 'sites', 'kind' => TuiRunner::KIND, 'slug' => TuiRunner::REFERENCE];
        $lane = ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => TuiRunner::REFERENCE];
        $this->assertSame([], LaneCatalog::errors($lane, $definition));
        foreach ([['runtime' => 'node'], ['builder' => 'model'], ['model' => 'provider-model'], ['reference' => 'other']] as $change) {
            $this->assertNotEmpty(LaneCatalog::errors(array_replace($lane, $change), $definition));
        }
    }

    public function test_a_disabled_deadline_refuses_before_starting_any_terminal(): void
    {
        $directory = storage_path('framework/testing/tui-deadline-'.bin2hex(random_bytes(5)));
        config(['lab.tui.total_timeout_ms' => 0]);
        try {
            $caught = null;
            try {
                (new TuiRunner)->execute([], $directory);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('bound', $caught->getMessage());
            $this->assertFileDoesNotExist($directory.'/tui-job.json');
        } finally {
            (new SafePaths(dirname($directory)))->delete($directory);
        }
    }

    public function test_an_original_partial_job_is_preserved(): void
    {
        $directory = storage_path('framework/testing/tui-preserved-'.bin2hex(random_bytes(5)));
        mkdir($directory, recursive: true);
        file_put_contents($directory.'/tui-job.json', 'original');
        try {
            $caught = null;
            try {
                (new TuiRunner)->execute([], $directory);
            } catch (\RuntimeException $error) {
                $caught = $error;
            }
            $this->assertInstanceOf(\RuntimeException::class, $caught);
            $this->assertStringContainsString('preserved', $caught->getMessage());
            $this->assertSame('original', file_get_contents($directory.'/tui-job.json'));
        } finally {
            (new SafePaths(dirname($directory)))->delete($directory);
        }
    }

    public function test_observed_keyboard_output_and_real_mcp_replies_pass(): void
    {
        $this->assertSame([], TuiChecks::evaluate(self::good(), 0)['failures']);
        $this->assertNotEmpty(TuiChecks::evaluate([], 0)['failures']);
        $this->assertNotEmpty(TuiChecks::evaluate(self::good(), 1)['failures']);
    }

    public function test_terminal_resets_and_line_breaks_do_not_change_the_foreground_color(): void
    {
        $capture = self::good();
        $capture['output']['default'] = "\x1b[36m\r\n[one] [two]\x1b[m";
        $capture['output']['custom'] = "\x1b[1;35m[one] [two]\x1b[0m";
        $this->assertSame([], TuiChecks::evaluate($capture, 0)['failures']);
    }

    public function test_color_numbers_in_backgrounds_rgb_values_or_hidden_control_strings_do_not_count(): void
    {
        foreach (["\x1b[46m[one]\x1b[m", "\x1b[38;2;36;36;36m[one]\x1b[m", "\x1b]0;\x1b[36m[one]\x07", "\x1b[36m[on\x1b[39me]", "\x1b[36m[o\x1b[Hne]"] as $bytes) {
            $capture = self::good();
            $capture['output']['default'] = $bytes.' [two]';
            $this->assertNotEmpty(TuiChecks::evaluate($capture, 0)['failures']);
        }
    }

    public static function defects(): array
    {
        return [
            'fake terminal' => [['terminal', 'stdin_tty'], false],
            'fake output terminal' => [['terminal', 'stdout_tty'], false],
            'lost newline' => [['exchanges', 'typed', 'response', 'result', 'content', 0, 'text'], '{"id":"compose","kind":"multiline-input","state":{"value":"alphabeta"}}'],
            'dropped submit' => [['exchanges', 'pills', 'response', 'result', 'content', 0, 'text'], '{"id":"host","kind":"fixture-host","state":{"submits":[],"tags":["one","two"]}}'],
            'tags ignored' => [['exchanges', 'pills', 'response', 'result', 'content', 0, 'text'], '{"id":"host","kind":"fixture-host","state":{"submits":["alpha\\nbeta"],"tags":[]}}'],
            'committed output replayed' => [['output', 'all'], 'COMMIT_1 COMMIT_1 COMMIT_2'],
            'committed output missing' => [['output', 'all'], 'COMMIT_2'],
            'wrong default color' => [['output', 'default'], "\x1b[35m[one]\x1b[39m [two]"],
            'theme ignored' => [['output', 'custom'], "\x1b[36m[one]\x1b[39m [two]"],
            'mcp set not executed' => [['exchanges', 'set', 'response', 'result', 'content', 0, 'text'], '{"executed":false}'],
            'mcp set wrong value' => [['exchanges', 'bridge-read', 'response', 'result', 'content', 0, 'text'], '{"id":"compose","kind":"multiline-input","state":{"value":"other"}}'],
            'mcp submit not executed' => [['exchanges', 'submit', 'response', 'result', 'content', 0, 'text'], '{"executed":false}'],
            'bridge submission lost' => [['exchanges', 'final', 'response', 'result', 'content', 0, 'text'], '{"id":"host","kind":"fixture-host","state":{"submits":["alpha\\nbeta"],"tags":["one","two"]}}'],
            'unknown surface accepted' => [['exchanges', 'unknown-surface', 'response', 'result', 'isError'], false],
            'unknown action accepted' => [['exchanges', 'unknown-action', 'response', 'result', 'isError'], false],
            'observe action executed' => [['exchanges', 'observe-action', 'response', 'result', 'isError'], false],
            'observe callback ran despite refusal' => [['exchanges', 'final', 'response', 'result', 'content', 0, 'text'], json_encode(['id' => 'host', 'kind' => 'fixture-host', 'state' => ['submits' => ["alpha\nbeta", 'bridge-value'], 'tags' => ['one', 'two'], 'forbidden_calls' => 1]], JSON_THROW_ON_ERROR)],
            'Pillbox never focused' => [['exchanges', 'pills', 'response', 'result', 'content', 0, 'text'], json_encode(['id' => 'host', 'kind' => 'fixture-host', 'state' => ['submits' => ["alpha\nbeta"], 'tags' => ['one', 'two'], 'focus' => 'compose']], JSON_THROW_ON_ERROR)],
            'MCP initialization not acknowledged' => [['client_notifications'], []],
            'child not stopped' => [['cleanup', 'child_stopped'], false],
            'helper not stopped' => [['cleanup', 'remaining_owned'], [456]],
            'bridge not closed' => [['cleanup', 'bridge_closed'], false],
            'partial child' => [['child_exit'], 1],
        ];
    }

    #[DataProvider('defects')]
    public function test_each_missing_or_wrong_observation_fails(array $path, mixed $value): void
    {
        $capture = self::good();
        $at = &$capture;
        foreach ($path as $key) {
            $at = &$at[$key];
        }
        $at = $value;
        $this->assertNotEmpty(TuiChecks::evaluate($capture, 0)['failures']);
    }

    public static function good(): array
    {
        $id = 0;
        $rpc = static function (string $method, array $params, array $result) use (&$id): array {
            $number = ++$id;

            return ['request' => ['jsonrpc' => '2.0', 'id' => $number, 'method' => $method, 'params' => $params], 'response' => ['jsonrpc' => '2.0', 'id' => $number, 'result' => $result]];
        };
        $tool = static fn (string $name, array $args, mixed $value, bool $error = false): array => $rpc('tools/call', ['name' => $name, 'arguments' => $args], ['isError' => $error, 'content' => [['type' => 'text', 'text' => json_encode($value, JSON_THROW_ON_ERROR)]]]);
        $read = static fn (string $surface, string $kind, array $state): array => $tool('tui_surface_read', ['id' => $surface], ['id' => $surface, 'kind' => $kind, 'state' => $state]);

        return ['schema' => 'flabs.tui-consumer.v1', 'errors' => [], 'child_exit' => 0,
            'client_notifications' => [['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => []]],
            'terminal' => ['stdin_tty' => true, 'stdout_tty' => true, 'cols' => 90, 'rows' => 30],
            'cleanup' => ['child_stopped' => true, 'remaining_owned' => [], 'bridge_closed' => true],
            'output' => ['default' => "\x1b[36m[one]\x1b[39m [two]", 'custom' => "\x1b[35m[one]\x1b[39m [two]", 'all' => 'COMMIT_1 alpha beta COMMIT_2 bridge-value'],
            'exchanges' => [
                'initialize' => $rpc('initialize', ['protocolVersion' => '2025-11-25'], ['protocolVersion' => '2025-11-25']),
                'tools' => $rpc('tools/list', [], ['tools' => array_map(static fn ($name) => ['name' => $name], ['tui_surfaces_list', 'tui_surface_read', 'tui_action_invoke'])]),
                'surfaces' => $tool('tui_surfaces_list', [], [['id' => 'compose', 'kind' => 'multiline-input'], ['id' => 'tags:add', 'kind' => 'input'], ['id' => 'host', 'kind' => 'fixture-host']]),
                'typed' => $read('compose', 'multiline-input', ['value' => "alpha\nbeta"]),
                'pills' => $read('host', 'fixture-host', ['submits' => ["alpha\nbeta"], 'tags' => ['one', 'two'], 'focus' => 'tags:add']),
                'set' => $tool('tui_action_invoke', ['surfaceId' => 'compose', 'command' => 'set', 'input' => ['value' => 'bridge-value']], ['executed' => true]),
                'bridge-read' => $read('compose', 'multiline-input', ['value' => 'bridge-value']),
                'submit' => $tool('tui_action_invoke', ['surfaceId' => 'compose', 'command' => 'submit'], ['executed' => true]),
                'final' => $read('host', 'fixture-host', ['submits' => ["alpha\nbeta", 'bridge-value'], 'tags' => ['one', 'two'], 'forbidden_calls' => 0]),
                'unknown-surface' => $tool('tui_surface_read', ['id' => 'missing'], 'Unknown TUI surface', true),
                'unknown-action' => $tool('tui_action_invoke', ['surfaceId' => 'compose', 'command' => 'missing'], 'Unknown command', true),
                'observe-action' => $tool('tui_action_invoke', ['surfaceId' => 'host', 'command' => 'observe'], 'Action is observe', true),
            ]];
    }
}
