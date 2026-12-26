<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Lab\LabOwners;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every web request to the lab IS the owner (owner, 2026-11-07): "this is local
 * only. we don't need user auth at all. assume all web interaction is the user
 * (me)".
 *
 * So there is no sign-in on the lab. This resolves the actor to the owner for
 * the request -- in memory, on the `web` guard, without writing a session -- so
 * code that asks "who did this" (the approver on an approval, the live channel's
 * user) still gets a real person. It replaces whatever the session holds: on
 * the lab there is one actor, not "whoever last signed in".
 *
 * Applied to the lab's routes. Cross-site request protection (the `web`
 * group) still applies. A session removed from the owner list is refused.
 *
 * With no owner configured (COUNCIL_OWNERS empty, or naming a service account)
 * the request stays a guest, and approving says so instead of recording nobody.
 */
final class ActAsTheLabOwner
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $sessionUser = $guard->user();
        $owners = array_map(static fn (mixed $value): string => strtolower(trim((string) $value)), (array) config('council.owners', []));
        $removed = $sessionUser !== null && ! in_array(strtolower(trim((string) $sessionUser->email)), $owners, true);
        $owner = $removed ? null : LabOwners::owner();

        if ($owner !== null) {
            $guard->setUser($owner);
        } else {
            // Clear only this device's stale session, never another device or
            // a credential's remember token. Missing/removed owners stay guests.
            $guard->logoutCurrentDevice();
        }
        $request->setUserResolver(static fn (?string $guard = null) => $owner);

        return $next($request);
    }
}
