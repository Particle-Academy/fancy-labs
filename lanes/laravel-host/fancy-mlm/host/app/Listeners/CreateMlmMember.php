<?php

declare(strict_types=1);

namespace App\Listeners;

use FancyMlm\Laravel\Models\Member;
use Illuminate\Auth\Events\Registered;

/**
 * Every user who registers becomes a network member, with no sponsor yet:
 * attribution sets it once, after sign-in, from the visitor's referral scans.
 */
final class CreateMlmMember
{
    public function handle(Registered $event): void
    {
        Member::query()->firstOrCreate(['user_id' => $event->user->getAuthIdentifier()], ['tier' => 'default', 'active' => true]);
    }
}
