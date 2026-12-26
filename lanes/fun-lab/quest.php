<?php

/*
 * The `fun-lab` benchmark's driver: one gamification season played through
 * the candidate laravel-fun-lab, inside the Laravel host the lab built (the
 * starter kit with the candidate on a path repository), against that host's
 * migrated SQLite database.
 *
 *   php quest.php <job.json> <result.json>
 *
 * It OBSERVES and records; it never judges. Every step writes what the engine
 * answered into `observations.<step>`, and App\Lab\FunLab\FunLabChecks compares
 * those with what the use case says must happen. A step that throws records
 * its error and the season goes on, so one defect cannot hide the others.
 *
 * Only the package's public API is used: the LFL facade, the Awardable trait,
 * the level services a profile page would call, and the analytics builder.
 */

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use LaravelFunLab\Events\MetricLevelReached;
use LaravelFunLab\Facades\LFL;
use LaravelFunLab\Models\Achievement;
use LaravelFunLab\Models\MetricLevel;
use LaravelFunLab\Models\MetricLevelGroup;
use LaravelFunLab\Services\MetricLevelGroupService;
use LaravelFunLab\Services\MetricLevelService;
use LaravelFunLab\Traits\Awardable;

[$jobFile, $resultFile] = [$argv[1] ?? '', $argv[2] ?? ''];
$job = json_decode((string) @file_get_contents($jobFile), true);
$result = ['version' => null, 'reference' => null, 'observations' => [], 'errors' => []];
$write = static function () use (&$result, $resultFile): void {
    file_put_contents($resultFile, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
};
register_shutdown_function($write);

if (! is_array($job) || ! is_dir((string) ($job['host_dir'] ?? ''))) {
    $result['errors'][] = 'the job names no host directory';
    exit(1);
}
$host = (string) $job['host_dir'];
require $host.'/vendor/autoload.php';
$app = require $host.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// What Composer says it installed. For a path-repository candidate the version
// is the branch it stands in for (`dev-main`) and the reference is Composer's
// hash of the path dist, NOT the git commit: the commit the lane is credited
// with comes from the host's lab-candidates.json (UsedPackages::projectUsage).
$result['version'] = InstalledVersions::getPrettyVersion('particle-academy/laravel-fun-lab');
$result['reference'] = InstalledVersions::getReference('particle-academy/laravel-fun-lab');

/** A player: any Eloquent model with the Awardable trait, on the host's users table. */
final class QuestPlayer extends Model
{
    use Awardable;

    protected $table = 'users';

    protected $guarded = [];
}

$observe = static function (string $step, callable $fn) use (&$result): void {
    try {
        $result['observations'][$step] = $fn();
    } catch (Throwable $e) {
        $result['errors'][] = "{$step}: ".$e::class.': '.$e->getMessage();
    }
};

$player = static fn (string $name): QuestPlayer => QuestPlayer::create(['name' => $name, 'email' => $name.'@example.com', 'password' => bcrypt('quest')]);
$at = static fn (string $when) => Carbon::setTestNow(Carbon::parse($when));
$ids = static fn ($board): array => array_map(static fn ($p): string => (string) QuestPlayer::find($p->awardable_id)?->name, $board->all());
$levels = [];
Event::listen(MetricLevelReached::class, static function ($e) use (&$levels): void {
    $levels[] = ['metric' => $e->gamedMetric->slug, 'level' => (int) $e->level->level, 'achievements' => array_map(static fn ($a): string => $a->slug, $e->achievements)];
});

// ------------------------------------------------------------- the catalog
$at('2026-09-01 10:00:00');
$observe('catalog-setup', static function (): array {
    LFL::setup(a: 'gamed-metric', with: ['slug' => 'combat', 'name' => 'Combat']);
    LFL::setup(a: 'gamed-metric', with: ['slug' => 'crafting', 'name' => 'Crafting']);
    LFL::setup(a: 'gamed-metric', with: ['slug' => 'stealth', 'name' => 'Stealth']);
    foreach ([[1, 0], [2, 100], [3, 200], [4, 400]] as [$level, $xp]) {
        LFL::setup(a: 'metric-level', with: ['metric' => 'combat', 'level' => $level, 'xp' => $xp]);
    }
    LFL::setup(a: 'metric-level', with: ['metric' => 'stealth', 'level' => 1, 'xp' => 50]);
    LFL::setup(a: 'metric-level', with: ['metric' => 'stealth', 'level' => 2, 'xp' => 80]);
    LFL::setup(a: 'metric-level-group', with: ['slug' => 'hero', 'name' => 'Hero']);
    LFL::setup(a: 'metric-level-group-metric', with: ['group' => 'hero', 'metric' => 'combat', 'weight' => 1.0]);
    LFL::setup(a: 'metric-level-group-metric', with: ['group' => 'hero', 'metric' => 'crafting', 'weight' => 0.5]);
    LFL::setup(a: 'metric-level-group-level', with: ['group' => 'hero', 'level' => 1, 'xp' => 0]);
    LFL::setup(a: 'metric-level-group-level', with: ['group' => 'hero', 'level' => 2, 'xp' => 254]);
    LFL::setup(a: 'achievement', with: ['slug' => 'adept', 'name' => 'Adept']);
    LFL::setup(a: 'achievement', with: ['slug' => 'heroic', 'name' => 'Heroic']);
    LFL::setup(a: 'prize', with: ['slug' => 'golden-ticket', 'name' => 'Golden Ticket', 'type' => 'physical', 'inventory' => 1]);

    // Achievements on levels, as a host's admin attaches them.
    MetricLevel::query()->whereHas('gamedMetric', fn ($q) => $q->where('slug', 'combat'))->where('level', 3)->firstOrFail()
        ->achievements()->attach(Achievement::where('slug', 'adept')->value('id'));
    MetricLevelGroup::findBySlug('hero')->levels()->where('level', 2)->firstOrFail()
        ->achievements()->attach(Achievement::where('slug', 'heroic')->value('id'));

    return ['metrics' => 3, 'achievements' => Achievement::count()];
});

$ada = $player('ada');
$bo = $player('bo');
$cy = $player('cy');

// A veteran: months-old XP.
$observe('veteran-history', static fn (): array => ['total_xp' => (int) LFL::award('combat')->to($ada)->amount(9000)->save()->total_xp]);

// ------------------------------------------------------------- a week of play
$at('2026-11-18 12:00:00');
$observe('levels-crossed-in-order', static function () use ($bo, &$levels): array {
    $levels = [];
    $pm = LFL::award('combat')->to($bo)->amount(250)->because('raid')->save();

    return ['current_level' => (int) $pm->current_level, 'levels_reached' => $levels];
});
$observe('level-achievement-once', static function () use ($bo, &$levels): array {
    $levels = [];
    LFL::award('combat')->to($bo)->amount(1)->save();

    return ['levels_reached' => $levels, 'achievements' => $bo->getAchievements()->pluck('slug')->sort()->values()->all()];
});
$observe('group-xp-truncated', static function () use ($bo): array {
    LFL::award('crafting')->to($bo)->amount(7)->save();
    $info = app(MetricLevelGroupService::class)->getLevelInfo($bo, 'hero');

    return ['total_xp' => (int) $info['total_xp'], 'current_level' => (int) $info['current_level'],
        'achievements' => $bo->getAchievements()->pluck('slug')->sort()->values()->all()];
});
$observe('play-week', static function () use ($ada, $cy): array {
    LFL::award('combat')->to($ada)->amount(1)->save();
    LFL::award('combat')->to($cy)->amount(100)->save();
    LFL::award('stealth')->to($cy)->amount(10)->save();

    return ['ok' => true];
});
$observe('prize-inventory', static function () use ($bo, $cy): array {
    $first = LFL::grant('golden-ticket')->to($bo)->save();
    $second = LFL::grant('golden-ticket')->to($cy)->save();

    return ['first' => $first->succeeded(), 'second' => $second->succeeded(), 'second_message' => $second->message];
});

// ------------------------------------------------------------- what a host shows
$board = static fn ($b): array => ['players' => $ids($b), 'period_xp' => array_map(static fn ($p): ?int => $p->period_xp === null ? null : (int) $p->period_xp, $b->all())];
$observe('weekly-board-on-earned-xp', static fn (): array => $board(LFL::leaderboard()->for(QuestPlayer::class)->period('weekly')->get()));
$observe('weekly-metric-board-on-earned-xp', static fn (): array => $board(LFL::leaderboard()->for(QuestPlayer::class)->metric('combat')->period('weekly')->get()));
$observe('all-time-board', static fn (): array => ['players' => $ids(LFL::leaderboard()->for(QuestPlayer::class)->get()),
    'total_xp' => LFL::leaderboard()->for(QuestPlayer::class)->get()->map(static fn ($p): int => (int) $p->total_xp)->all()]);
$observe('progress-from-the-level-floor', static function () use ($bo): array {
    $s = app(MetricLevelService::class);

    return ['current_level' => $s->getCurrentLevel($bo, 'combat'), 'next_level_threshold' => $s->getNextLevelThreshold($bo, 'combat'),
        'progress_percentage' => $s->getProgressPercentage($bo, 'combat')];
});
$observe('progress-never-negative', static fn (): array => ['progress_percentage' => app(MetricLevelService::class)->getProgressPercentage($cy, 'stealth')]);
$observe('analytics-for-one-player', static fn (): array => ['bo_points_events' => LFL::analytics()->byType('points')->forAwardable($bo)->count(),
    'all_points_events' => LFL::analytics()->byType('points')->count()]);
$observe('opted-out-off-the-board', static function () use ($cy, $ids): array {
    $cy->optOut();

    return ['players' => $ids(LFL::leaderboard()->for(QuestPlayer::class)->period('weekly')->get())];
});
$observe('period-board-refused-without-the-log', static function () use ($ids): array {
    config(['lfl.events.log_to_database' => false]);
    try {
        $players = $ids(LFL::leaderboard()->for(QuestPlayer::class)->period('weekly')->get());

        return ['refused' => false, 'players' => $players];
    } catch (InvalidArgumentException $e) {
        return ['refused' => true, 'message' => $e->getMessage()];
    } finally {
        config(['lfl.events.log_to_database' => true]);
    }
});

Carbon::setTestNow();
