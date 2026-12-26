<?php

declare(strict_types=1);

use App\Models\User;
use FancyAuditLog\Clock;
use FancyAuditLog\Laravel\AuditLog;
use FancyAuditLog\Subject;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, flags: JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, flags: JSON_THROW_ON_ERROR);
require getcwd().'/vendor/autoload.php';
require __DIR__.'/../common/harness.php';

final class AuditFixtureClock implements Clock
{
    public DateTimeImmutable $at;

    public function __construct()
    {
        $this->at = new DateTimeImmutable('2020-01-01T00:00:00Z');
    }

    public function now(): DateTimeImmutable
    {
        return $this->at;
    }
}

$command = static function (string $name, array $options = []): array {
    $exit = Artisan::call($name, $options);

    return ['exit' => $exit, 'output' => Artisan::output()];
};
$tables = static function (): array {
    $out = [];
    foreach (['chains', 'inbox', 'entries', 'personal', 'erased'] as $suffix) {
        $out['audit_log_'.$suffix] = array_map(static fn ($r): array => (array) $r, DB::table('audit_log_'.$suffix)->get()->all());
    }

    return $out;
};
$person = static function ($app): User {
    $user = User::query()->forceCreate(['name' => 'Erasure Target', 'email' => 'alice.audit@example.test', 'password' => 'fixture-only']);
    lab_act_as($app, $user);

    return $user;
};

lab_run($doc, [
    'verify-tamper' => static function ($app) use ($person, $command): array {
        $person($app);
        $id = AuditLog::audit('invoice.approved', Subject::of('invoice', 1), ['status' => 'approved']);
        $clean = $command('audit-log:verify');
        $row = DB::table('audit_log_entries')->where('id', $id)->first();
        if ($row === null) {
            throw new RuntimeException('The audit entry was not written.');
        }
        $before = $row->body;
        DB::table('audit_log_entries')->where('id', $id)->update(['body' => $before.' ']);

        return ['clean' => $clean, 'row' => ['chain' => $row->chain, 'seq' => (int) $row->seq], 'before_body' => $before,
            'after_body' => DB::table('audit_log_entries')->where('id', $id)->value('body'), 'tampered' => $command('audit-log:verify')];
    },
    'erase-restore' => static function ($app) use ($person, $command, $tables): array {
        $user = $person($app);
        AuditLog::audit('profile.saved', Subject::of('user', $user->id), ['email' => 'erasure-target@example.test', 'name' => 'Erasure Target']);
        $command('audit-log:verify');
        $before = $tables();
        $saved = DB::table('audit_log_personal')->where('person_type', 'user')->where('person_id', (string) $user->id)->whereNotNull('value')->first();
        if ($saved === null) {
            throw new RuntimeException('No personal value was stored.');
        }
        AuditLog::erasePerson('user', $user->id, 'synthetic-erasure-request');
        $after = $tables();
        $erased = $command('audit-log:verify');
        DB::table('audit_log_personal')->where('id', $saved->id)->update((array) $saved);

        return ['person' => (string) $user->id, 'markers' => ['erasure-target@example.test', 'Erasure Target'],
            'before_tables' => $before, 'after_tables' => $after, 'erased_verify' => $erased,
            'restored_value' => DB::table('audit_log_personal')->where('id', $saved->id)->value('value'),
            'restored_row' => (array) DB::table('audit_log_personal')->where('id', $saved->id)->first(), 'restored_verify' => $command('audit-log:verify')];
    },
    'prune' => static function ($app) use ($person, $command): array {
        $clock = new AuditFixtureClock;
        $app->instance(Clock::class, $clock);
        $person($app);
        AuditLog::audit('invoice.created', Subject::of('invoice', 1));
        AuditLog::audit('invoice.reviewed', Subject::of('invoice', 1));
        $clock->at = $clock->at->modify('+2 days');
        AuditLog::audit('invoice.approved', Subject::of('invoice', 1));
        $command('audit-log:verify');
        $before = DB::table('audit_log_entries')->where('chain', 't:tenant-a')->pluck('seq')->all();
        config(['fancy-audit-log.prune.days' => 1]);
        $dry = $command('audit-log:prune', ['--tenant' => 'tenant-a', '--dry-run' => true]);
        $pruned = $command('audit-log:prune', ['--tenant' => 'tenant-a']);
        $after = DB::table('audit_log_entries')->where('chain', 't:tenant-a')->pluck('seq')->all();

        return ['before_count' => count($before), 'after_count' => count($after), 'before_seq' => $before, 'after_seq' => $after,
            'dry_run' => $dry, 'pruned' => $pruned, 'verify' => $command('audit-log:verify')];
    },
], 'fancy-audit-log', 'particle-academy/fancy-audit-log', (string) $job['out']);
