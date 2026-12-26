<?php

declare(strict_types=1);

namespace LabAgentFlo;

use AgentFlo\FloScope;
use AgentFlo\Store\FlowRecord;
use AgentFlo\Store\FlowStore;

/** Transparent observer: successful real writes only, never a replacement store. */
final class MeasuredFlowStore implements FlowStore
{
    public function __construct(public readonly FlowStore $source, private readonly EffectLedger $effects) {}

    public function list(FloScope $scope, ?string $cursor = null, int $limit = 50): array
    {
        return $this->source->list($scope, $cursor, $limit);
    }

    public function find(FloScope $scope, string $id): ?FlowRecord
    {
        return $this->source->find($scope, $id);
    }

    public function create(FloScope $scope, array $schema): FlowRecord
    {
        $result = $this->source->create($scope, $schema);
        $this->effects->wrote('create');

        return $result;
    }

    public function save(FloScope $scope, string $id, array $schema, string $basedOn): FlowRecord
    {
        $result = $this->source->save($scope, $id, $schema, $basedOn);
        $this->effects->wrote('save');

        return $result;
    }

    public function capabilities(): array
    {
        return $this->source->capabilities();
    }
}
