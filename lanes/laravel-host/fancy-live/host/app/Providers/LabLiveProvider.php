<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\RoomTouched;
use App\Models\LabRoom;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The half of fancy-live a consumer writes, as AGENTS.md tells them to: the
 * package adds no routes and no allow-all policy, so the host
 *
 * - mounts the channel-auth route itself, behind auth and throttle middleware
 *   and NOT exempt from CSRF;
 * - writes a channel policy per channel: a private room only its owner may
 *   join, and a presence lobby that returns host-approved metadata;
 * - broadcasts a revision, not state (RoomTouched carries the revision only).
 *
 * The lab's own routes under /lab-live are the host's application: a public
 * room list (the fixture's visibility probe), a cookie primer, and the action
 * that broadcasts. BROADCAST_CONNECTION=fancy-live and the FANCY_LIVE_* values
 * come from the run's environment.
 */
class LabLiveProvider extends ServiceProvider
{
    public function boot(): void
    {
        Broadcast::routes(['middleware' => ['web', 'auth', 'throttle:60,1']]);

        Broadcast::channel('room.{roomId}', static fn (User $user, string $roomId): bool => LabRoom::query()
            ->whereKey((int) $roomId)->where('owner_id', $user->getKey())->exists());

        Broadcast::channel('lobby.{roomId}', static function (User $user, string $roomId): array|false {
            $owns = LabRoom::query()->whereKey((int) $roomId)->where('owner_id', $user->getKey())->exists();

            // Host-approved metadata only: never the email, never a secret.
            return $owns ? ['name' => $user->name] : false;
        });

        Route::middleware('web')->group(static function (): void {
            Route::get('/lab-live/rooms', static fn () => response()->json([
                'rooms' => LabRoom::query()->orderBy('id')->get(['id', 'name', 'owner_id']),
            ]));
            Route::get('/lab-live/csrf', static fn () => response()->noContent());

            Route::middleware('auth')->post('/lab-live/rooms/{room}/touch', static function (Request $request, LabRoom $room) {
                abort_unless($room->owner_id === $request->user()->getKey(), 403);
                broadcast(new RoomTouched($room->getKey(), (string) $request->input('revision')))->toOthers();

                return response()->json(['touched' => $room->getKey()], 202);
            });
        });
    }
}
