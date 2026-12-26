<?php

declare(strict_types=1);

namespace App\Lab\Overseer\Chat;

use App\Http\Middleware\ActAsTheLabOwner;
use App\Lab\LabOwners;
use Illuminate\Http\Request;

/**
 * Who a chat request is: the lab owner, as a HUMAN actor, and nobody else.
 *
 * The lab has no sign-in; every web request is the owner ({@see ActAsTheLabOwner}).
 * fancy-chat-php takes the actor only from this resolver, never from a request
 * body, and accepts decisions and answers from a human only -- so an agent
 * (the Overseer, or a co-driving MCP client) can never approve on its own.
 * With no owner configured there is no actor, and the routes answer 401.
 */
final class LabChatActor
{
    /** @return array{kind: string, id: string, label?: string}|null */
    public static function resolve(Request $request): ?array
    {
        $user = $request->user();

        return $user === null ? null : ['kind' => 'human', 'id' => 'owner-'.$user->getKey(), 'label' => (string) $user->name];
    }

    /** @return array{kind: string, id: string, label?: string}|null */
    public static function owner(): ?array
    {
        $user = LabOwners::owner();

        return $user === null ? null : ['kind' => 'human', 'id' => 'owner-'.$user->getKey(), 'label' => (string) $user->name];
    }
}
