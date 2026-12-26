<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\ActAsTheLabOwner;
use App\Lab\Owner\OwnerStepUps;
use App\Lab\Owner\PasskeyCeremonies;
use App\Lab\Owner\StepUpTrail;
use App\Models\User;
use ChangeCouncil\Audit\AuditLog;
use ChangeCouncil\Facades\Council;
use ChangeCouncil\Models\AuditEvent;
use ChangeCouncil\Models\Change;
use ChangeCouncil\Models\Consumer;
use ChangeCouncil\StepUp\OwnerAction;
use ChangeCouncil\Support\CanonicalJson;
use FancyPasskeys\Support\Base64Url;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakePasskeyCeremonies;
use Tests\TestCase;

/**
 * The owner's passkey step-up (App\Lab\Owner), with fake ceremonies whose
 * software authenticator makes real ES256 signatures. The real ceremony, in a
 * browser with a virtual authenticator, is tests/browser/council-step-up.mjs.
 *
 * Every council owner action needs a fresh assertion bound to that action; the
 * first passkey enrolment is the one audited break-glass; every verification
 * is recorded in the council audit log and re-verifies from the log alone.
 */
final class OwnerStepUpTest extends TestCase
{
    use RefreshDatabase;

    private FakePasskeyCeremonies $ceremonies;

    protected function setUp(): void
    {
        parent::setUp();
        // Fixture routes exercise the retained step-up adapter. The production
        // application no longer mounts the retired council voting surface.
        Council::routes(['middleware' => ['web', ActAsTheLabOwner::class]]);
        config(['lab.step_up.enabled' => true, 'lab.step_up.actions' => OwnerAction::ALL]);
        $this->ceremonies = new FakePasskeyCeremonies;
        $this->app->instance(PasskeyCeremonies::class, $this->ceremonies);
    }

    // ------------------------------------------------------------ break-glass

    public function test_with_no_passkey_every_owner_action_is_refused_and_says_to_enrol_first(): void
    {
        $change = $this->awaitingOwner();

        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", [])
            ->assertStatus(428)
            ->assertJsonPath('error.code', 'step_up_required')
            ->assertJsonPath('error.step_up.method', 'enrol-first')
            ->assertJsonPath('error.step_up.enrol_url', '/owner/passkeys');

        $this->assertSame('awaiting_owner', $change->fresh()->state);
        $this->assertNotContains('initiation.approved', $this->eventTypes());
    }

    public function test_the_first_enrolment_is_the_audited_break_glass_and_only_once(): void
    {
        $first = $this->enrol();

        $event = AuditEvent::query()->where('type', 'owner.passkey_enrolled')->sole();
        $this->assertSame('owner:owner@example.test', $event->actor);
        $this->assertTrue($event->data['break_glass']);
        $this->assertNull($event->data['evidence']);
        $this->assertSame($first, $event->data['credential_id']);

        // A second enrolment now needs a step-up with the first passkey.
        $this->postJson('/owner/passkeys/register/options', [])->assertStatus(428)->assertJsonPath('error.step_up.method', 'passkey');
    }

    public function test_two_enrolments_racing_through_the_break_glass_cannot_both_land(): void
    {
        $a = $this->postJson('/owner/passkeys/register/options', [])->assertOk()->json('state');
        $b = $this->postJson('/owner/passkeys/register/options', [])->assertOk()->json('state');

        $this->postJson('/owner/passkeys/register', ['state' => $a, 'response' => $this->ceremonies->newKey()])->assertCreated();
        $this->postJson('/owner/passkeys/register', ['state' => $b, 'response' => $this->ceremonies->newKey()])
            ->assertStatus(409)->assertJsonPath('error.code', 'break_glass_closed');

        $this->assertSame(1, AuditEvent::query()->where('type', 'owner.passkey_enrolled')->count());
    }

    // ------------------------------------------------------ council owner actions

    public function test_an_owner_action_needs_an_assertion_whose_challenge_is_the_action(): void
    {
        $credential = $this->enrol();
        $change = $this->awaitingOwner();

        $asked = $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", ['note' => 'ok'])->assertStatus(428)->json('error');
        $this->assertSame('passkey', $asked['step_up']['method']);
        $action = new OwnerAction('approve-initiation', $change->ref, null, ['note' => 'ok']);
        $this->assertSame(['council' => $action->toArray(), 'digest' => $action->digest()], $asked['step_up']['context']);

        $proof = $this->ceremonies->sign($asked['step_up'], $credential);
        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", ['note' => 'ok', 'step_up' => $proof])->assertOk();
        $this->assertNotSame('awaiting_owner', $change->fresh()->state);

        // The step-up event immediately precedes the action's, with evidence
        // that re-verifies from the log alone.
        $types = $this->eventTypes();
        $at = array_search('owner.step_up', $types, true);
        $this->assertSame('initiation.approved', $types[$at + 1]);
        $event = AuditEvent::query()->where('type', 'owner.step_up')->sole();
        $evidence = $event->data['evidence'];
        $this->assertSame($credential, $evidence['credential_id']);
        $this->assertSame(Base64Url::encode(hash('sha256', CanonicalJson::encode($evidence['bound']), true)), $evidence['challenge']);
        $this->assertSame(['council' => $action->toArray(), 'digest' => $action->digest()], $evidence['bound']['context']);
        $this->assertTrue($evidence['user_verified']);
        $this->assertSame(['ok' => true, 'problems' => []], StepUpTrail::verify($evidence, ['action' => 'approve-initiation', 'ref' => $change->ref, 'address' => null, 'digest' => $action->digest()]));
        $this->assertTrue((new AuditLog(app('db')->connection()))->verify()['ok']);
    }

    public function test_an_assertion_made_for_one_action_does_not_approve_another(): void
    {
        $credential = $this->enrol();
        $first = $this->awaitingOwner('first');
        $second = $this->awaitingOwner('second');

        $asked = $this->postJson("/council/api/v1/changes/{$first->ref}/owner/approve-initiation", [])->assertStatus(428)->json('error.step_up');
        $proof = $this->ceremonies->sign($asked, $credential);

        // Another Change.
        $this->postJson("/council/api/v1/changes/{$second->ref}/owner/approve-initiation", ['step_up' => $proof])
            ->assertForbidden()->assertJsonPath('error.code', 'step_up_failed')->assertJsonPath('error.reason', 'action_mismatch');
        $this->assertSame('awaiting_owner', $second->fresh()->state);
        $refused = AuditEvent::query()->where('type', 'owner.step_up_refused')->sole();
        $this->assertSame('action_mismatch', $refused->data['reason']);
        $this->assertSame($second->ref, $refused->data['ref']);

        // The record was pulled by that attempt: the same proof is now spent,
        // even for the action it was made for.
        $this->postJson("/council/api/v1/changes/{$first->ref}/owner/approve-initiation", ['step_up' => $proof])
            ->assertForbidden()->assertJsonPath('error.reason', 'challenge_not_found');
        $this->assertSame('awaiting_owner', $first->fresh()->state);
    }

    public function test_another_action_on_the_same_change_or_other_params_is_refused(): void
    {
        $credential = $this->enrol();
        $change = $this->awaitingOwner();

        $asked = $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", [])->json('error.step_up');
        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/reject-initiation", ['reason' => 'no', 'step_up' => $this->ceremonies->sign($asked, $credential)])
            ->assertForbidden()->assertJsonPath('error.reason', 'action_mismatch');

        Consumer::query()->create(['address' => 'probe@probe', 'packages' => [], 'watches' => [], 'silence_policy' => 'escalate', 'whitelisted' => false, 'source' => 'declared']);
        $asked = $this->putJson('/council/api/v1/members/probe@probe/weight', ['weight' => 2])->assertStatus(428)->json('error.step_up');
        $this->putJson('/council/api/v1/members/probe@probe/weight', ['weight' => 5, 'step_up' => $this->ceremonies->sign($asked, $credential)])
            ->assertForbidden()->assertJsonPath('error.reason', 'action_mismatch');
        $this->assertNotSame(5, (int) Consumer::query()->where('address', 'probe@probe')->value('weight'));
    }

    public function test_a_replayed_proof_is_refused_once_spent(): void
    {
        $credential = $this->enrol();
        $change = $this->awaitingOwner();
        $asked = $this->postJson("/council/api/v1/changes/{$change->ref}/owner/revoke", ['reason' => 'r'])->json('error.step_up');
        $proof = $this->ceremonies->sign($asked, $credential);

        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/reject-initiation", ['reason' => 'r'])->assertStatus(428);
        $asked2 = $this->postJson("/council/api/v1/changes/{$change->ref}/owner/reject-initiation", ['reason' => 'r'])->json('error.step_up');
        $proof2 = $this->ceremonies->sign($asked2, $credential);
        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/reject-initiation", ['reason' => 'r', 'step_up' => $proof2])->assertOk();
        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/reject-initiation", ['reason' => 'r', 'step_up' => $proof2])
            ->assertForbidden()->assertJsonPath('error.reason', 'challenge_not_found');
        $this->assertSame(1, AuditEvent::query()->where('type', 'owner.step_up')->count());
        $this->assertIsArray($proof);
    }

    public function test_a_signature_made_at_another_origin_or_without_a_valid_key_never_verifies_offline(): void
    {
        $credential = $this->enrol();
        $change = $this->awaitingOwner();
        $asked = $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", [])->json('error.step_up');
        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", ['step_up' => $this->ceremonies->sign($asked, $credential)])->assertOk();
        $evidence = AuditEvent::query()->where('type', 'owner.step_up')->sole()->data['evidence'];

        $other = $evidence;
        $other['bound']['context']['council']['ref'] = 'CC-other-9999';
        $this->assertContains('the signed challenge is not sha256 of the recorded action', StepUpTrail::verify($other)['problems']);

        $forged = $evidence;
        $sig = Base64Url::decode($forged['assertion']['signature']);
        $forged['assertion']['signature'] = Base64Url::encode(substr($sig, 0, -1).chr(ord($sig[-1]) ^ 1));
        $this->assertContains('the signature does not verify with the recorded public key', StepUpTrail::verify($forged)['problems']);

        $this->assertContains('the event records another digest than the one signed', StepUpTrail::verify($evidence, ['digest' => 'sha256:'.str_repeat('0', 64)])['problems']);
    }

    public function test_the_cli_and_the_page_show_the_same_trail(): void
    {
        $credential = $this->enrol();
        $change = $this->awaitingOwner();
        $asked = $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", [])->json('error.step_up');
        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", ['step_up' => $this->ceremonies->sign($asked, $credential)])->assertOk();

        $this->assertSame(0, Artisan::call('lab:step-up-verify'));
        $this->assertStringContainsString('2 step-up event(s), 0 not verified.', Artisan::output());

        $this->get('/owner/passkeys')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Owner/Passkeys')
            ->where('break_glass_open', false)
            ->has('passkeys', 1)
            ->where('trail', fn ($trail): bool => collect($trail)->pluck('type')->all() === ['owner.step_up', 'owner.passkey_enrolled']
                && collect($trail)->every(fn ($row): bool => $row['ok'] === true)));
    }

    // ------------------------------------------------- the lab's own management

    public function test_enrolling_a_second_passkey_and_revoking_one_each_need_a_step_up_and_the_last_cannot_go(): void
    {
        $first = $this->enrol();

        $this->postJson("/owner/passkeys/{$first}/revoke", [])->assertStatus(409)->assertJsonPath('error.code', 'last_passkey');

        $asked = $this->postJson('/owner/passkeys/register/options', [])->assertStatus(428)->json('error.step_up');
        $state = $this->postJson('/owner/passkeys/register/options', ['step_up' => $this->ceremonies->sign($asked, $first)])->assertOk()->json('state');
        $this->postJson('/owner/passkeys/register', ['state' => $state, 'response' => $second = $this->ceremonies->newKey()])->assertCreated();
        $enrolled = AuditEvent::query()->where('type', 'owner.passkey_enrolled')->orderByDesc('seq')->first();
        $this->assertFalse($enrolled->data['break_glass']);
        $this->assertSame('passkey-enrol', $enrolled->data['evidence']['bound']['context']['action']);

        $asked = $this->postJson("/owner/passkeys/{$first}/revoke", [])->assertStatus(428)->json('error.step_up');
        // A proof bound to revoking the OTHER passkey does not revoke this one.
        $wrong = $this->postJson("/owner/passkeys/{$second['id']}/revoke", [])->json('error.step_up');
        $this->postJson("/owner/passkeys/{$first}/revoke", ['step_up' => $this->ceremonies->sign($wrong, $second['id'])])
            ->assertForbidden()->assertJsonPath('error.reason', 'action_mismatch');
        $this->postJson("/owner/passkeys/{$first}/revoke", ['step_up' => $this->ceremonies->sign($asked, $second['id'])])->assertOk();

        $this->assertNull($this->ceremonies->find($first));
        $this->assertSame(0, Artisan::call('lab:step-up-verify'));
    }

    public function test_the_gated_list_is_configuration_and_an_ungated_action_runs_as_before(): void
    {
        config(['lab.step_up.actions' => ['approve-initiation']]);
        Consumer::query()->create(['address' => 'probe@probe', 'packages' => [], 'watches' => [], 'silence_policy' => 'escalate', 'whitelisted' => false, 'source' => 'declared']);

        $this->putJson('/council/api/v1/members/probe@probe/weight', ['weight' => 2])->assertOk();
        $change = $this->awaitingOwner();
        $this->postJson("/council/api/v1/changes/{$change->ref}/owner/approve-initiation", [])->assertStatus(428);
    }

    public function test_the_challenge_binding_is_the_canonical_hash_of_what_is_confirmed(): void
    {
        $owner = User::query()->firstOrCreate(['email' => 'owner@example.test'], ['name' => 'owner', 'password' => 'x']);
        $this->enrol();
        $stepUps = app(OwnerStepUps::class);

        $issued = $stepUps->begin($owner->fresh(), ['action' => 'probe', 'params' => ['n' => 1]]);
        $recorded = array_values($this->ceremonies->assertions)[0]['challenge'];

        $this->assertSame(Base64Url::encode($recorded), $issued['publicKey']['challenge']);
        $this->assertSame(32, strlen($recorded));
    }

    // ---------------------------------------------------------------- fixtures

    /** Enrol through the break-glass (or with whatever proof the caller gives); returns the credential id. */
    private function enrol(): string
    {
        $state = $this->postJson('/owner/passkeys/register/options', [])->assertOk()->json('state');
        $key = $this->ceremonies->newKey();
        $this->postJson('/owner/passkeys/register', ['state' => $state, 'response' => $key, 'name' => 'Laptop'])->assertCreated();

        return $key['id'];
    }

    private function awaitingOwner(string $title = 'Raise the PHP floor'): Change
    {
        return Council::ledger()->propose([
            'title' => $title,
            'summary' => 'php ^8.4 -> ^8.5',
            'packages' => [['ecosystem' => 'composer', 'name' => 'particle-academy/fancy-flow-php']],
            'approach' => 'Ship it in the next minor.',
            'source' => 'agent_request',
            'initiator' => 'someone@elsewhere',
            'pros' => 'Newer runtime.',
            'cons' => 'Consumers on 8.4 must upgrade.',
        ]);
    }

    /** @return list<string> */
    private function eventTypes(): array
    {
        return AuditEvent::query()->orderBy('seq')->pluck('type')->all();
    }
}
