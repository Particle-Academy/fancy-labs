<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The host's invalidation fact, as fancy-live's AGENTS.md asks: a revision,
 * never the room's state. Broadcast now (no queue), under a literal name, so
 * the client listens for `.room.touched`.
 */
final class RoomTouched implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public readonly int $roomId, public readonly string $revision) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('room.'.$this->roomId)];
    }

    public function broadcastAs(): string
    {
        return 'room.touched';
    }

    /** @return array<string,string> */
    public function broadcastWith(): array
    {
        return ['revision' => $this->revision];
    }
}
