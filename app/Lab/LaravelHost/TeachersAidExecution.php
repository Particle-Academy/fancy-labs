<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Gc\SafePaths;
use RuntimeException;

/** Checks original post-return observations, never dependency or import lists. */
final class TeachersAidExecution
{
    private const METHODS = [
        'respond' => ['Agent\\TeachersAid', 'respondTo', 'src/Agent/TeachersAid.php'],
        'tool' => ['Chat\\ToolDefinition', 'run', 'src/Chat/ToolDefinition.php'],
        'apply' => ['Plan\\PlanApplier', 'apply', 'src/Plan/PlanApplier.php'],
        'legacy' => ['Agent\\TurnResult', 'toArray', 'src/Agent/TurnResult.php'],
    ];

    public static function verify(array $live, string $host, array $selected, string $nonce, int $limit): array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $nonce) !== 1 || $limit < 1) {
            throw new RuntimeException('Teachers-aid execution has no valid original nonce or bound.');
        }
        $counts = ['apply' => 0, 'legacy' => 0, 'respond' => 0, 'tool' => 0];
        $observations = ['normal' => $live['normal'] ?? [], 'apply' => $live['apply'] ?? [], 'legacy' => $live['legacy'] ?? []];
        if (isset($live['refused'])) {
            $observations['refused'] = $live['refused'];
        }
        foreach ((array) ($live['unfinished'] ?? []) as $id => $observation) {
            $observations['bad-'.$id] = $observation;
        }
        $records = 0;
        foreach ($observations as $scenario => $observation) {
            $body = json_decode(is_string($observation['body'] ?? null) ? $observation['body'] : '', true);
            $events = $body['execution'] ?? null;
            if (! is_array($events) || ! array_is_list($events) || $events === []) {
                throw new RuntimeException('Teachers-aid needs original method-return witnesses for every action.');
            }
            $toolIndex = 0;
            $returns = 0;
            foreach ($events as $index => $event) {
                $kind = $event['kind'] ?? null;
                if (! is_array($event) || ! is_string($kind) || ! isset(self::METHODS[$kind]) || ++$records > $limit
                    || ($event['index'] ?? null) !== $index || ($event['scenario'] ?? null) !== $scenario
                    || ($event['nonce_sha256'] ?? null) !== hash('sha256', $nonce)) {
                    throw new RuntimeException('Teachers-aid witness is foreign, replayed, malformed or exceeds its bound.');
                }
                [$class, $method, $relative] = self::METHODS[$kind];
                if (($event['class'] ?? null) !== 'ParticleAcademy\\TeachersAid\\'.$class || ($event['method'] ?? null) !== $method) {
                    throw new RuntimeException('Teachers-aid witness names another method.');
                }
                self::file($host, $selected, $relative, $event['file'] ?? null, $event['sha256'] ?? null);
                $expectedKind = $scenario === 'apply' ? 'apply' : ($scenario === 'legacy' ? 'legacy' : 'respond');
                if ($kind === 'tool') {
                    $tool = $body['tool_calls'][$toolIndex++] ?? [];
                    if ($expectedKind !== 'respond' || $returns !== 0 || ($event['name'] ?? null) !== ($tool['name'] ?? null)
                        || ($event['arguments'] ?? null) !== ($tool['arguments'] ?? null) || ! is_string($event['returned'] ?? null)
                        || $event['returned'] !== ($tool['result'] ?? null)
                        || ($event['owner'] ?? null) !== 'ParticleAcademy\\TeachersAid\\Agent\\CourseAuthoringTools') {
                        throw new RuntimeException('Teachers-aid tool witness does not match the original handler return.');
                    }
                    self::file($host, $selected, 'src/Agent/CourseAuthoringTools.php', $event['owner_file'] ?? null, $event['owner_sha256'] ?? null);
                } else {
                    $expected = $body[match ($kind) {
                        'apply' => 'refs', 'legacy' => 'wire', default => 'turn'
                    }] ?? null;
                    if ($kind !== $expectedKind || ++$returns !== 1 || ! is_array($expected) || ($event['returned'] ?? null) !== $expected) {
                        throw new RuntimeException('Teachers-aid method witness does not match the actual returned value.');
                    }
                }
                $counts[$kind]++;
            }
            if ($returns !== 1 || $toolIndex !== count($body['tool_calls'] ?? [])) {
                throw new RuntimeException('Teachers-aid method or tool return inventory is incomplete.');
            }
        }
        if (in_array(0, $counts, true)) {
            throw new RuntimeException('Teachers-aid own execution is incomplete.');
        }

        return ['kinds' => array_keys($counts), 'per_kind' => $counts, 'records' => $records];
    }

    private static function file(string $host, array $selected, string $relative, mixed $file, mixed $hash): void
    {
        $root = $host.'/vendor/particle-academy/teachers-aid';
        $expected = $root.'/'.$relative;
        if (! is_string($file) || ! is_string($hash) || ! is_file($file) || (new SafePaths($root))->contained($file) === null
            || realpath($file) !== realpath($expected) || ($selected['files'][$relative] ?? null) !== $hash || hash_file('sha256', $file) !== $hash) {
            throw new RuntimeException('Teachers-aid executed code outside the selected package or changed bytes.');
        }
    }
}
