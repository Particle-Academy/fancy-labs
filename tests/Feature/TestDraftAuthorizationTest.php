<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\SpendLedger;
use App\Lab\Tests\TestDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

final class TestDraftAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now('UTC')->setDate(2026, 10, 27)->startOfDay());
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    /**
     * The lab has no sign-in (owner, 2026-11-07), so a request with no session
     * drafts as the owner. What bounds the spend is the rate limit and the
     * daily cap below, not a login.
     */
    public function test_a_request_with_no_session_drafts_as_the_owner(): void
    {
        $fake = Prism::fake([$this->response()]);
        $this->postJson('/lab/tests/draft', ['lab' => 'documents', 'description' => 'A workbook for the supplied facts.'])
            ->assertOk()->assertJsonPath('ok', true);
        $fake->assertCallCount(1);
    }

    public function test_drafting_is_rate_limited_before_the_seventh_call(): void
    {
        $fake = Prism::fake(array_map(fn () => $this->response(), range(1, 7)));
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/lab/tests/draft', ['lab' => 'documents', 'description' => 'A workbook for the supplied facts.'])->assertOk();
        }
        $this->postJson('/lab/tests/draft', ['lab' => 'documents', 'description' => 'One request too many.'])->assertTooManyRequests();
        $fake->assertCallCount(6);
        $this->assertSame(1, DB::table('spend_ledger')->distinct()->count('session'));
    }

    public function test_drafts_share_a_daily_hard_cap_across_requests_and_users(): void
    {
        (new SpendLedger)->recordCost('test-drafts:2026-10-27', 'test_draft', (string) config('lab.model'), 14.99, ['usage_known' => true], 'prior');
        $fake = Prism::fake([$this->response(), $this->response()]);
        foreach ([User::factory()->create(), User::factory()->create()] as $user) {
            $response = $this->actingAs($user)->postJson('/lab/tests/draft', ['lab' => 'documents', 'description' => 'A workbook for the supplied facts.'])->assertUnprocessable();
            $this->assertStringContainsString('session_budget_exceeded', $response->json('message'));
        }
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public function test_a_new_utc_day_has_its_own_daily_budget(): void
    {
        (new SpendLedger)->recordCost('test-drafts:2026-10-26', 'test_draft', (string) config('lab.model'), 15, ['usage_known' => true], 'prior');
        $fake = Prism::fake([$this->response()]);
        $result = (new TestDraft)->fromDescription('documents', 'A workbook for the supplied facts.');
        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $fake->assertCallCount(1);
        $this->assertSame('test-drafts:2026-10-27', DB::table('spend_ledger')->latest('id')->value('session'));
    }

    private function response(): StructuredResponseFake
    {
        $draft = ['title' => 'A workbook test', 'brief' => 'Build a workbook for the supplied facts.', 'structural' => 'Has a labelled total.', 'semantic' => 'The supplied facts are correct.', 'kind' => 'workbook'];

        return StructuredResponseFake::make()->withStructured($draft)->withText(json_encode($draft))->withUsage(new Usage(100, 50));
    }
}
