<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Overseer\Chat\OverseerBackend;
use App\Lab\Overseer\Chat\OverseerHarness;
use App\Lab\Overseer\Chat\OverseerThreads;
use App\Lab\Overseer\Chat\ToolOutputs;
use App\Lab\Overseer\ReferenceImages;
use App\Lab\Tests\LabTests;
use App\Providers\LabChatServiceProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The lab's side of the Overseer's conversation.
 *
 * ## The conversation itself is fancy-chat's
 *
 * Sending, the event log, replay, approvals and answers are fancy-chat-php's
 * routes under `/lab/chat` ({@see LabChatServiceProvider}). What
 * is left here is what only the lab knows: which thread is current, the
 * reference images, what a tool call answered, and starting over.
 *
 * ## It has no page and no store
 *
 * Its tools write into `lab_tests`, and each test is reviewed on its own page
 * inside its lab ({@see LabTestController}).
 */
final class OverseerController extends Controller
{
    /**
     * The current thread and the recent tests, for the flyout.
     *
     * Loaded when the panel FIRST opens rather than with the page: every lab
     * page mounts the trigger. A failure is a NAMED error, never an empty
     * thread, because an empty thread reads as "no conversation yet" and loses a
     * person's history in front of them.
     */
    public function session(OverseerThreads $threads): JsonResponse
    {
        try {
            return response()->json(['threadId' => $threads->current(), 'tests' => (new LabTests)->recent()]);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Store pasted or dropped images, and answer the refs a message cites them by.
     *
     * Storing is fast and here; DESCRIBING is a model call and happens in the
     * queued turn, so pressing send never waits on one.
     */
    public function references(Request $request): JsonResponse
    {
        $images = $request->input('images', []);

        if (! is_array($images) || $images === [] || count($images) > 4) {
            return response()->json(['error' => 'Attach between one and four images to one message.'], 422);
        }

        $decoded = [];
        foreach ($images as $image) {
            $bytes = is_string($image) ? base64_decode(preg_replace('/^data:[^,]*,/', '', $image) ?? '', true) : false;
            if ($bytes === false || $bytes === '') {
                return response()->json(['error' => 'An attached image could not be read.'], 422);
            }
            $decoded[] = $bytes;
        }

        // Every image is checked before any is stored: a refusal stores nothing.
        $store = new ReferenceImages;
        foreach ($decoded as $bytes) {
            try {
                $store->check($bytes);
            } catch (InvalidArgumentException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
        }

        $references = [];
        foreach ($decoded as $bytes) {
            $id = $store->store($bytes);
            $references[] = ['id' => $id, 'ref' => OverseerBackend::REFERENCE_REF.$id, 'url' => route('lab.overseer.reference.image', $id, false)];
        }

        return response()->json(['references' => $references]);
    }

    /** What one tool call answered, for the tool row's "show more". */
    public function toolOutput(string $thread, string $toolCall, OverseerThreads $threads, ToolOutputs $outputs): JsonResponse
    {
        $output = $threads->exists($thread) ? $outputs->find($thread, $toolCall) : null;

        return $output === null ? response()->json(['error' => 'No such tool output.'], 404) : response()->json($output);
    }

    /**
     * Start a fresh conversation, RETIRING the old one rather than deleting it:
     * the retired thread is the record of how a test came to be worded.
     */
    public function newConversation(OverseerThreads $threads, OverseerHarness $harness): JsonResponse
    {
        $harness->newConversation();

        return response()->json(['threadId' => $threads->startOver(), 'tests' => (new LabTests)->recent()]);
    }

    /** The stored image, so a message and a test's page can show what a description came from. */
    public function referenceImage(int $id): BinaryFileResponse|Response
    {
        $row = DB::table('overseer_references')->find($id);

        if ($row === null || ! is_file($row->path)) {
            return response('No such reference.', 404);
        }

        return response()->file($row->path);
    }
}
