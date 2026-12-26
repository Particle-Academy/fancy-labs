<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Owner\PasskeyCeremonies;
use App\Models\User;
use ChangeCouncil\Models\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakePasskeyCeremonies;
use Tests\TestCase;

final class OwnerIdentityTest extends TestCase
{
    use RefreshDatabase;

    public static function unconfiguredOwnerSessions(): array
    {
        return ['guest' => [false], 'a stale authenticated session' => [true]];
    }

    #[DataProvider('unconfiguredOwnerSessions')]
    public function test_without_a_configured_owner_passkey_writes_are_refused(bool $session): void
    {
        config(['council.owners' => []]);
        $this->app->instance(PasskeyCeremonies::class, new FakePasskeyCeremonies);
        if ($session) {
            $this->actingAs(User::factory()->create(['email' => 'former-owner@example.test']));
        }
        $before = AuditEvent::query()->count();
        $this->postJson('/owner/passkeys/register/options')->assertForbidden();
        $this->postJson('/owner/passkeys/register')->assertForbidden();
        $this->postJson('/owner/passkeys/example/revoke')->assertForbidden();
        $id = DB::table('lab_tests')->where('status', 'approved')->value('id');
        $this->postJson('/lab/tests/'.$id.'/approve')->assertStatus(503);
        $this->postJson('/passkeys/login/options')->assertNotFound();
        $this->assertSame($before, AuditEvent::query()->count());
        $this->assertGuest();
    }

    public function test_a_session_removed_from_a_nonempty_owner_list_cannot_manage_passkeys(): void
    {
        config(['council.owners' => ['current-owner@example.test']]);
        $this->app->instance(PasskeyCeremonies::class, new FakePasskeyCeremonies);
        $former = User::factory()->create(['email' => 'former-owner@example.test']);
        $before = AuditEvent::query()->count();
        $users = User::query()->count();
        foreach (['/owner/passkeys/register/options', '/owner/passkeys/register', '/owner/passkeys/example/revoke'] as $path) {
            $this->actingAs($former);
            $this->postJson($path)->assertForbidden();
            $this->assertGuest();
        }
        $this->actingAs($former);
        $id = DB::table('lab_tests')->where('status', 'approved')->value('id');
        $this->postJson('/lab/tests/'.$id.'/approve')->assertStatus(503);
        $this->postJson('/passkeys/login/options')->assertNotFound();
        $this->assertSame($before, AuditEvent::query()->count());
        $this->assertSame($users, User::query()->count());
        $this->assertGuest();
    }

    public function test_a_still_authorized_session_keeps_the_configured_first_owner_identity(): void
    {
        config(['council.owners' => ['current-owner@example.test', 'allowed-owner@example.test']]);
        $this->app->instance(PasskeyCeremonies::class, new FakePasskeyCeremonies);
        $this->actingAs(User::factory()->create(['email' => 'allowed-owner@example.test']));
        $this->withoutVite();
        $this->get('/owner/passkeys')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.email', 'current-owner@example.test')
            ->where('owner', 'current-owner@example.test'));
    }
}
