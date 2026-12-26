<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

/** Lane-local compatibility evidence: a verified root completed a native run/write. */
final class NodeRootOperations
{
    private array $completed = [];

    private array $measured = [];

    public function __construct(public readonly int $laneId)
    {
        if ($laneId < 1) {
            throw new \InvalidArgumentException('A Node operation belongs to a real lane.');
        }
    }

    public static function current(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }

    public function record(string $binding, array $root, string $operation): void
    {
        if (! in_array($operation, ['run', 'write'], true) || preg_match('/^[0-9a-f]{64}$/D', $binding) !== 1) {
            throw new \RuntimeException('Invalid completed Node root operation.');
        }
        $this->completed[$binding] = ['schema' => 'node-root-operation-v1', 'binding' => $binding, 'root' => $root,
            'operation' => $operation, 'lane_id' => $this->laneId];
    }

    public function recordFlow(string $binding, array $root, array $used): void
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $binding) !== 1) {
            throw new \RuntimeException('Invalid measured Flow binding.');
        }
        $entry = $this->measured[$binding] ?? ['root' => $root, 'used' => []];
        if ($entry['root'] !== $root) {
            throw new \RuntimeException('The measured Flow root changed in one lane.');
        }
        foreach ($used as $package) {
            $name = $package['name'];
            if (isset($entry['used'][$name]) && $entry['used'][$name] !== $package) {
                throw new \RuntimeException('An executed Flow dependency changed in one lane.');
            }
            $entry['used'][$name] = $package;
        }
        $this->measured[$binding] = $entry;
    }

    public function apply(array $stack): array
    {
        foreach (['engine', 'writer'] as $key) {
            if (($stack[$key]['provenance'] ?? null) === 'flow-v8-executed') {
                $part = &$stack[$key];
                $binding = $part['root_binding'] ?? null;
                $entry = is_string($binding) ? ($this->measured[$binding] ?? null) : null;
                $used = $part['used_packages'] ?? null;
                $valid = $entry !== null && is_array($used) && $used !== []
                    && array_intersect_key($part, array_flip(['repo', 'ecosystem', 'name', 'version', 'reference'])) === $entry['root'];
                foreach (is_array($used) ? $used : [] as $package) {
                    if (! is_array($package) || ! is_string($package['name'] ?? null)
                        || ($entry['used'][$package['name']] ?? null) !== $package) {
                        $valid = false;
                    }
                }
                $part['lane_id'] = $this->laneId;
                if (! $valid) {
                    $part['provenance'] = 'flow-attempt-unmeasured';
                    $part['used_packages'] = [];
                    $part['measurement'] = ['schema' => 'v8-functions-v2', 'state' => 'fault', 'reason' => 'No matching measurement belongs to this lane.'];
                }
                unset($part);

                continue;
            }
            if (($stack[$key]['provenance'] ?? null) !== 'root-probe') {
                continue;
            }
            // Never accept a completion already present in a pending probe.
            unset($stack[$key]['root_execution']);
            $stack[$key]['lane_id'] = $this->laneId;
            $binding = $stack[$key]['root_binding'] ?? null;
            $entry = is_string($binding) ? ($this->completed[$binding] ?? null) : null;
            if ($entry !== null && ($stack[$key]['used_packages'] ?? null) === [$entry['root']]) {
                $stack[$key]['root_execution'] = $entry;
            }
        }

        return $stack;
    }
}
