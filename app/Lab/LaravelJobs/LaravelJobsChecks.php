<?php

declare(strict_types=1);

namespace App\Lab\LaravelJobs;

/**
 * Judges one `laravel-jobs` capture (LaravelJobsRunner::capture): what the
 * in-process driver (lanes/laravel-jobs/drive.php) observed for every scenario,
 * what the client leg (lanes/laravel-jobs/drive.mjs) got back over HTTP from
 * the served host, whether the seeded fixture was visible to that server, and
 * what `/up` answered.
 *
 * Every expectation is written here by hand from laravel-jobs-reference's
 * tests (scenarios.json names which test each scenario was); nothing is taken
 * from a run and replayed. Runners capture and checks judge, so a fixture can
 * be re-judged without a host.
 *
 * A step is one of three things:
 *
 * - **pass**: everything it looked at met the expectation, and it looked at
 *   something;
 * - **fail**: a problem was observed (a scenario never observed is a problem);
 * - **unknown**: the step could not be judged and nothing it did judge failed.
 *   Three causes, each a way a check would otherwise pass or fail for the
 *   wrong reason: the seeded posting was not visible over HTTP (a server
 *   reading the wrong database looks exactly like a broken `visible()` scope),
 *   the canary could not see a 404 (every "not 404" would then be vacuous), or
 *   the narrowed employer still carried the gate column (the narrowed-select
 *   case would then test nothing). An unknown step never counts as a pass.
 */
final class LaravelJobsChecks
{
    public const STEPS = [
        'publish-gate', 'candidate-identity', 'events-wire', 'listener-isolation', 'resume-access',
        'public-board', 'route-agreement', 'host-boots', 'versions',
    ];

    /** Steps whose evidence comes (wholly or partly) from the served host. */
    private const LIVE = ['candidate-identity', 'public-board', 'route-agreement'];

    /**
     * @param  array<string,mixed>  $run
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string, unknown?:bool}>}
     */
    public static function evaluate(array $run): array
    {
        $doc = LaravelJobsScenarios::load();
        $problems = array_fill_keys(self::STEPS, []);
        $unknown = array_fill_keys(self::STEPS, []);
        $looked = array_fill_keys(self::STEPS, 0);
        $scenarios = (array) ($run['inproc']['scenarios'] ?? []);
        $http = (array) ($run['http'] ?? []);
        $secrets = (array) $doc['secrets'];

        // One in-process observation: null (and a problem) when it never arrived or threw.
        $obs = static function (string $step, string $id) use ($scenarios, &$problems, &$looked): ?array {
            $looked[$step]++;
            $o = $scenarios[$id] ?? null;
            if (! is_array($o)) {
                $problems[$step][] = "{$id}: never observed";

                return null;
            }
            if (isset($o['error'])) {
                $problems[$step][] = "{$id}: threw ".self::short((string) $o['error']);

                return null;
            }

            return $o;
        };
        $is = static function (string $step, string $id, mixed $got, mixed $want, string $why) use (&$problems): void {
            if ($got !== $want) {
                $problems[$step][] = "{$id}: ".$why.' (got '.self::short($got).')';
            }
        };
        $leaks = static fn (string $body): array => array_values(array_filter($secrets, static fn (string $s): bool => $s !== '' && str_contains($body, $s)));

        $visible = ($run['fixture_visible'] ?? null) === true;
        if (! $visible) {
            foreach (self::LIVE as $step) {
                $unknown[$step][] = 'the seeded posting was not visible over HTTP, so the server is not reading the run\'s database: nothing it answered measures the package';
            }
        }

        // ---------------------------------------------------- publish-gate (defect 1)
        $s = 'publish-gate';
        foreach (['gate-narrowed-pending' => false, 'gate-narrowed-approved' => true] as $id => $allows) {
            if (($o = $obs($s, $id)) !== null) {
                if (($o['narrowed_has_column'] ?? null) !== false) {
                    $unknown[$s][] = "{$id}: the narrowed employer still carried the gate column, so the narrowed-select case tested nothing";
                } else {
                    $is($s, $id, $o['allows'] ?? null, $allows, $allows
                        ? 'a narrowed APPROVED employer must still be allowed; denying it is a silent lockout'
                        : 'a select() that omits the gate column must not switch moderation off for a pending employer');
                }
            }
        }
        if (($o = $obs($s, 'gate-loaded')) !== null) {
            $is($s, 'gate-loaded', $o['pending_allows'] ?? null, false, 'a fully loaded pending employer must be refused');
            $is($s, 'gate-loaded', $o['approved_allows'] ?? null, true, 'a fully loaded approved employer must be allowed');
        }
        if (($o = $obs($s, 'gate-app-default')) !== null) {
            $is($s, 'gate-app-default', (array_key_exists('column', $o) ? $o['column'] : 'absent'), null, 'the host ships employer_gate.column => null');
            $is($s, 'gate-app-default', $o['pending_allows'] ?? null, true, 'with gating off, a pending employer publishes');
        }
        if (($o = $obs($s, 'gate-unknown-column')) !== null) {
            $is($s, 'gate-unknown-column', $o['allows'] ?? null, true, 'a gate column the table lacks stays forgiving (it warns)');
        }

        // --------------------------------------------- candidate-identity (defect 2)
        $s = 'candidate-identity';
        foreach (['identity-query' => 'a user_id in the query', 'identity-header' => 'an X-Candidate-Id header'] as $id => $what) {
            if (($o = $obs($s, $id)) !== null && ($o['status'] ?? null) === 200) {
                $problems[$s][] = "{$id}: an anonymous caller supplying {$what} was answered 200, as that candidate";
            }
        }
        if (($o = $obs($s, 'identity-secrets')) !== null && ($found = $leaks((string) ($o['body'] ?? ''))) !== []) {
            $problems[$s][] = 'identity-secrets: an unauthenticated response carried the candidate\'s '.implode(', ', array_keys(array_intersect($secrets, $found)));
        }
        if (($o = $obs($s, 'identity-withdraw')) !== null) {
            if (($o['status'] ?? null) === 200) {
                $problems[$s][] = 'identity-withdraw: an anonymous caller withdrew someone else\'s application (200)';
            }
            $is($s, 'identity-withdraw', $o['row_status'] ?? null, 'submitted', 'the application must still be submitted');
        }
        if (($o = $obs($s, 'identity-own')) !== null) {
            $is($s, 'identity-own', $o['status'] ?? null, 200, 'an authenticated candidate reads their own applications');
            $is($s, 'identity-own', $o['first_id'] ?? null, $o['expected_id'] ?? 'unset', 'the candidate\'s own application is listed');
        }
        if ($visible) {
            $spoof = (array) ($http['spoofing'] ?? []);
            foreach (['query' => 'a user_id in the query string', 'header' => 'an X-Candidate-Id header'] as $key => $what) {
                $looked[$s]++;
                $r = $spoof[$key] ?? null;
                if (! is_array($r)) {
                    $problems[$s][] = "live {$key}: never observed";

                    continue;
                }
                if (($r['status'] ?? null) !== 401) {
                    $problems[$s][] = "live {$key}: {$what} was answered ".self::short($r['status'] ?? null).', not 401';
                }
                if ($key === 'query' && str_contains((string) ($r['body'] ?? ''), 'resume_path')) {
                    $problems[$s][] = 'live query: the response carried resume_path';
                }
            }
            $looked[$s]++;
            $anon = $spoof['anonymous'] ?? null;
            if (! is_array($anon)) {
                $problems[$s][] = 'live anonymous: never observed';
            } elseif (str_contains((string) ($anon['body'] ?? ''), 'user_id')) {
                $problems[$s][] = 'live anonymous: the 401 tells the caller how to spoof (it mentions user_id)';
            }
        }

        // ------------------------------------------------------------- events-wire
        $s = 'events-wire';
        if (($o = $obs($s, 'events-notify')) !== null) {
            $is($s, 'events-notify', (array_key_exists('threw', $o) ? $o['threw'] : 'absent'), null, 'submitting through the real service must not throw');
            $sent = (array) ($o['sent'] ?? []);
            if (! in_array($o['employer'] ?? '', $sent, true)) {
                $problems[$s][] = 'events-notify: the employer was not notified through the real ApplicationService::submit() with events live';
            }
            if (array_diff($sent, [$o['employer'] ?? '']) !== []) {
                $problems[$s][] = 'events-notify: someone other than the employer was notified: '.self::short(array_values(array_diff($sent, [$o['employer'] ?? ''])));
            }
            $mail = (string) ($o['mail'] ?? '');
            if ($mail === '' && in_array($o['employer'] ?? '', $sent, true)) {
                $problems[$s][] = 'events-notify: the employer\'s mail rendered nothing to inspect';
            }
            $found = $leaks($mail);
            if (($o['candidate_email'] ?? '') !== '' && str_contains($mail, (string) $o['candidate_email'])) {
                $found[] = 'candidate_email';
            }
            if ($found !== []) {
                $problems[$s][] = 'events-notify: the mail carries the candidate\'s contact details or CV path: '.implode(', ', $found);
            }
        }
        if (($o = $obs($s, 'events-registered')) !== null && ! in_array($o['expected'] ?? '', (array) ($o['listeners'] ?? []), true)) {
            $problems[$s][] = 'events-registered: the host\'s listener is not registered for ApplicationSubmitted';
        }

        // ------------------------------------------------ listener-isolation (defect 3)
        $s = 'listener-isolation';
        if (($o = $obs($s, 'isolation-dead-mail')) !== null) {
            $is($s, 'isolation-dead-mail', (array_key_exists('threw', $o) ? $o['threw'] : 'absent'), null, 'a dead mail server must not fail the candidate\'s submission');
            $is($s, 'isolation-dead-mail', $o['row_exists'] ?? null, true, 'the application must survive a dead mail server');
        }
        if (($o = $obs($s, 'isolation-orphan')) !== null) {
            $is($s, 'isolation-orphan', (array_key_exists('threw', $o) ? $o['threw'] : 'absent'), null, 'an orphan posting must not fail the submission');
            $is($s, 'isolation-orphan', $o['row_exists'] ?? null, true, 'the application on an orphan posting must persist');
            $is($s, 'isolation-orphan', $o['row_status'] ?? null, 'submitted', 'the application on an orphan posting is submitted');
            $is($s, 'isolation-orphan', $o['sent'] ?? null, [], 'nobody is notified about an orphan posting');
        }
        if (($o = $obs($s, 'isolation-uncaught')) !== null) {
            $want = 'RuntimeException: '.$doc['uncaught_listener_message'];
            if (($o['threw'] ?? null) !== $want) {
                // The canary: the uncaught listener must actually have run, or a
                // surviving row proves nothing about where the event fires.
                $problems[$s][] = 'isolation-uncaught: the uncaught listener\'s throw was not observed (got '.self::short($o['threw'] ?? null).'), so the scenario did not exercise a listener that throws';
            }
            if (($o['row_exists'] ?? null) !== true) {
                $problems[$s][] = 'isolation-uncaught: a listener that throws destroyed the candidate\'s application: the event was dispatched inside the transaction';
            }
        }

        // ------------------------------------------------------------ resume-access
        $s = 'resume-access';
        if (($o = $obs($s, 'resume-persists')) !== null) {
            if (! is_string($o['path'] ?? null) || $o['path'] === '') {
                $problems[$s][] = 'resume-persists: no resume path was stored';
            } else {
                $is($s, 'resume-persists', $o['exists_on_local'] ?? null, true, 'the resume is on the private local disk');
                $is($s, 'resume-persists', $o['fresh_path'] ?? null, $o['path'], 'the path survives a round trip');
            }
        }
        if (($o = $obs($s, 'resume-not-public')) !== null) {
            $is($s, 'resume-not-public', $o['on_public_disk'] ?? null, false, 'a resume must never land on the public disk');
            // Not-200, never a pinned 403: ServeFile answers 403 locally and 404 in production.
            if (($o['storage_route_status'] ?? 200) === 200) {
                $problems[$s][] = 'resume-not-public: the private disk\'s storage route served the resume to an unsigned request';
            }
        }
        if (($o = $obs($s, 'resume-disk-routed')) !== null) {
            $is($s, 'resume-disk-routed', $o['serve'] ?? null, true, 'the local disk is served over HTTP (serve => true)');
            $is($s, 'resume-disk-routed', $o['route_exists'] ?? null, true, 'the storage.local route exists');
            $is($s, 'resume-disk-routed', $o['visibility'] ?? null, 'private', 'the local disk keeps private visibility, or the signature check is skipped');
        }
        foreach (['resume-candidate' => [200, 'the candidate who uploaded it may read it'], 'resume-employer' => [200, 'the employer it was sent to may read it'],
            'resume-stranger' => [404, 'anybody else gets 404, not 403 (a 403 confirms the application exists)'],
            'resume-missing-id' => [404, 'a missing id is the same 404 as one you may not read'],
            'resume-none' => [404, 'an application with no resume is a 404, not an error']] as $id => [$status, $why]) {
            if (($o = $obs($s, $id)) !== null) {
                $is($s, $id, $o['status'] ?? null, $status, $why);
            }
        }
        if (($o = $obs($s, 'resume-guest')) !== null) {
            $is($s, 'resume-guest', $o['status'] ?? null, 302, 'a guest is redirected');
            $is($s, 'resume-guest', $o['location'] ?? null, $o['login_url'] ?? 'unset', 'a guest is redirected to the host\'s login route');
        }

        // ------------------------------------------------------------- public-board
        $s = 'public-board';
        if ($visible) {
            $board = (array) ($http['board'] ?? []);
            $live = (array) $doc['live'];
            $looked[$s]++;
            $list = $board['list'] ?? null;
            if (! is_array($list) || ($list['status'] ?? null) !== 200) {
                $problems[$s][] = 'list: listPostings did not answer ('.self::short($list).')';
            } else {
                if (! in_array($live['published_slug'], (array) ($list['slugs'] ?? []), true)) {
                    $problems[$s][] = 'list: the published posting is not on the board';
                }
                if (in_array($live['draft_slug'], (array) ($list['slugs'] ?? []), true)) {
                    $problems[$s][] = 'list: the board lists a draft';
                }
            }
            $looked[$s]++;
            $get = $board['get'] ?? null;
            if (! is_array($get) || ($get['status'] ?? null) !== 200 || ($get['slug'] ?? null) !== $live['published_slug'] || ($get['title'] ?? null) !== $live['published_title']) {
                $problems[$s][] = 'get: getPosting by slug did not return the published posting ('.self::short($get).')';
            }
            foreach (['unknown' => 'an unknown slug is a 404, not a 500', 'draft' => 'a draft\'s slug is a 404'] as $key => $why) {
                $looked[$s]++;
                if (($board[$key]['status'] ?? null) !== 404) {
                    $problems[$s][] = "{$key}: {$why} (got ".self::short($board[$key]['status'] ?? null).')';
                }
            }
        }

        // ---------------------------------------------------------- route-agreement
        $s = 'route-agreement';
        if ($visible) {
            $canary = $http['canary']['status'] ?? null;
            if ($canary !== 404) {
                $unknown[$s][] = 'the canary could not see a 404 (got '.self::short($canary).'), so "not 404" would assert nothing';
            } else {
                foreach ((array) $doc['live']['client_methods'] as $method) {
                    $looked[$s]++;
                    $status = $http['routes'][$method]['status'] ?? null;
                    if (! is_int($status)) {
                        $problems[$s][] = "{$method}: never observed".(isset($http['routes'][$method]['error']) ? ' ('.self::short($http['routes'][$method]['error']).')' : '');
                    } elseif ($status === 404) {
                        $problems[$s][] = "{$method}: 404, JobsClient built a URL the package does not serve";
                    } elseif ($status >= 500) {
                        $problems[$s][] = "{$method}: {$status}, the route errored";
                    }
                }
            }
        }

        // ---------------------------------------------------------------- host-boots
        $s = 'host-boots';
        $looked[$s]++;
        if (($run['host_boots']['status'] ?? null) !== 200) {
            $problems[$s][] = '/up answered '.self::short($run['host_boots']['status'] ?? null).', not 200';
        } elseif (($run['host_boots']['health_page'] ?? null) !== true) {
            $problems[$s][] = '/up answered 200 without the framework\'s health page: the application did not boot';
        }

        // ------------------------------------------------------------------ versions
        $s = 'versions';
        foreach (['laravel-jobs' => (array) ($run['inproc']['versions']['laravel-jobs'] ?? []), 'job-board' => ['version' => $http['version'] ?? null]] as $repo => $v) {
            $looked[$s]++;
            if (! is_string($v['version'] ?? null) || $v['version'] === '') {
                $problems[$s][] = "the run did not record which {$repo} it loaded";
            }
        }

        // ------------------------------------------------------------------- steps
        $steps = [];
        $failures = [];
        foreach (self::STEPS as $i => $call) {
            $isUnknown = $problems[$call] === [] && $unknown[$call] !== [];
            if (! $isUnknown && $problems[$call] === [] && $looked[$call] === 0) {
                $problems[$call][] = 'nothing was observed to check';
            }
            $pass = $problems[$call] === [] && $unknown[$call] === [];
            $steps[] = ['index' => $i, 'call' => $call, 'by' => 'lab', 'pass' => $pass, 'unknown' => $isUnknown,
                'problems' => array_slice([...$problems[$call], ...array_map(static fn (string $u): string => 'unknown: '.$u, $unknown[$call])], 0, 40),
                'text' => $pass ? "{$looked[$call]} observation(s) checked" : ($isUnknown ? 'unknown: '.$unknown[$call][0] : count($problems[$call]).' problem(s)')];
            if (! $pass) {
                $failures[] = ['check' => $call, 'step' => $i, 'unknown' => $isUnknown,
                    'detail' => implode('; ', array_slice($isUnknown ? array_map(static fn (string $u): string => 'unknown: '.$u, $unknown[$call]) : $problems[$call], 0, 8))];
            }
        }
        foreach ([...(array) ($run['errors'] ?? []), ...(array) ($run['inproc']['errors'] ?? []), ...array_map(static fn ($e): string => 'client leg: '.$e, (array) ($http['errors'] ?? []))] as $error) {
            $failures[] = ['check' => 'capture', 'step' => null, 'unknown' => false, 'detail' => (string) $error];
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** True when every failure is a step that could not be judged: the verdict is unknown, not fail. */
    public static function onlyUnknown(array $failures): bool
    {
        return $failures !== [] && array_filter($failures, static fn (array $f): bool => ($f['unknown'] ?? false) !== true) === [];
    }

    private static function short(mixed $value): string
    {
        $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES);

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 199).'...' : $text;
    }
}
