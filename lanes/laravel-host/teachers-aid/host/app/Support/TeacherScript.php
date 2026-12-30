<?php

declare(strict_types=1);

namespace App\Support;

use ParticleAcademy\TeachersAid\Chat\ChatResponse;
use ParticleAcademy\TeachersAid\Chat\ToolCall;
use ParticleAcademy\TeachersAid\Contracts\ChatDriver;
use RuntimeException;

final class TeacherScript implements ChatDriver
{
    public int $calls = 0;

    public function __construct(private readonly TeacherObservation $observation, private readonly ?string $badReason = null) {}

    public function nativeMimeTypes(): array
    {
        return [];
    }

    public function send(array $messages, array $tools = []): ChatResponse
    {
        $this->observation->before[] = $this->observation->snapshot();
        $this->calls++;
        if ($this->calls > 3) {
            throw new RuntimeException('The scripted fixture exceeded its three responses.');
        }
        $normal = $this->observation->scenario === 'normal';
        if ($this->calls === 1) {
            return new ChatResponse('', [new ToolCall('call-1', 'propose_course', [
                'title' => $normal ? 'Normal reviewed course' : 'Pending course', 'ref' => $normal ? 'normal-course' : 'pending-course',
            ])], 'tool-calls');
        }
        if ($this->calls === 2 && $this->observation->scenario === 'refused') {
            return new ChatResponse('', [new ToolCall('call-2', 'propose_create', ['entity' => 'outside', 'attributes' => ['title' => 'Must be refused']])], 'tool-calls');
        }
        if ($this->calls === 2 && $this->badReason !== null) {
            // Positional metadata also works on 0.3.0: it ignores the extra argument.
            // That control must reach the engine and fail behavior, not construction.
            return new ChatResponse('Partial provider reply.', [new ToolCall('call-2', 'propose_course', ['title' => 'Must not execute', 'ref' => 'blocked-course'])], $this->badReason);
        }

        return new ChatResponse('Ready for review.', [], 'stop');
    }
}
