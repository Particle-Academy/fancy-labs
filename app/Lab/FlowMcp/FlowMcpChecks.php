<?php

declare(strict_types=1);

namespace App\Lab\FlowMcp;

use App\Lab\LaravelHost\StepBook;

/** The verdict is computed here from raw wire replies, never from driver pass flags. */
final class FlowMcpChecks
{
    public const STEPS = ['transport', 'author', 'raw-seed', 'wrapped-seed', 'round-trip', 'negative-controls'];

    public static function evaluate(array $capture, int $exit): array
    {
        $book = new StepBook(self::STEPS, []);
        $tool = static function (string $label) use ($capture): array {
            $result = $capture['exchanges'][$label]['response']['result'] ?? [];
            $text = $result['content'][0]['text'] ?? null;
            $json = is_string($text) ? json_decode($text, true) : null;

            return ['json' => is_array($json) ? $json : [], 'error' => $result['isError'] ?? false,
                'present' => ($result['content'][0]['type'] ?? null) === 'text' && is_array($json)];
        };
        $book->look('transport');
        foreach (['schema' => 'flabs.flow-mcp-node.v1', 'protocol' => '2025-11-25', 'server_exit' => 0, 'server_stopped' => true, 'network_attempts' => [], 'errors' => []] as $key => $want) {
            $book->is('transport', $key, $capture[$key] ?? null, $want, 'complete finite stdio evidence with no network calls is required');
        }
        $book->is('transport', 'driver exit', $exit, 0, 'a partial driver is never a pass');
        $required = ['create_workflow', 'list_workflows', 'get_workflow', 'delete_workflow', 'add_node', 'remove_node', 'configure_node', 'connect_nodes', 'remove_edge', 'list_node_kinds', 'describe_node_kind', 'validate_workflow', 'export_workflow', 'import_workflow', 'run_workflow'];
        $book->is('transport', 'tool surface', array_values(array_diff($required, (array) ($capture['tools'] ?? []))), [], 'the consumer must discover the documented authoring tools');

        foreach (['create', 'validate', 'raw-seed', 'wrapped-seed', 'export', 'import', 'source-readback', 'readback', 'export-copy', 'delete'] as $label) {
            $step = match ($label) {
                'raw-seed', 'wrapped-seed' => $label,
                'export', 'import', 'source-readback', 'readback', 'export-copy', 'delete' => 'round-trip',
                default => 'author',
            };
            $book->look($step);
            $reply = $tool($label);
            $book->is($step, $label.' text', $reply['present'], true, 'the MCP tool must answer with a JSON text payload');
            $book->is($step, $label.' refused', $reply['error'], false, 'the valid authoring scenario must succeed');
        }
        $book->is('author', 'created id', $tool('create')['json']['workflow_id'] ?? null, 'contract', 'read back the explicit workflow id');
        $book->is('author', 'validation', $tool('validate')['json']['ok'] ?? null, true, 'the assembled trigger and transform must validate');
        $book->is('author', 'validation errors', array_values(array_filter($tool('validate')['json']['issues'] ?? [['level' => 'error']], static fn ($i) => ($i['level'] ?? null) === 'error')), [], 'a validation error cannot be ignored');
        $raw = $tool('raw-seed')['json'];
        $book->is('raw-seed', 'run outcome', $raw['ok'] ?? null, true, 'the real engine must execute');
        $book->is('raw-seed', 'transformed field', $raw['outputs']['pick'] ?? null, 'REQ-42', 'read {{ in.id }} from real unwrapped fields');
        $book->is('raw-seed', 'warnings', $raw['warnings'] ?? [], [], 'correct seeds do not draw a warning');
        $warnings = $tool('wrapped-seed')['json']['warnings'] ?? [];
        $book->is('wrapped-seed', 'warning count', count($warnings), 1, 'one wrapped trigger seed must draw one warning');
        $book->is('wrapped-seed', 'warning names seed', is_string($warnings[0] ?? null) && str_contains($warnings[0], 'hook') && str_contains($warnings[0], 'wrapped in'), true, 'the warning explains the incorrect port wrapper');

        $document = $tool('export')['json']['workflow'] ?? [];
        $graph = $document['graph'] ?? [];
        $book->is('round-trip', 'schema version', $document['version'] ?? null, 1, 'export the portable document');
        $book->is('round-trip', 'node ids', array_column($graph['nodes'] ?? [], 'id'), ['hook', 'pick'], 'the complete built workflow is exported');
        $book->is('round-trip', 'edge sources', array_column($graph['edges'] ?? [], 'source'), ['hook'], 'the trigger stays connected');
        $book->is('round-trip', 'edge targets', array_column($graph['edges'] ?? [], 'target'), ['pick'], 'the transform stays connected');
        $book->is('round-trip', 'imported id', $tool('import')['json']['workflow_id'] ?? null, 'copy', 'import creates a separate draft');
        $book->is('round-trip', 'read back node ids', array_column($tool('readback')['json']['graph']['nodes'] ?? [], 'id'), ['hook', 'pick'], 'the authoring draft contains both imported nodes');
        $book->is('round-trip', 'portable readback', $tool('export-copy')['json']['workflow'] ?? null, $document, 'export every node, config, port and edge unchanged after import');
        $book->is('round-trip', 'deleted id', $tool('delete')['json']['deleted'] ?? null, 'copy', 'delete only the imported copy');

        $book->look('negative-controls');
        foreach (['unknown-kind', 'bad-edge', 'missing-workflow', 'invalid-run', 'deleted-readback'] as $label) {
            $reply = $tool($label);
            $book->is('negative-controls', $label.' present', $reply['present'], true, 'a missing negative observation is a failure');
            $book->is('negative-controls', $label.' refused', $reply['error'], true, 'invalid requests must be refused by the real tool');
            $book->is('negative-controls', $label.' reason', is_string($reply['json']['error'] ?? null) && $reply['json']['error'] !== '', true, 'refusal must name the problem');
        }

        return $book->result((array) ($capture['errors'] ?? []));
    }
}
