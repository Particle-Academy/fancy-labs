<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Sites\SiteLiveState;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteSessions;
use FancyCms\Exceptions\FontResolutionException;
use FancyCms\Exceptions\PageSessionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

/** Shared lab members edit through the same revision-pinned server spine. */
final class SiteLiveController extends Controller
{
    public function show(int $laneId, Request $request, SiteLiveState $state): Response
    {
        $url = config('site-live.socket_url');
        $parts = is_string($url) ? parse_url($url) : false;
        $socketUrl = config('site-live.enabled') === true && is_array($parts)
            && in_array($parts['scheme'] ?? '', ['ws', 'wss'], true) && ! empty($parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']) ? $url : null;

        return Inertia::render('SiteLive', ['laneId' => $laneId, 'initial' => $this->read($laneId, $state), 'socketUrl' => $socketUrl])
            ->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function state(int $laneId, SiteLiveState $state): JsonResponse
    {
        return $this->json($this->read($laneId, $state));
    }

    public function apply(int $laneId, Request $request, SiteLiveState $state, SiteSessions $sessions): JsonResponse
    {
        $this->read($laneId, $state);
        abort_if(strlen($request->getContent()) > 262144, 413);
        abort_if(array_diff(array_keys($request->all()), ['ops', 'basedOn']) !== [], 422);
        $input = $request->validate([
            'basedOn' => ['required', 'string', 'max:512'],
            'ops' => ['required', 'array', 'list', 'size:1'],
            'ops.0' => ['required', 'array'],
        ]);
        try {
            $sessions->apply($laneId, $input['ops'], 'human', $input['basedOn']);
        } catch (FontResolutionException) {
            return $this->json([...$this->read($laneId, $state), 'error' => ['code' => 'font_unavailable']], 422);
        } catch (PageSessionException $error) {
            if ($error->getErrorCode() === 'invalid_state') {
                throw $error;
            }

            return $this->json([...$this->read($laneId, $state), 'error' => ['code' => $error->getErrorCode()]], $error->getErrorCode() === 'surface_changed_under_you' ? 409 : 422);
        } catch (SiteRefused $error) {
            return $this->json([...$this->read($laneId, $state), 'error' => ['code' => $error->reason]], 409);
        }

        return $this->json($this->read($laneId, $state));
    }

    public function authorize(int $laneId, Request $request, SiteLiveState $state): Response
    {
        $this->read($laneId, $state);
        $input = $request->validate([
            'socket_id' => ['required', 'string', 'max:128', 'regex:/\A[0-9]+\.[0-9]+\z/'],
            'channel_name' => ['required', 'string', 'max:164'],
        ]);
        abort_unless($input['channel_name'] === 'private-sites.'.$laneId, 403);
        abort_unless(config('site-live.enabled') === true, 503);
        try {
            $broadcaster = Broadcast::connection('fancy-live');
            // Stateless policy: safe for a reused worker, with no request or
            // current lane captured in the broadcaster's registered callback.
            $broadcaster->channel('sites.{laneId}', static fn ($user, $laneId): bool => $user !== null && ctype_digit((string) $laneId) && SiteLiveState::isSiteLane((int) $laneId));
            $result = $broadcaster->auth($request);
        } catch (AccessDeniedHttpException $error) {
            throw $error;
        } catch (Throwable) {
            return $this->json(['error' => ['code' => 'transport_unavailable']], 503);
        }

        return $result instanceof Response ? $result : $this->json($result);
    }

    private function read(int $laneId, SiteLiveState $state): array
    {
        try {
            return $state->read($laneId);
        } catch (SiteRefused $error) {
            abort_if($error->reason === 'lane_missing', 404);
            throw $error;
        }
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
