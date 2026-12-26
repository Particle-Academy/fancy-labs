<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Owner\OwnerStepUps;
use App\Lab\Owner\PasskeyCeremonies;
use App\Lab\Owner\StepUpTrail;
use App\Models\User;
use ChangeCouncil\Audit\AuditLog;
use ChangeCouncil\StepUp\StepUpRefused;
use FancyPasskeys\PasskeyException;
use FancyPasskeys\PasskeyUser;
use FancyPasskeys\StoredCredential;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The owner's passkeys (/owner/passkeys): enrol, list, revoke, and the
 * step-up trail. Built on particle-academy/fancy-passkeys; the page uses
 *
 * @particle-academy/fancy-passkeys-ui.
 *
 * ## The break-glass, and only one
 *
 * An owner action needs a passkey, so the FIRST passkey cannot. While the
 * owner has none, one enrolment is allowed without a step-up, and it is
 * recorded in the council audit log as `owner.passkey_enrolled` with
 * `break_glass: true` (the trail page shows it). The window is checked twice,
 * when the enrolment starts and when it finishes, so two enrolments racing
 * through it cannot both land. Once a passkey exists:
 *
 * - enrolling another needs a step-up with an existing one (`passkey-enrol`);
 * - revoking one needs a step-up (`passkey-revoke`, bound to its id), and the
 *   last one cannot be revoked, because that would reopen the break-glass for
 *   whoever reaches the lab first;
 * - there is no command that resets it. Recovery from losing every device is
 *   deleting the owner's rows in `passkey_credentials` by hand, after which
 *   the next enrolment is again the audited break-glass.
 *
 * Every refusal of a step-up is audited too (`owner.step_up_refused`).
 */
final class OwnerPasskeysController
{
    public function __construct(private readonly OwnerStepUps $stepUps, private readonly PasskeyCeremonies $ceremonies, private readonly AuditLog $audit, private readonly Cache $cache) {}

    public function show(Request $request): Response
    {
        $owner = $request->user();
        $credentials = $owner instanceof User ? $this->ceremonies->credentials($owner->passkeyUserHandle()) : [];

        return Inertia::render('Owner/Passkeys', [
            'owner' => $owner instanceof User ? $owner->email : null,
            'passkeys' => array_map(static fn (StoredCredential $c): array => $c->toSummary(), $credentials),
            'break_glass_open' => $owner instanceof User && $credentials === [],
            'gated' => (bool) config('lab.step_up.enabled', true) ? array_values((array) config('lab.step_up.actions')) : [],
            'rp_id' => $this->ceremonies->rpId(),
            'trail' => StepUpTrail::all(),
        ]);
    }

    /** POST /owner/passkeys/register/options {step_up?} */
    public function registerOptions(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $breakGlass = ! $this->stepUps->hasPasskeys($owner);
        $evidence = null;
        if (! $breakGlass) {
            $gate = $this->gate($owner, ['action' => 'passkey-enrol', 'params' => (object) []], $request->input('step_up'));
            if ($gate instanceof JsonResponse) {
                return $gate;
            }
            $evidence = $gate;
        }

        $issued = $this->ceremonies->startEnrolment(new PasskeyUser($owner->passkeyUserHandle(), (string) $owner->email, (string) ($owner->name ?: $owner->email)));
        $this->cache->put(self::enrolKey($issued['state']), ['user_id' => $owner->getKey(), 'break_glass' => $breakGlass, 'evidence' => $evidence], (int) config('passkeys.policy.challenge_ttl', 300));

        return self::json(200, $issued);
    }

    /** POST /owner/passkeys/register {state, response, name?} */
    public function register(Request $request): JsonResponse
    {
        $owner = $this->owner($request);
        $state = $request->input('state');
        $response = $request->input('response');
        $record = is_string($state) ? $this->cache->pull(self::enrolKey($state)) : null;
        if (! is_array($record) || (string) $record['user_id'] !== (string) $owner->getKey() || ! is_array($response)) {
            return self::error(400, 'enrolment_not_started', 'Start the enrolment again.');
        }
        if ($record['break_glass'] && $this->stepUps->hasPasskeys($owner)) {
            return self::error(409, 'break_glass_closed', 'A passkey was enrolled meanwhile: enrolling another needs a step-up with it.');
        }

        try {
            $name = $request->input('name');
            $credential = $this->ceremonies->finishEnrolment($state, $response, is_string($name) && $name !== '' ? mb_substr($name, 0, 100) : 'Owner passkey');
        } catch (PasskeyException $e) {
            return new JsonResponse($e->toArray(), $e->httpStatus(), ['Cache-Control' => 'no-store']);
        }

        $this->audit->append(null, self::actor($owner), 'owner.passkey_enrolled', [
            'action' => 'passkey-enrol',
            'credential_id' => $credential->id,
            'name' => $credential->name,
            'aaguid' => $credential->aaguid,
            'credential_public_key' => $credential->publicKey,
            'break_glass' => (bool) $record['break_glass'],
            'evidence' => $record['evidence'],
        ]);

        return self::json(201, ['credential' => $credential->toSummary()]);
    }

    /** POST /owner/passkeys/{id}/revoke {step_up?} */
    public function revoke(Request $request, string $id): JsonResponse
    {
        $owner = $this->owner($request);
        $credentials = $this->ceremonies->credentials($owner->passkeyUserHandle());
        if (! in_array($id, array_map(static fn (StoredCredential $c): string => $c->id, $credentials), true)) {
            return self::error(404, 'not_found', 'No such passkey.');
        }
        if (count($credentials) === 1) {
            return self::error(409, 'last_passkey', 'The last passkey cannot be revoked: that would reopen the break-glass. Enrol another first.');
        }

        $gate = $this->gate($owner, ['action' => 'passkey-revoke', 'params' => ['credential_id' => $id]], $request->input('step_up'));
        if ($gate instanceof JsonResponse) {
            return $gate;
        }

        $this->audit->append(null, self::actor($owner), 'owner.passkey_revoked', ['action' => 'passkey-revoke', 'credential_id' => $id, 'evidence' => $gate]);
        $this->ceremonies->delete($id);

        return self::json(200, ['revoked' => $id]);
    }

    /**
     * The step-up gate for the lab's own owner actions, answering exactly as
     * change-council's does: 428 step_up_required with the challenge, or 403
     * step_up_failed (audited), or the evidence.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|JsonResponse
     */
    private function gate(User $owner, array $context, mixed $proof): array|JsonResponse
    {
        $context = json_decode((string) json_encode($context), true);
        if ($proof === null) {
            return self::json(428, ['error' => ['code' => 'step_up_required', 'message' => 'Confirm with your passkey.',
                'step_up' => $this->stepUps->begin($owner, $context), 'action' => $context]]);
        }
        if (! is_array($proof)) {
            return self::error(422, 'invalid_request', 'step_up must be an object.');
        }
        try {
            return $this->stepUps->finish($owner, $context, $proof);
        } catch (StepUpRefused $e) {
            $this->audit->append(null, self::actor($owner), 'owner.step_up_refused', ['action' => $context['action'], 'reason' => $e->reason, 'evidence' => $e->evidence]);

            return self::json(403, ['error' => ['code' => 'step_up_failed', 'reason' => $e->reason, 'message' => 'The passkey confirmation was not accepted.']]);
        }
    }

    private function owner(Request $request): User
    {
        $owner = $request->user();
        abort_unless($owner instanceof User, 403, 'No lab owner is configured (COUNCIL_OWNERS).');

        return $owner;
    }

    private static function actor(User $owner): string
    {
        return 'owner:'.$owner->email;
    }

    private static function enrolKey(string $state): string
    {
        return 'owner-enrol:'.hash('sha256', $state);
    }

    private static function error(int $status, string $code, string $message): JsonResponse
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => $message]]);
    }

    private static function json(int $status, array $body): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
    }
}
