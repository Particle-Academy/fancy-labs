<?php

declare(strict_types=1);

namespace App\Lab\Gc;

use App\Lab\Lanes\RunDeletion;
use App\Lab\Lanes\RunNotDeletable;
use App\Lab\LanguageTwins\TwinPackages;
use App\Lab\LaravelHost\LaravelHostPackages;
use App\Lab\Screens\ScreensPackages;
use App\Lab\Screens\ScreensRetention;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The lab's garbage collection (owner, 2026-11-15: "build in a reliable garbage
 * clean up in the labs", the day the C: drive filled to 0 bytes). `lab:gc`
 * and Records > Storage both read this class, so the page shows exactly what
 * the command would do.
 *
 * ## What goes
 *
 *  - cache: per-commit and per-key builds that nothing has used for
 *    `cache_idle_days` and that are not the current one. fancy-sockets trees
 *    (`<cowork root>/sockets/<sha>`, never the configured commit); golden kit
 *    hosts and the sidecar, passkeys and cowork hosts (never the newest, never
 *    one a run holds the lock of); candidate tarballs and source trees under
 *    each root's `candidates/` that no candidate record names.
 *  - temp: an abandoned `*.building` tree (only when no build holds the root's
 *    build lock), lane scratch in `app/lanes/tmp`, and the test suite's own
 *    scratch directories in `framework/testing` (`<name>-<8 hex>`, and Storage
 *    fakes), each older than `temp_age_hours`.
 *  - run: finished runs older than `run_retention_days`, removed through
 *    RunDeletion so its refusals and its audit line apply.
 *
 * ## What never goes
 *
 * A run a lab certificate cites, a run queued or running, a run a calibration,
 * an RSI session or the judging record holds (RunDeletion refuses each), and
 * the latest `keep_latest_runs` runs of every test. Nothing outside the lab's
 * storage directory: every path is checked by SafePaths, which refuses a link
 * and a path that resolves outside, and never follows a link inside a tree.
 * Not swept at all: the shared lanes python-venv, rust-target, fixtures, site assets and fonts,
 * logs, certificates and backups; Records > Storage shows their size.
 *
 * ## Never silent
 *
 * Every sweep is a lab_gc_sweeps row with every path removed, kept or failed,
 * counts and bytes per category. A candidate record that cannot be read keeps
 * every candidate and is an error, not a guess. A failed deletion, a sweep that
 * never finished, a stale sweep and a nearly full drive all reach the "Needs
 * you?" banner (OwnerAttention).
 */
final class LabGc
{
    public const CATEGORIES = ['cache' => 'Build caches', 'temp' => 'Temp and scratch', 'run' => 'Old runs'];

    /** Storage usage by category: the first prefix (relative to storage/) that matches a file wins. */
    public const USAGE = [
        'Run artifacts' => ['app/kit-site/runs', 'app/private/site-captures', 'app/judging', 'app/lab-artifacts'],
        'Build caches' => ['app/kit-site/golden', 'app/kit-site/candidates', 'app/sidecar', 'app/passkeys', 'app/cowork', 'app/agent-chat', 'app/cli', 'app/fun-lab', 'app/sign', 'app/template', 'app/pixel', 'app/graph', 'app/map', 'app/screens', 'app/http-guard', 'app/git-adapter', 'app/laravel-jobs', 'app/laravel-host', 'app/connector-forward', 'app/language-twins'],
        'Lane runtimes (Python, Rust)' => ['app/lanes/python-venv', 'app/lanes/rust-target'],
        'Temp and scratch' => ['app/lanes/tmp', 'framework/testing'],
        'Site assets and fonts' => ['app/private/site-assets', 'app/private/site-fonts', 'app/private/site-asset-import-backups'],
        'Logs' => ['logs'],
        'Certificates' => ['lab-certificates'],
        'Database backups' => ['app/backups'],
    ];

    /** A test suite scratch directory: `lab-0a1b2c3d`, `cowork-…`, `starter-…` (bin2hex of 4 random bytes). */
    private const TEST_SCRATCH = '/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*-[0-9a-f]{8}\z/';

    public function __construct(private readonly RunDeletion $runs, private readonly DiskSpace $disk) {}

    /**
     * @return array{keep_latest_runs:int, run_retention_days:float, cache_idle_days:float, temp_age_hours:float, guard_free_gb:float, urgent_cooldown_minutes:int}
     */
    public function settings(bool $urgent = false): array
    {
        $gc = (array) config('lab.gc');
        $u = $urgent ? (array) ($gc['urgent'] ?? []) : [];

        return [
            'keep_latest_runs' => max(0, (int) ($gc['keep_latest_runs'] ?? 5)),
            'run_retention_days' => (float) ($u['run_retention_days'] ?? $gc['run_retention_days'] ?? 30),
            'cache_idle_days' => (float) ($u['cache_idle_days'] ?? $gc['cache_idle_days'] ?? 7),
            'temp_age_hours' => (float) ($u['temp_age_hours'] ?? $gc['temp_age_hours'] ?? 24),
            'guard_free_gb' => (float) ($gc['guard_free_gb'] ?? 20),
            'urgent_cooldown_minutes' => (int) ($gc['urgent_cooldown_minutes'] ?? 60),
        ];
    }

    /** @return array{path:string, free:?float, total:?float, threshold:float, below:?bool} */
    public function disk(): array
    {
        $path = storage_path();
        $free = $this->disk->free($path);
        $threshold = $this->settings()['guard_free_gb'] * 1024 ** 3;

        return ['path' => SafePaths::norm($path), 'free' => $free, 'total' => $this->disk->total($path), 'threshold' => $threshold,
            'below' => $free === null ? null : $free < $threshold];
    }

    /**
     * What a sweep would remove and keep, and why.
     *
     * @return array{urgent:bool, settings:array<string,mixed>, remove:list<array<string,mixed>>, keep:list<array<string,mixed>>, errors:list<string>, totals:array<string,array{items:int,bytes:int}>, usage:list<array{category:string,bytes:int,files:int}>}
     */
    public function plan(bool $urgent = false, bool $usage = true): array
    {
        $this->refuseTheRealLabUnderTest();
        $settings = $this->settings($urgent);
        $safe = new SafePaths(storage_path());
        $out = ['remove' => [], 'keep' => [], 'errors' => []];

        $this->caches($settings, $safe, $out);
        $this->temp($settings, $safe, $out);
        $this->oldRuns($settings, $out);

        $totals = [];
        foreach (array_keys(self::CATEGORIES) as $c) {
            $items = array_filter($out['remove'], static fn (array $i): bool => $i['category'] === $c);
            $totals[$c] = ['items' => count($items), 'bytes' => array_sum(array_column($items, 'bytes'))];
        }

        return ['urgent' => $urgent, 'settings' => $settings] + $out + ['totals' => $totals, 'usage' => $usage ? $this->usage() : []];
    }

    /** Plan, store it as the preview Records > Storage shows, and prune old previews. @return array<string,mixed> */
    public function dryRun(?string $actor = null): array
    {
        $started = now();
        $plan = $this->plan();
        $disk = $this->disk();
        $id = DB::table('lab_gc_sweeps')->insertGetId([
            'mode' => 'dry-run', 'status' => $plan['errors'] === [] ? 'ok' : 'partial', 'started_at' => $started, 'finished_at' => now(),
            'disk_free_before' => self::int($disk['free']), 'disk_free_after' => self::int($disk['free']), 'disk_total' => self::int($disk['total']),
            'freed_bytes' => 0, 'actor' => $actor, 'report' => self::json($plan + ['disk' => $disk]),
        ]);
        $keep = max(1, (int) config('lab.gc.keep_reports', 48));
        $old = DB::table('lab_gc_sweeps')->where('mode', 'dry-run')->orderByDesc('id')->skip($keep)->take(PHP_INT_MAX)->pluck('id');
        if ($old->isNotEmpty()) {
            DB::table('lab_gc_sweeps')->whereIn('id', $old)->delete();
        }

        return ['id' => $id] + $plan + ['disk' => $disk];
    }

    /**
     * Sweep: remove what the plan says, record every outcome.
     *
     * @param  'daily'|'manual'|'urgent'  $mode
     * @return array<string,mixed> the sweep's report, with `id`, `status` and `freed_bytes`
     *
     * @throws RuntimeException another sweep holds the lock
     */
    public function sweep(string $mode, ?string $actor = null): array
    {
        $this->refuseTheRealLabUnderTest();
        $lockFile = storage_path('app/gc.lock');
        if (! is_dir(dirname($lockFile))) {
            mkdir(dirname($lockFile), 0o775, true);
        }
        $lock = fopen($lockFile, 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $lock !== false && fclose($lock);
            throw new RuntimeException('Another storage sweep is running (app/gc.lock is held). Nothing was removed.');
        }

        $before = $this->disk();
        $id = DB::table('lab_gc_sweeps')->insertGetId([
            'mode' => $mode, 'status' => 'running', 'started_at' => now(), 'disk_free_before' => self::int($before['free']),
            'disk_total' => self::int($before['total']), 'actor' => $actor, 'report' => '{}',
        ]);

        try {
            $plan = $this->plan($mode === 'urgent', false);
            $safe = new SafePaths(storage_path());
            $done = [];
            foreach ($plan['remove'] as $item) {
                $done[] = $this->remove($item, $safe, $actor, $id, $mode);
            }

            $counts = [];
            foreach (array_keys(self::CATEGORIES) as $c) {
                $mine = array_filter($done, static fn (array $d): bool => $d['category'] === $c);
                $counts[$c] = [
                    'removed' => count(array_filter($mine, static fn (array $d): bool => $d['result'] === 'removed')),
                    'kept' => count(array_filter($mine, static fn (array $d): bool => $d['result'] === 'kept')),
                    'failed' => count(array_filter($mine, static fn (array $d): bool => $d['result'] === 'failed')),
                    'bytes' => array_sum(array_map(static fn (array $d): int => $d['result'] === 'removed' ? $d['bytes'] : 0, $mine)),
                ];
            }
            $errors = [...$plan['errors'], ...array_map(static fn (array $d): string => (string) $d['error'], array_values(array_filter($done, static fn (array $d): bool => $d['result'] === 'failed')))];
            $freed = array_sum(array_column($counts, 'bytes'));
            $after = $this->disk();
            $report = ['urgent' => $plan['urgent'], 'settings' => $plan['settings'], 'counts' => $counts, 'remove' => $plan['remove'], 'keep' => $plan['keep'],
                'done' => $done, 'errors' => $errors, 'usage' => $this->usage(), 'disk' => $after];
            $status = $errors === [] ? 'ok' : 'partial';
            DB::table('lab_gc_sweeps')->where('id', $id)->update(['status' => $status, 'finished_at' => now(), 'freed_bytes' => $freed,
                'disk_free_after' => self::int($after['free']), 'report' => self::json($report)]);
            Log::log($status === 'ok' ? 'info' : 'warning', "lab:gc {$mode} sweep #{$id}: freed {$freed} bytes", ['counts' => $counts, 'errors' => $errors]);

            return ['id' => $id, 'mode' => $mode, 'status' => $status, 'freed_bytes' => $freed] + $report;
        } catch (Throwable $e) {
            DB::table('lab_gc_sweeps')->where('id', $id)->update(['status' => 'failed', 'finished_at' => now(),
                'report' => self::json(['errors' => ['The sweep stopped: '.$e->getMessage()], 'counts' => [], 'remove' => [], 'keep' => [], 'done' => []])]);
            report($e);

            throw $e;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The disk guard: below the threshold, one urgent sweep (then a cooldown).
     *
     * @return array{disk: array<string,mixed>, swept: ?array<string,mixed>, cooling: ?array<string,mixed>, after: ?array<string,mixed>}
     */
    public function guard(?string $actor = null): array
    {
        $disk = $this->disk();
        if ($disk['free'] === null) {
            throw new RuntimeException("Could not read the free space on the drive holding {$disk['path']}.");
        }
        if (! $disk['below']) {
            return ['disk' => $disk, 'swept' => null, 'cooling' => null, 'after' => null];
        }
        $cooldown = $this->settings()['urgent_cooldown_minutes'];
        $last = DB::table('lab_gc_sweeps')->where('mode', 'urgent')->where('started_at', '>=', now()->subMinutes($cooldown))->orderByDesc('id')->first();
        if ($last !== null) {
            return ['disk' => $disk, 'swept' => null, 'cooling' => (array) $last, 'after' => null];
        }
        $swept = $this->sweep('urgent', $actor);

        return ['disk' => $disk, 'swept' => $swept, 'cooling' => null, 'after' => $this->disk()];
    }

    /** @return array<string,mixed>|null the newest row of a mode set, decoded */
    public static function latest(array $modes): ?array
    {
        $row = DB::table('lab_gc_sweeps')->whereIn('mode', $modes)->orderByDesc('id')->first();

        return $row === null ? null : self::decode($row);
    }

    /** @return list<array<string,mixed>> real sweeps, newest first */
    public static function history(int $limit = 20): array
    {
        return DB::table('lab_gc_sweeps')->where('mode', '!=', 'dry-run')->orderByDesc('id')->limit($limit)->get()
            ->map(static fn (object $r): array => self::decode($r))->all();
    }

    /** @return array<string,mixed> */
    public static function decode(object $row): array
    {
        return ['id' => (int) $row->id, 'mode' => (string) $row->mode, 'status' => (string) $row->status, 'started_at' => (string) $row->started_at,
            'finished_at' => $row->finished_at === null ? null : (string) $row->finished_at, 'freed_bytes' => (int) $row->freed_bytes,
            'disk_free_before' => $row->disk_free_before === null ? null : (int) $row->disk_free_before,
            'disk_free_after' => $row->disk_free_after === null ? null : (int) $row->disk_free_after, 'actor' => $row->actor]
            + (json_decode((string) $row->report, true) ?: []);
    }

    // ---- planning -----------------------------------------------------------

    /** @param array{remove:list<array<string,mixed>>, keep:list<array<string,mixed>>, errors:list<string>} $out */
    private function caches(array $s, SafePaths $safe, array &$out): void
    {
        $idle = $s['cache_idle_days'] * 86400;

        // fancy-sockets trees, one per commit.
        $current = strtolower((string) config('lab.cowork.sockets.commit', ''));
        foreach (self::entries(self::root('lab.cowork.root').'/sockets', true) as $dir) {
            if (! $this->contain($safe, $dir, 'cache', 'fancy-sockets build', $out)) {
                continue;
            }
            if (strtolower(basename($dir)) === $current) {
                $out['keep'][] = self::kept('cache', 'fancy-sockets build', $dir, 'the configured fancy-sockets commit (lab.cowork.sockets.commit)');
            } else {
                $this->byAge($dir, $idle, 'cache', 'fancy-sockets build', 'unused for', $out);
            }
        }

        // Golden kit hosts and the benchmark hosts: the newest is the one in use.
        $screens = ScreensPackages::availableRoot();
        $groups = [
            ['dir' => self::root('lab.kit_site.root').'/golden', 'kind' => 'golden kit host', 'locks' => true],
            ['dir' => self::root('lab.sidecar.root').'/hosts', 'kind' => 'sidecar host', 'locks' => false],
            ['dir' => self::root('lab.passkeys.root').'/hosts', 'kind' => 'passkeys host', 'locks' => false],
            ['dir' => self::root('lab.cowork.root').'/hosts', 'kind' => 'cowork host', 'locks' => false],
            ['dir' => self::root('lab.agent_chat.root').'/hosts', 'kind' => 'agent-chat host', 'locks' => false],
            ['dir' => self::root('lab.fun_lab.root').'/hosts', 'kind' => 'fun-lab host', 'locks' => false],
            ['dir' => self::root('lab.sign.root').'/hosts', 'kind' => 'sign host', 'locks' => false],
            ['dir' => self::root('lab.pixel.root').'/hosts', 'kind' => 'pixel host', 'locks' => false],
            ['dir' => self::root('lab.map.root').'/fixture', 'kind' => 'map fixture', 'locks' => false],
            ['dir' => self::root('lab.http_guard.root').'/hosts', 'kind' => 'http-guard host', 'locks' => false],
            ['dir' => self::root('lab.git_adapter.root').'/hosts', 'kind' => 'git-adapter host', 'locks' => false],
            ['dir' => self::root('lab.git_adapter.root').'/fixture', 'kind' => 'git-adapter fixture', 'locks' => false],
            ['dir' => self::root('lab.laravel_jobs.root').'/hosts', 'kind' => 'laravel-jobs host', 'locks' => false],
            ['dir' => self::root('lab.laravel_jobs.root').'/fixture', 'kind' => 'job-board peer fixture', 'locks' => false],
            // One root per laravel-host package, so each keeps its own newest host.
            ...array_map(static fn (string $repo): array => ['dir' => LaravelHostPackages::root($repo).'/hosts', 'kind' => $repo.' host', 'locks' => false],
                array_keys(LaravelHostPackages::all())),
            ['dir' => self::root('lab.connector_forward.root').'/hosts', 'kind' => 'connector-forward host', 'locks' => false],
            ['dir' => self::root('lab.connector_forward.root').'/fixture', 'kind' => 'connector-forward fixture', 'locks' => false],
            // One root per language-twins family, so each keeps its own newest project.
            ...array_merge(...array_map(static fn (string $family): array => [
                ['dir' => self::root('lab.language_twins.root').'/'.$family.'/hosts', 'kind' => $family.' twins PHP project', 'locks' => false],
                ['dir' => self::root('lab.language_twins.root').'/'.$family.'/fixture', 'kind' => $family.' twins Node project', 'locks' => false],
            ], TwinPackages::families())),
            ...($screens === null ? [] : [['dir' => rtrim($screens, '/\\').'/fixture', 'kind' => 'screens fixture', 'locks' => false]]),
        ];
        foreach ($groups as $g) {
            $dirs = array_values(array_filter(self::entries($g['dir'], true), static fn (string $d): bool => ! str_ends_with($d, '.building')));
            usort($dirs, static fn (string $a, string $b): int => self::lastUsed($b) <=> self::lastUsed($a));
            foreach ($dirs as $i => $dir) {
                if (! $this->contain($safe, $dir, 'cache', $g['kind'], $out)) {
                    continue;
                }
                if ($this->keepScreens($dir, 'cache', $g['kind'], $out)) {
                    continue;
                }
                if ($i === 0) {
                    $out['keep'][] = self::kept('cache', $g['kind'], $dir, 'the newest build, the one runs use');

                    continue;
                }
                $lock = $g['locks'] && is_file($dir.'.lock') ? $dir.'.lock' : null;
                if ($lock !== null && ! self::lockFree($lock)) {
                    $out['keep'][] = self::kept('cache', $g['kind'], $dir, 'a run is serving it (its lock is held)');

                    continue;
                }
                $this->byAge($dir, $idle, 'cache', $g['kind'], 'unused for', $out, ['lock' => $lock, 'also' => $lock]);
            }
        }

        // Candidate tarballs and trees nothing names.
        $refs = [];
        foreach ([self::root('lab.kit_site.root').'/candidates.json', (string) config('lab.certify.candidates')] as $file) {
            if (! is_file($file)) {
                continue;
            }
            $data = json_decode((string) file_get_contents($file), true);
            if (! is_array($data)) {
                $out['errors'][] = 'Could not read the candidate record '.SafePaths::norm($file).' ('.(json_last_error_msg()).'), so every candidate is kept until it is fixed.';

                return;
            }
            array_walk_recursive($data, static function ($v) use (&$refs): void {
                if (is_string($v) && (str_contains($v, '/') || str_contains($v, '\\'))) {
                    $refs[] = strtolower(SafePaths::norm($v));
                    $real = realpath($v);
                    if ($real !== false) {
                        $refs[] = strtolower(SafePaths::norm($real));
                    }
                }
            });
        }
        foreach (array_unique([self::root('lab.kit_site.root').'/candidates', ...SidecarCandidates::candidateRoots()]) as $base) {
            foreach (self::entries($base, false) as $entry) {
                $nested = is_dir($entry) && ! SafePaths::isLink($entry) && in_array(basename($entry), ['composer', 'src', 'starter'], true);
                foreach ($nested ? self::entries($entry, false) : [$entry] as $candidate) {
                    if (! $this->contain($safe, $candidate, 'cache', 'candidate build', $out)) {
                        continue;
                    }
                    if ($this->keepScreens($candidate, 'cache', 'candidate build', $out)) {
                        continue;
                    }
                    if (self::named($candidate, $refs)) {
                        $out['keep'][] = self::kept('cache', 'candidate build', $candidate, 'an installed candidate: a candidate record names it');
                    } else {
                        $this->byAge($candidate, $idle, 'cache', 'candidate build', 'no candidate record names it, unused for', $out);
                    }
                }
            }
        }
    }

    /** @param array{remove:list<array<string,mixed>>, keep:list<array<string,mixed>>, errors:list<string>} $out */
    private function temp(array $s, SafePaths $safe, array &$out): void
    {
        $age = $s['temp_age_hours'] * 3600;

        $building = [
            [self::root('lab.kit_site.root').'/golden', self::root('lab.kit_site.root').'/build.lock'],
            [self::root('lab.sidecar.root').'/hosts', self::root('lab.sidecar.root').'/build.lock'],
            [self::root('lab.passkeys.root').'/hosts', self::root('lab.passkeys.root').'/build.lock'],
            [self::root('lab.cowork.root').'/hosts', self::root('lab.cowork.root').'/build.lock'],
            [self::root('lab.agent_chat.root').'/hosts', self::root('lab.agent_chat.root').'/build.lock'],
            [self::root('lab.laravel_jobs.root').'/fixture', self::root('lab.laravel_jobs.root').'/peer-runtime.lock'],
        ];
        foreach ($building as [$dir, $lockFile]) {
            foreach (self::entries($dir, true) as $tree) {
                if (! str_ends_with($tree, '.building') || ! $this->contain($safe, $tree, 'temp', 'abandoned build', $out)) {
                    continue;
                }
                $lock = is_file($lockFile) ? $lockFile : null;
                if ($lock !== null && ! self::lockFree($lock)) {
                    $out['keep'][] = self::kept('temp', 'abandoned build', $tree, 'a build is in progress (the build lock is held)');

                    continue;
                }
                $this->byAge($tree, $age, 'temp', 'abandoned build', 'left behind by a build that never finished,', $out, ['lock' => $lock]);
            }
        }

        foreach (self::entries(storage_path('app/lanes/tmp'), false) as $file) {
            if ($this->contain($safe, $file, 'temp', 'lane scratch', $out)) {
                $this->byAge($file, $age, 'temp', 'lane scratch', 'a lane process\'s leftover output, untouched for', $out);
            }
        }

        foreach (self::entries(self::root('lab.language_twins.root').'/workspace', true) as $dir) {
            if ($this->contain($safe, $dir, 'temp', 'language-twins git workspace', $out)) {
                $this->byAge($dir, $age, 'temp', 'language-twins git workspace', 'a stopped lane\'s repositories, untouched for', $out);
            }
        }

        $testing = storage_path('framework/testing');
        foreach (self::entries($testing, true) as $dir) {
            if (preg_match(self::TEST_SCRATCH, basename($dir)) === 1 && $this->contain($safe, $dir, 'temp', 'test scratch', $out)) {
                $this->byAge($dir, $age, 'temp', 'test scratch', 'a test run\'s scratch directory, untouched for', $out);
            }
        }
        foreach (self::entries($testing.'/disks', true) as $dir) {
            if ($this->contain($safe, $dir, 'temp', 'test scratch', $out)) {
                $this->byAge($dir, $age, 'temp', 'test scratch', 'a faked test disk, untouched for', $out);
            }
        }
    }

    /** @param array{remove:list<array<string,mixed>>, keep:list<array<string,mixed>>, errors:list<string>} $out */
    private function oldRuns(array $s, array &$out): void
    {
        $cutoff = now()->subSeconds((int) round($s['run_retention_days'] * 86400));
        $n = $s['keep_latest_runs'];
        $latest = [];
        foreach (DB::table('lab_runs')->orderByDesc('id')->get(['id', 'test_id']) as $r) {
            $t = (int) $r->test_id;
            $latest[$t] ??= [];
            if (count($latest[$t]) < $n) {
                $latest[$t][] = (int) $r->id;
            }
        }
        $old = DB::table('lab_runs')->whereRaw('COALESCE(finished_at, created_at) < ?', [$cutoff])->orderBy('id')->get(['id', 'test_id', 'state', 'lab']);
        foreach ($old as $run) {
            $id = (int) $run->id;
            $base = ['category' => 'run', 'kind' => 'run', 'run_id' => $id, 'test_id' => (int) $run->test_id, 'lab' => (string) $run->lab, 'path' => null];
            if (in_array($run->state, ['running', 'queued'], true)) {
                $out['keep'][] = $base + ['why' => "Run {$id} is still running (or queued)."];

                continue;
            }
            if (in_array($id, $latest[(int) $run->test_id] ?? [], true)) {
                $out['keep'][] = $base + ['why' => "One of the latest {$n} runs of test #{$run->test_id}."];

                continue;
            }
            try {
                $plan = $this->runs->plan($id);
            } catch (Throwable $e) {
                $out['errors'][] = "Could not plan run {$id}: ".$e->getMessage();

                continue;
            }
            if ($plan['refusals'] !== []) {
                $out['keep'][] = $base + ['why' => implode(' ', $plan['refusals'])];

                continue;
            }
            $out['remove'][] = $base + ['files' => array_sum(array_column($plan['paths'], 'files')), 'bytes' => array_sum(array_column($plan['paths'], 'bytes')),
                'rows' => array_sum($plan['rows']), 'why' => 'finished more than '.self::days($s['run_retention_days']).' ago and not one of the latest '.$n.' of its test'];
        }
    }

    // ---- removing -----------------------------------------------------------

    /**
     * @param  array<string,mixed>  $item
     * @return array<string,mixed>
     */
    private function remove(array $item, SafePaths $safe, ?string $actor, int $sweepId, string $mode): array
    {
        $done = ['category' => $item['category'], 'kind' => $item['kind'], 'path' => $item['path'], 'run_id' => $item['run_id'] ?? null, 'bytes' => 0, 'files' => 0];
        if ($item['category'] === 'run') {
            try {
                $summary = $this->runs->delete((int) $item['run_id'], 'gc', $actor ?? 'lab:gc', "storage sweep #{$sweepId}, {$mode}");

                return $done + ['bytes' => (int) $summary['bytes'], 'files' => (int) $summary['files'], 'result' => $summary['failed'] === [] ? 'removed' : 'failed',
                    'error' => $summary['failed'] === [] ? null : 'run '.$item['run_id'].': could not remove '.implode(', ', $summary['failed'])];
            } catch (RunNotDeletable $e) {
                return $done + ['result' => 'kept', 'error' => null, 'why' => implode(' ', $e->reasons)];
            } catch (Throwable $e) {
                return $done + ['result' => 'failed', 'error' => 'run '.$item['run_id'].': '.$e->getMessage()];
            }
        }

        $handles = [];
        $screens = ScreensRetention::owns((string) $item['path']);
        $locks = array_values(array_unique([...(is_string($item['lock'] ?? null) ? [$item['lock']] : []), ...($screens ? ScreensRetention::locks() : [])]));
        foreach ($locks as $file) {
            $handle = @fopen($file, 'c');
            if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB)) {
                $handle !== false && fclose($handle);
                foreach ($handles as $held) {
                    flock($held, LOCK_UN);
                    fclose($held);
                }

                return $done + ['result' => 'kept', 'error' => null, 'why' => 'its lock was taken while the sweep ran'];
            }
            $handles[] = $handle;
        }
        try {
            if ($screens && ($why = ScreensRetention::reason((string) $item['path'])) !== null) {
                return $done + ['result' => 'kept', 'error' => null, 'why' => $why];
            }
            $r = $safe->delete((string) $item['path']);
            if ($r['ok'] && is_string($item['also'] ?? null) && is_file($item['also'])) {
                foreach ($handles as $held) {
                    flock($held, LOCK_UN);
                    fclose($held);
                }
                $handles = [];
                @unlink($item['also']);
            }

            return ['bytes' => $r['bytes'], 'files' => $r['files'], 'result' => $r['ok'] ? 'removed' : 'failed', 'error' => $r['error']] + $done;
        } finally {
            foreach ($handles as $held) {
                flock($held, LOCK_UN);
                fclose($held);
            }
        }
    }

    // ---- helpers ------------------------------------------------------------

    private function keepScreens(string $path, string $category, string $kind, array &$out): bool
    {
        if (! ScreensRetention::owns($path)) {
            return false;
        }
        $why = ScreensRetention::reason($path);
        foreach (ScreensRetention::locks() as $lock) {
            if (! self::lockFree($lock)) {
                $why = 'a Screens fixture build or candidate installation is in progress';
            }
        }
        if ($why === null) {
            return false;
        }
        $out['keep'][] = self::kept($category, $kind, $path, $why);

        return true;
    }

    /** @param array{remove:list<array<string,mixed>>, keep:list<array<string,mixed>>, errors:list<string>} $out */
    private function contain(SafePaths $safe, string $path, string $category, string $kind, array &$out): bool
    {
        $check = $safe->check($path);
        if ($check['real'] === null) {
            $out['keep'][] = self::kept($category, $kind, $path, 'Refused: '.$check['why']);

            return false;
        }

        return true;
    }

    /**
     * @param  array{remove:list<array<string,mixed>>, keep:list<array<string,mixed>>, errors:list<string>}  $out
     * @param  array<string,mixed>  $extra
     */
    private function byAge(string $path, float $limit, string $category, string $kind, string $because, array &$out, array $extra = []): void
    {
        $age = time() - self::lastUsed($path);
        if ($age < $limit) {
            $out['keep'][] = self::kept($category, $kind, $path, 'used '.self::ago($age).' ago, inside the '.self::ago((int) $limit).' limit');

            return;
        }
        [$files, $bytes] = SafePaths::measure($path);
        $out['remove'][] = ['category' => $category, 'kind' => $kind, 'path' => SafePaths::norm($path), 'files' => $files, 'bytes' => $bytes,
            'why' => $because.' '.self::ago($age)] + $extra;
    }

    /** @return array<string,mixed> */
    private static function kept(string $category, string $kind, string $path, string $why): array
    {
        return ['category' => $category, 'kind' => $kind, 'path' => SafePaths::norm($path), 'why' => $why];
    }

    /** The newest mtime of the path and its immediate children (a `.last-used` stamp included). */
    public static function lastUsed(string $path): int
    {
        $t = (int) @filemtime($path);
        if (is_dir($path) && ! SafePaths::isLink($path)) {
            foreach (@scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    $t = max($t, (int) @filemtime($path.'/'.$name));
                }
            }
        }

        return $t;
    }

    /** Stamp a cache as used now (its writers call this when they reuse it). */
    public static function touch(string $dir): void
    {
        if (is_dir($dir)) {
            @touch($dir.'/.last-used');
        }
    }

    /** @return list<string> entries of a directory, or [] when it does not exist */
    private static function entries(string $dir, bool $dirsOnly): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $p = SafePaths::norm($dir).'/'.$name;
            if (! $dirsOnly || is_dir($p) || is_link($p)) {
                if ($dirsOnly && ! is_dir($p) && ! SafePaths::isLink($p)) {
                    continue;
                }
                $out[] = $p;
            }
        }

        return $out;
    }

    /** @param list<string> $refs */
    private static function named(string $path, array $refs): bool
    {
        $forms = [strtolower(SafePaths::norm($path))];
        $real = realpath($path);
        if ($real !== false) {
            $forms[] = strtolower(SafePaths::norm($real));
        }
        foreach ($forms as $p) {
            foreach ($refs as $ref) {
                if ($ref === $p || str_starts_with($ref, $p.'/') || str_starts_with($p, $ref.'/')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function lockFree(string $file): bool
    {
        $h = @fopen($file, 'c');
        if ($h === false) {
            return false;
        }
        $free = flock($h, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($h, LOCK_UN);
        }
        fclose($h);

        return $free;
    }

    private static function root(string $key): string
    {
        return SafePaths::norm((string) config($key));
    }

    /** @return list<array{category:string, bytes:int, files:int}> */
    private function usage(): array
    {
        $root = SafePaths::norm((string) realpath(storage_path()));
        $sizes = array_fill_keys([...array_keys(self::USAGE), 'Everything else'], ['bytes' => 0, 'files' => 0]);
        $prefixes = [];
        foreach (self::USAGE as $label => $list) {
            foreach ($list as $p) {
                $prefixes[strtolower($p)] = $label;
            }
        }
        SafePaths::walk($root, static function (string $file) use ($root, $prefixes, &$sizes): void {
            $rel = strtolower(substr(SafePaths::norm($file), strlen($root) + 1));
            $label = 'Everything else';
            foreach ($prefixes as $p => $l) {
                if ($rel === $p || str_starts_with($rel, $p.'/')) {
                    $label = $l;
                    break;
                }
            }
            $sizes[$label]['bytes'] += (int) @filesize($file);
            $sizes[$label]['files']++;
        });

        return array_map(static fn (string $c, array $v): array => ['category' => $c] + $v, array_keys($sizes), $sizes);
    }

    /**
     * Under the test environment, the lab storage must be a test's own root:
     * a sweep there is a sweep of the live lab.
     */
    private function refuseTheRealLabUnderTest(): void
    {
        if (! app()->environment('testing')) {
            return;
        }
        $mine = realpath(storage_path());
        $real = realpath(base_path('storage'));
        if ($mine === false || ($real !== false && strtolower(SafePaths::norm($mine)) === strtolower(SafePaths::norm($real)))) {
            throw new RuntimeException('Refused: a test asked lab:gc to sweep the real lab storage. Point useStoragePath() at the test\'s own root.');
        }
    }

    private static function ago(int $seconds): string
    {
        return $seconds >= 86400 ? round($seconds / 86400, 1).' days' : round($seconds / 3600, 1).' hours';
    }

    private static function days(float $days): string
    {
        return rtrim(rtrim(number_format($days, 1), '0'), '.').' days';
    }

    private static function int(?float $v): ?int
    {
        return $v === null ? null : (int) $v;
    }

    /** @param array<string,mixed> $v */
    private static function json(array $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
