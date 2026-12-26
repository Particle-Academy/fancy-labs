<?php

declare(strict_types=1);

namespace App\Providers;

use App\Listeners\CreateMlmMember;
use App\Mlm\LedgerRewardSink;
use App\Models\User;
use FancyMlm\Attribution\SponsorCorrectionRequest;
use FancyMlm\Contracts\RewardSink;
use FancyMlm\Laravel\Facades\Mlm;
use FancyMlm\Laravel\GateCorrectionAuthorizer;
use FancyMlm\Laravel\Models\Member;
use FancyMlm\Laravel\Models\ReferralCode;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * The half of fancy-mlm a consumer writes, as its README and AGENTS.md ask:
 *
 * - a RewardSink of its own: the host's commission ledger (commission_ledger),
 *   one row per reward the engine computes;
 * - a member for every user who registers (CreateMlmMember, on Registered);
 * - the referral link route, which records a scan for the visitor's session,
 *   and an onboarding step after sign-in that attributes the new member, so
 *   the session the scan was recorded in has been migrated by the login in
 *   between (the guarantee RequestSession exists for);
 * - the correction Gate, defined for the support lead only.
 *
 * /lab-mlm/fixture is the lab's view of the seeded sponsors and their codes:
 * the visibility probe, and how the live leg learns which link to follow.
 * /lab-mlm/r/{code} and /lab-mlm/onboard also answer a hash of the session id
 * (never the id), so the leg can prove the session really was migrated.
 */
class LabMlmProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RewardSink::class, LedgerRewardSink::class);
    }

    public function boot(): void
    {
        Gate::define(GateCorrectionAuthorizer::ABILITY, static fn (User $user, SponsorCorrectionRequest $request): bool => $user->email === env('LAB_MLM_ADMIN_EMAIL'));

        Event::listen(Registered::class, CreateMlmMember::class);

        Route::middleware('web')->group(static function (): void {
            Route::get('/lab-mlm/csrf', static fn () => response()->noContent());

            Route::get('/lab-mlm/fixture', static fn () => response()->json([
                'sponsors' => Member::query()->whereNotNull('meta')->orderBy('id')->get()->map(static fn (Member $m): array => [
                    'member_id' => (string) $m->getKey(),
                    'name' => $m->meta['label'] ?? null,
                    'code' => ReferralCode::query()->where('member_id', $m->getKey())->value('code'),
                ])->values(),
            ]));

            Route::get('/lab-mlm/r/{code}', static function (Request $request, string $code) {
                $scan = Mlm::recordScanFromRequest($request, $code);

                return response()->json(['status' => $scan->status, 'session' => hash('sha256', $request->session()->getId())]);
            });

            Route::middleware('auth')->post('/lab-mlm/onboard', static function (Request $request) {
                $member = Member::query()->where('user_id', $request->user()->getKey())->firstOrFail();
                $decision = Mlm::attributeSignupFromRequest($request, (string) $member->getKey());

                return response()->json(['member_id' => (string) $member->getKey(), 'decision' => $decision->toArray(),
                    'session' => hash('sha256', $request->session()->getId())]);
            });
        });
    }
}
