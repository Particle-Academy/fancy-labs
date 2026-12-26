<?php

declare(strict_types=1);

use App\Http\Middleware\ActAsTheLabOwner;

/*
 * fancy-chat-php, as flabs runs it: the Overseer's conversation.
 *
 * Copied from the package's config and changed where marked FLABS; the rest is
 * the package's defaults. Every limit is an app setting. The defaults are safe;
 * measure your own ceilings before raising them.
 */
return [
    /* Mount the routes. Off, the host mounts them itself (see routes/fancy-chat.php). */
    'routes' => true,
    // FLABS: under /lab like every other lab route, acting as the owner (the
    // lab has no sign-in), with the web group's CSRF check intact.
    'prefix' => 'lab/chat',
    'middleware' => ['web', ActAsTheLabOwner::class],

    /* `database` (durable, shared between processes) or `memory` (one process). */
    'store' => 'database',
    'connection' => null,

    /* The actor a backend's events carry when it names none. */
    // FLABS: the actor the Overseer's events carry.
    'agent' => ['id' => 'overseer'],

    'retention' => [
        /* Events kept per thread; older ones fold into a checkpoint. A client resuming before it gets thread.reset. */
        'events' => 10000,
    ],

    'poll' => [
        // FLABS: no long hold. Genie serves flabs through ONE php-cgi worker, so
        // a held poll is a lab that answers nothing else while it waits. The
        // flyout polls on the lab's backoff budget instead (pollBudget.ts).
        'wait_ms' => 0,
        'max_wait_ms' => 0,
        'interval_ms' => 250,
        'limit' => 500,
    ],

    'sse' => [
        'heartbeat_ms' => 15000,
        // FLABS: SSE would hold the one worker too. The flyout never opens it;
        // this caps whatever does.
        'max_duration_ms' => 1000,
        'interval_ms' => 250,
        'retry_ms' => 2000,
    ],

    'limits' => [
        'event_bytes' => 262144,
        'part_bytes' => 65536,
        'part_depth' => 3,
        'parts_per_message' => 64,
        'queue_length' => 20,
    ],

    'reaper' => [
        /* A thread with no event for this long has its unsettled turns settled as failed/stalled. */
        'timeout_ms' => 600000,
        /* Parked turns wait on a human, who may take hours. Off by default. */
        'include_parked' => false,
    ],

    'cancel' => [
        /* How long a backend may take to confirm a stop or interrupt. */
        'confirm_wait_ms' => 2000,
    ],

    /*
     * Typed approval: a human typing an exact phrase while an approval is the
     * one actionable item takes the same decide path as the button. OPT-IN per
     * app, and no phrases until you set them (FancyChat\Contract\TypedApproval::ENGLISH
     * is there to opt into). Matching is deterministic, never a model.
     */
    'typed_approval' => [
        'enabled' => false,
        'locale' => 'en',
        'phrases' => [],
    ],

    'undo' => [
        /* The window when openUndo() is given none. The host picks one per action. */
        'default_ms' => 30000,
        /* No window is longer than this. */
        'max_ms' => 600000,
        /* Windows committed per run of fancy-chat:commit-undo (and the reaper). */
        'batch' => 200,
    ],

    'edit_resend' => [
        /* `branch` keeps the superseded rows (shown on demand); `truncate` retracts them and withdraws their pending approvals. */
        'policy' => 'branch',
    ],

    'hitl' => [
        /* The coordination scope for "one actionable item": `thread` or `app`. Read by the client. */
        'scope' => 'thread',
    ],

    /*
     * The optional Echo/Reverb nudge: after each append, broadcast ONLY
     * {threadId, seq} so a client knows to fetch. Never the payload. Off by
     * default; SSE and long-poll never need it.
     */
    'nudge' => [
        'enabled' => false,
        'connection' => null,
        'channel' => 'private-fancy-chat.{threadId}',
        'event' => 'fancy-chat.seq',
    ],

    'queue' => [
        'connection' => null,
        'name' => null,
    ],
];
