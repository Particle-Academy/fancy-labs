<?php

declare(strict_types=1);

/*
| The fancy-mlm benchmark's in-process driver: what needs the host's
| container, its database or a plan the served host does not run with, run
| INSIDE the built host.
|
|   php -d auto_prepend_file=resources/kit-site/record-classes.php \
|       lanes/laravel-host/fancy-mlm/drive.php <job.json>          (cwd: the host)
|
| Every scenario gets a fresh app on its own migrated in-memory SQLite
| database, so the package's real triggers are installed by its real
| migrations. Observations only; FancyMlmChecks judges them and computes every
| commission amount itself from the plan.
*/

use App\Models\User;
use FancyMlm\Attribution\SessionHasher;
use FancyMlm\Laravel\Events\SponsorCorrected;
use FancyMlm\Laravel\Facades\Mlm;
use FancyMlm\Laravel\Models\Member;
use FancyMlm\Plan\CompensationPlan;
use FancyMlm\Referral\ReferralEngine;
use FancyMlm\Referral\RewardComputation;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
require getcwd().'/vendor/autoload.php';
require __DIR__.'/../common/harness.php';

$base = (float) $doc['plan']['base'];
$scope = (string) $doc['live']['scope'];

/** A member row, with whatever parent pointers the scenario needs. */
$member = static function (?Member $sponsor = null, string $tier = 'default', bool $active = true, ?Member $placement = null): Member {
    return Member::query()->create(['sponsor_id' => $sponsor?->getKey(), 'placement_id' => $placement?->getKey(), 'tier' => $tier, 'active' => $active]);
};

/** Change the plan the engine runs, as a host changing config/mlm.php would. */
$plan = static function (Application $app, array $changes): void {
    foreach ($changes as $key => $value) {
        $app['config']->set('mlm.plan.'.$key, $value);
    }
    foreach ([CompensationPlan::class, ReferralEngine::class, 'mlm'] as $abstract) {
        $app->forgetInstance($abstract);
    }
    Facade::clearResolvedInstance('mlm');
};

/** Distribute from a member, reporting what the engine returned and what reached the host's ledger. */
$distribute = static function (Member $origin, float $amount): array {
    $rewards = Mlm::distribute((string) $origin->getKey(), $amount);

    return [
        'origin' => (string) $origin->getKey(),
        'rewards' => array_map(static fn (RewardComputation $r): array => $r->toArray(), $rewards),
        'ledger' => DB::table('commission_ledger')->orderBy('id')->get(['origin_member_id', 'recipient_member_id', 'level', 'tier', 'amount_cents'])
            ->map(static fn ($row): array => (array) $row)->all(),
    ];
};

$ids = static fn (Member ...$members): array => array_map(static fn (Member $m): string => (string) $m->getKey(), $members);

$user = static fn (string $email): User => User::query()->forceCreate(['name' => $email, 'email' => $email, 'password' => 'lab-password']);

$sponsorOf = static fn (Member $m): ?string => ($v = Member::query()->whereKey($m->getKey())->value('sponsor_id')) === null ? null : (string) $v;

$utc = static fn (string $modify): DateTimeImmutable => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify($modify);

$scenarios = [];

// ------------------------------------------------------------ commission-math
// origin -> s1 (default) -> s2 (gold) -> s3 (silver) -> s4: three levels pay, the fourth does not.
$scenarios['math-unilevel'] = static function (Application $app) use ($member, $distribute, $ids, $base): array {
    $s4 = $member();
    $s3 = $member($s4, 'silver');
    $s2 = $member($s3, 'gold');
    $s1 = $member($s2);
    $o = $member($s1);

    return $distribute($o, $base) + ['chain' => $ids($s1, $s2, $s3, $s4)];
};
// origin -> s1 (INACTIVE) -> s2 -> s3 -> s4: compression skips s1 without spending a level.
$scenarios['math-compression'] = static function (Application $app) use ($member, $distribute, $ids, $base): array {
    $s4 = $member();
    $s3 = $member($s4);
    $s2 = $member($s3, 'gold');
    $s1 = $member($s2, 'default', false);
    $o = $member($s1);

    return $distribute($o, $base) + ['chain' => $ids($s1, $s2, $s3, $s4)];
};
// The same chain with compression off: the inactive member blocks everything above it.
$scenarios['math-no-compression'] = static function (Application $app) use ($member, $distribute, $ids, $base, $plan): array {
    $plan($app, ['compression' => false]);
    $s2 = $member();
    $s1 = $member($s2, 'default', false);
    $o = $member($s1);

    return $distribute($o, $base) + ['chain' => $ids($s1, $s2)];
};
// Binary climbs the PLACEMENT tree, not the sponsor (enroller) tree.
$scenarios['math-binary'] = static function (Application $app) use ($member, $distribute, $ids, $base, $plan): array {
    $plan($app, ['tree' => 'binary']);
    $enroller = $member();
    $q = $member(null, 'gold');
    $p = $member(null, 'default', true, $q);
    $o = $member($enroller, 'default', true, $p);

    return $distribute($o, $base) + ['placement' => $ids($p, $q), 'enroller' => (string) $enroller->getKey()];
};
// Matrix climbs placement too, and falls back to the sponsor where no placement is set.
$scenarios['math-matrix'] = static function (Application $app) use ($member, $distribute, $ids, $base, $plan): array {
    $plan($app, ['tree' => 'matrix', 'width' => 3]);
    $top = $member(null, 'silver');
    $mid = $member($top);                       // no placement: falls back to its sponsor
    $o = $member(null, 'default', true, $mid);  // placed under mid, no sponsor

    return $distribute($o, $base) + ['chain' => $ids($mid, $top)];
};
// No base, no reward; an unknown origin, no reward.
$scenarios['math-no-base'] = static function (Application $app) use ($member, $distribute): array {
    $s1 = $member();
    $o = $member($s1);

    return ['zero' => $distribute($o, 0.0)['rewards'], 'negative' => $distribute($o, -10.0)['rewards'],
        'unknown' => array_map(static fn (RewardComputation $r): array => $r->toArray(), Mlm::distribute('999999', 100.0)),
        'ledger_rows' => DB::table('commission_ledger')->count()];
};

// -------------------------------------------------------------- attribution
// A scan outside the window attributes nothing; one inside it does.
$scenarios['attr-window'] = static function (Application $app) use ($member, $utc, $scope): array {
    $sponsor = $member();
    $code = Mlm::issueCode((string) $sponsor->getKey(), $scope)->code;
    $late = $member();
    $inTime = $member();
    $scanOld = Mlm::recordScan($code, 'session-old', [], $utc('-31 days'))->status;
    $scanNew = Mlm::recordScan($code, 'session-new', [], $utc('-29 days'))->status;

    return ['sponsor' => (string) $sponsor->getKey(), 'scans' => [$scanOld, $scanNew],
        'outside' => Mlm::attributeSignup((string) $late->getKey(), 'session-old')->toArray(),
        'inside' => Mlm::attributeSignup((string) $inTime->getKey(), 'session-new')->toArray()];
};
// A code revoked between the scan and the signup attributes nothing.
$scenarios['attr-revoked'] = static function (Application $app) use ($member, $scope, $sponsorOf): array {
    $sponsor = $member();
    $code = Mlm::issueCode((string) $sponsor->getKey(), $scope)->code;
    $joiner = $member();
    Mlm::recordScan($code, 'session-revoked');
    $revoked = Mlm::revokeCode($code);

    return ['revoked' => $revoked, 'decision' => Mlm::attributeSignup((string) $joiner->getKey(), 'session-revoked')->toArray(),
        'sponsor_after' => $sponsorOf($joiner), 'scan_after_revoke' => Mlm::recordScan($code, 'session-other')->status];
};
// Following your own link sponsors nobody.
$scenarios['attr-self'] = static function (Application $app) use ($member, $scope, $sponsorOf): array {
    $self = $member();
    $code = Mlm::issueCode((string) $self->getKey(), $scope)->code;
    Mlm::recordScan($code, 'session-self');

    return ['decision' => Mlm::attributeSignup((string) $self->getKey(), 'session-self')->toArray(), 'sponsor_after' => $sponsorOf($self)];
};

// ------------------------------------------------------- sponsor-permanence
$scenarios['perm-facade'] = static function (Application $app) use ($member, $sponsorOf): array {
    [$a, $b, $m] = [$member(), $member(), $member()];
    Mlm::assignSponsor((string) $m->getKey(), (string) $a->getKey());

    return ['a' => (string) $a->getKey(),
        'again_same' => lab_throws(static fn () => Mlm::assignSponsor((string) $m->getKey(), (string) $a->getKey())),
        'change' => lab_throws(static fn () => Mlm::assignSponsor((string) $m->getKey(), (string) $b->getKey())),
        'sponsor_after' => $sponsorOf($m)];
};
$scenarios['perm-model'] = static function (Application $app) use ($member, $sponsorOf): array {
    [$a, $b] = [$member(), $member()];
    $m = $member($a);
    $change = lab_throws(static function () use ($m, $b): void {
        $model = Member::query()->findOrFail($m->getKey());
        $model->sponsor_id = $b->getKey();
        $model->save();
    });
    $clear = lab_throws(static function () use ($m): void {
        $model = Member::query()->findOrFail($m->getKey());
        $model->sponsor_id = null;
        $model->save();
    });

    return ['a' => (string) $a->getKey(), 'change' => $change, 'clear' => $clear, 'sponsor_after' => $sponsorOf($m)];
};
// Beneath every code path: a query-builder update hits the database's own trigger.
$scenarios['perm-trigger'] = static function (Application $app) use ($member, $sponsorOf): array {
    [$a, $b] = [$member(), $member()];
    $m = $member($a);
    $fresh = $member();
    $table = (string) config('mlm.tables.members');

    return ['a' => (string) $a->getKey(), 'b' => (string) $b->getKey(),
        'change' => lab_throws(static fn () => DB::table($table)->where('id', $m->getKey())->update(['sponsor_id' => $b->getKey()])),
        'clear' => lab_throws(static fn () => DB::table($table)->where('id', $m->getKey())->update(['sponsor_id' => null])),
        'sponsor_after' => $sponsorOf($m),
        // An unsponsored member may be given a sponsor once, even by a raw update.
        'first_set' => lab_throws(static fn () => DB::table($table)->where('id', $fresh->getKey())->update(['sponsor_id' => $a->getKey()])),
        'first_set_after' => $sponsorOf($fresh)];
};
$scenarios['perm-self-cycle'] = static function (Application $app) use ($member, $sponsorOf): array {
    $top = $member();
    $child = $member($top);
    $loner = $member();
    $table = (string) config('mlm.tables.members');

    return [
        'self' => lab_throws(static fn () => Mlm::assignSponsor((string) $loner->getKey(), (string) $loner->getKey())),
        'cycle' => lab_throws(static fn () => Mlm::assignSponsor((string) $top->getKey(), (string) $child->getKey())),
        'self_raw' => lab_throws(static fn () => DB::table($table)->where('id', $loner->getKey())->update(['sponsor_id' => $loner->getKey()])),
        'top_after' => $sponsorOf($top), 'loner_after' => $sponsorOf($loner),
    ];
};

// --------------------------------------------------------------- corrections
/** members a, b and m (sponsored by a), and the support lead and a stranger as users. */
$correctionFixture = static function () use ($member, $user): array {
    [$a, $b] = [$member(), $member()];

    return ['a' => $a, 'b' => $b, 'm' => $member($a), 'admin' => $user((string) env('LAB_MLM_ADMIN_EMAIL')), 'stranger' => $user('stranger@example.test')];
};
$corrections = static fn (): int => DB::table((string) config('mlm.tables.sponsor_corrections'))->count();
$events = static function (): ArrayObject {
    $seen = new ArrayObject;
    Event::listen(SponsorCorrected::class, static function (SponsorCorrected $e) use ($seen): void {
        $seen[] = ['member' => $e->correction->memberId, 'from' => $e->correction->fromSponsorId, 'to' => $e->correction->toSponsorId];
    });

    return $seen;
};

// The package's default: an ability nobody defined is refused, even under a Gate::before that allows everything else.
$scenarios['corr-default-deny'] = static function (Application $app) use ($correctionFixture, $sponsorOf, $corrections): array {
    $f = $correctionFixture();
    $gate = new AccessGate($app, static fn () => $f['admin']);
    $gate->before(static fn (): bool => true);
    $app->instance(GateContract::class, $gate);
    lab_act_as($app, $f['admin']);

    return ['allows_anything_else' => $gate->allows('anything-at-all'),
        'threw' => lab_throws(static fn () => Mlm::correctSponsor((string) $f['m']->getKey(), (string) $f['b']->getKey(), 'Support ticket 7', 'admin:1')),
        'a' => (string) $f['a']->getKey(), 'sponsor_after' => $sponsorOf($f['m']), 'audit_rows' => $corrections()];
};
$scenarios['corr-non-admin'] = static function (Application $app) use ($correctionFixture, $sponsorOf, $corrections): array {
    $f = $correctionFixture();
    lab_act_as($app, $f['stranger']);

    return ['threw' => lab_throws(static fn () => Mlm::correctSponsor((string) $f['m']->getKey(), (string) $f['b']->getKey(), 'Support ticket 8', 'user:'.$f['stranger']->getKey())),
        'a' => (string) $f['a']->getKey(), 'sponsor_after' => $sponsorOf($f['m']), 'audit_rows' => $corrections()];
};
$scenarios['corr-admin'] = static function (Application $app) use ($correctionFixture, $sponsorOf, $events): array {
    $f = $correctionFixture();
    lab_act_as($app, $f['admin']);
    $seen = $events();
    $actor = 'user:'.$f['admin']->getKey();
    $c = Mlm::correctSponsor((string) $f['m']->getKey(), (string) $f['b']->getKey(), 'Support ticket 42: signed up through the wrong link', $actor);

    return ['a' => (string) $f['a']->getKey(), 'b' => (string) $f['b']->getKey(), 'm' => (string) $f['m']->getKey(), 'actor' => $actor,
        'returned' => ['member' => $c->memberId, 'from' => $c->fromSponsorId, 'to' => $c->toSponsorId, 'reason' => $c->reason, 'actor' => $c->actorId],
        'sponsor_after' => $sponsorOf($f['m']),
        'audit' => DB::table((string) config('mlm.tables.sponsor_corrections'))->get(['member_id', 'from_sponsor_id', 'to_sponsor_id', 'reason', 'actor_id'])
            ->map(static fn ($r): array => array_map('strval', (array) $r))->all(),
        'listed' => count(Mlm::sponsorCorrections((string) $f['m']->getKey())),
        'events' => $seen->getArrayCopy()];
};
// A correction inside a transaction that rolls back leaves nothing: no sponsor change, no audit row, no event.
$scenarios['corr-rollback'] = static function (Application $app) use ($correctionFixture, $sponsorOf, $events, $corrections): array {
    $f = $correctionFixture();
    lab_act_as($app, $f['admin']);
    $seen = $events();
    $threw = lab_throws(static function () use ($f): void {
        DB::transaction(static function () use ($f): void {
            Mlm::correctSponsor((string) $f['m']->getKey(), (string) $f['b']->getKey(), 'Support ticket 43', 'user:'.$f['admin']->getKey());
            throw new RuntimeException('lab: the surrounding work failed');
        });
    });

    return ['threw' => $threw, 'a' => (string) $f['a']->getKey(), 'sponsor_after' => $sponsorOf($f['m']), 'audit_rows' => $corrections(), 'events' => $seen->getArrayCopy()];
};
$scenarios['corr-validation'] = static function (Application $app) use ($correctionFixture, $member, $corrections): array {
    $f = $correctionFixture();
    lab_act_as($app, $f['admin']);
    $orphan = $member();
    $m = (string) $f['m']->getKey();

    return [
        'no_reason' => lab_throws(static fn () => Mlm::correctSponsor($m, (string) $f['b']->getKey(), '   ', 'admin:1')),
        'no_actor' => lab_throws(static fn () => Mlm::correctSponsor($m, (string) $f['b']->getKey(), 'Support ticket 9', '')),
        'same_sponsor' => lab_throws(static fn () => Mlm::correctSponsor($m, (string) $f['a']->getKey(), 'Support ticket 9', 'admin:1')),
        'no_sponsor_yet' => lab_throws(static fn () => Mlm::correctSponsor((string) $orphan->getKey(), (string) $f['b']->getKey(), 'Support ticket 9', 'admin:1')),
        'to_self' => lab_throws(static fn () => Mlm::correctSponsor($m, $m, 'Support ticket 9', 'admin:1')),
        'audit_rows' => $corrections(),
    ];
};
// The audit trail is append-only, and a past correction cannot be replayed by a raw update.
$scenarios['corr-append-only'] = static function (Application $app) use ($correctionFixture, $sponsorOf, $corrections): array {
    $f = $correctionFixture();
    lab_act_as($app, $f['admin']);
    Mlm::correctSponsor((string) $f['m']->getKey(), (string) $f['b']->getKey(), 'Support ticket 44', 'user:'.$f['admin']->getKey());
    $table = (string) config('mlm.tables.sponsor_corrections');

    return [
        'update' => lab_throws(static fn () => DB::table($table)->update(['reason' => 'rewritten'])),
        'delete' => lab_throws(static fn () => DB::table($table)->delete()),
        'replay' => lab_throws(static fn () => DB::table((string) config('mlm.tables.members'))->where('id', $f['m']->getKey())->update(['sponsor_id' => $f['a']->getKey()])),
        'b' => (string) $f['b']->getKey(), 'sponsor_after' => $sponsorOf($f['m']), 'audit_rows' => $corrections(),
        'reason_after' => DB::table($table)->value('reason'),
    ];
};

// ------------------------------------------------------------------- privacy
$scenarios['privacy-hash-keyed'] = static function (Application $app) use ($member, $scope): array {
    $sponsor = $member();
    $code = Mlm::issueCode((string) $sponsor->getKey(), $scope)->code;
    Mlm::recordScan($code, 'lab-raw-session-token');
    $stored = DB::table((string) config('mlm.tables.referral_scans'))->value('session_hash');
    $keyed = $app->make(SessionHasher::class)->hash('lab-raw-session-token');
    $app['config']->set('mlm.attribution.session_key', 'a-different-key');

    return ['stored' => $stored, 'keyed' => $keyed, 'other_key' => $app->make(SessionHasher::class)->hash('lab-raw-session-token'),
        'unkeyed' => hash('sha256', 'lab-raw-session-token'), 'raw' => 'lab-raw-session-token',
        'columns' => Schema::getColumnListing((string) config('mlm.tables.referral_scans'))];
};

// ----------------------------------------------------------------- retention
$scans = static fn (): int => DB::table((string) config('mlm.tables.referral_scans'))->count();
$scenarios['retention-refuses'] = static function (Application $app) use ($member, $scope, $scans, $utc): array {
    $sponsor = $member();
    $code = Mlm::issueCode((string) $sponsor->getKey(), $scope)->code;
    Mlm::recordScan($code, 'session-r1', [], $utc('-20 days'));
    $exit = $app->make(ConsoleKernel::class)->call('mlm:prune-scans', ['--days' => 10]);

    return ['exit' => $exit, 'output' => trim($app->make(ConsoleKernel::class)->output()), 'scans_after' => $scans(), 'window_days' => config('mlm.attribution.window_days')];
};
$scenarios['retention-prunes'] = static function (Application $app) use ($member, $scope, $scans, $utc): array {
    $sponsor = $member();
    $code = Mlm::issueCode((string) $sponsor->getKey(), $scope)->code;
    $old = $utc('-100 days');
    Mlm::recordScan($code, 'session-old', [], $old);
    Mlm::recordScan($code, 'session-recent', [], $utc('-1 day'));
    $joiner = $member();
    $attributed = Mlm::attributeSignup((string) $joiner->getKey(), 'session-old', $old->modify('+1 hour'))->attributed;
    $exit = $app->make(ConsoleKernel::class)->call('mlm:prune-scans', ['--days' => 90]);

    return ['attributed' => $attributed, 'exit' => $exit, 'scans_after' => $scans(),
        'attributions_after' => DB::table((string) config('mlm.tables.attributions'))->count()];
};

lab_run($doc, $scenarios, 'fancy-mlm-php', 'particle-academy/fancy-mlm', (string) $job['out']);
