<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

final class SiteExpiryFailureTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_poisoned_session_is_reported_without_blocking_a_healthy_session(): void
    {
        Exceptions::fake();
        (new SiteSpendBudget('a-poison', 'page', 'claude-sonnet-5-5'))->admit(0.1);
        (new SiteSpendBudget('b-healthy', 'page', 'claude-sonnet-5-5'))->admit(0.2);
        DB::table('site_budget_calls')->where('session', 'a-poison')->update(['purpose' => 'invalid-purpose']);
        $this->travel(SiteSpendBudget::reservationTtlSeconds())->seconds();
        $this->artisan('sites:budget-expire')
            ->expectsOutput('{"sessions":2,"expired":1,"failed":1}')
            ->assertExitCode(1);
        Exceptions::assertReported(static fn (SiteBudgetRefused $error): bool => $error->code() === 'invalid_scope');
        $this->assertSame(1, DB::table('site_budget_calls')->where('session', 'a-poison')->whereNull('actual_micros')->count());
        $this->assertSame(200000, DB::table('site_budget_calls')->where('session', 'b-healthy')->value('actual_micros'));
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertSame('b-healthy', DB::table('spend_ledger')->value('session'));
    }
}
