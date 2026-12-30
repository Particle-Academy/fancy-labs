<?php

declare(strict_types=1);

namespace App\Support;

use ParticleAcademy\TeachersAid\Agent\TeachersAid;
use ParticleAcademy\TeachersAid\Agent\TurnResult;
use ParticleAcademy\TeachersAid\Chat\Message;
use ParticleAcademy\TeachersAid\Chat\ToolDefinition;
use ParticleAcademy\TeachersAid\Contracts\ChatDriver;
use ParticleAcademy\TeachersAid\Plan\ChangePlan;
use ReflectionFunction;

final class ObservedTeacher extends TeachersAid
{
    public function __construct(ChatDriver $driver, private readonly TeacherObservation $observation)
    {
        parent::__construct($driver);
    }

    public function tools(ChangePlan $plan): array
    {
        $this->observation->plan = $plan;

        return array_map(function (ToolDefinition $tool): ToolDefinition {
            return new ToolDefinition($tool->name, $tool->description, $tool->parameters, function (array $arguments) use ($tool): string {
                $value = $tool->run($arguments);
                $handler = new ReflectionFunction($tool->handler);
                $this->observation->returned('tool', ToolDefinition::class, 'run', $value, [
                    'name' => $tool->name, 'arguments' => $arguments, 'owner' => $handler->getClosureScopeClass()?->getName(),
                    'owner_file' => $handler->getFileName(), 'owner_sha256' => hash_file('sha256', $handler->getFileName()),
                ]);
                $this->observation->tools[] = ['name' => $tool->name, 'arguments' => $arguments, 'result' => $value];
                $this->observation->after[] = $this->observation->snapshot();

                return $value;
            });
        }, parent::tools($plan));
    }

    public function respondTo(Message $message, array $history = [], ?ChangePlan $plan = null): TurnResult
    {
        $result = parent::respondTo($message, $history, $plan);
        $this->observation->returned('respond', TeachersAid::class, 'respondTo', $result->toArray());

        return $result;
    }
}
