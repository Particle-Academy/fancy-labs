<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

/**
 * Judges one laravel-courses capture: particle-academy/laravel-courses in a
 * real host (the starter kit, the candidate, the host half in
 * lanes/laravel-host/laravel-courses/host: its own course-admin rule, the
 * package's default self-enrolment gate, the routes on the `web` group).
 *
 * Every percentage below is worked out by hand from the fixture's shape (the
 * comments in drive.php give it); nothing is captured from a run and replayed.
 *
 * Refusals are judged as "not 2xx, and nothing changed", never as a pinned
 * status: several of the package's business refusals (max attempts, a lesson
 * outside the enrollment, an anonymous learner) surface as a 500 from a
 * RuntimeException. The live leg reports that as a finding; it is not what
 * these steps certify.
 */
final class LaravelCoursesChecks implements PackageChecks
{
    public const REPO = 'laravel-courses';

    public const STEPS = ['authoring', 'self-enrolment', 'learner-identity', 'progress', 'scoring', 'in-person', 'certificates', 'answer-key', 'catalogue', 'host-boots', 'versions'];

    /** Steps whose evidence comes (wholly or partly) from the served host. */
    private const LIVE = ['authoring', 'self-enrolment', 'learner-identity', 'certificates', 'answer-key', 'catalogue'];

    public static function steps(): array
    {
        return self::STEPS;
    }

    public static function passSummary(): string
    {
        return 'authoring is refused unless the host\'s rule allows it, learners self-enrol only in free courses, the learner is the signed-in user and nobody else, progress counts every test at course, module and lesson level and completes once, scoring follows each question type, in-person hours replace lessons, certificates are issued only for complete enrollments and verify publicly until revoked, and no learner receives the answer key.';
    }

    public static function evaluate(array $run): array
    {
        $book = new StepBook(self::STEPS, (array) ($run['inproc']['scenarios'] ?? []));
        $live = (array) ($run['live'] ?? []);
        $visible = $book->unknownWhenInvisible($run, self::LIVE);
        $ok = static fn (mixed $status): bool => is_int($status) && $status >= 200 && $status < 300;
        $refusedStatus = static fn (mixed $status): bool => is_int($status) && $status >= 400;
        $refused = static function (string $step, string $id, mixed $status, string $what) use ($book, $refusedStatus): void {
            if (! $refusedStatus($status)) {
                $book->problem($step, "{$id}: {$what} was not refused (got ".StepBook::short($status).')');
            }
        };
        $percents = static function (string $step, string $id, mixed $summary, array $want) use ($book): void {
            foreach ($want as $key => $value) {
                $got = $summary[$key] ?? null;
                $same = is_string($value) ? $got === $value : (is_numeric($got) && abs((float) $got - (float) $value) < 0.006);
                if (! $same) {
                    $book->problem($step, "{$id}: {$key} should be ".StepBook::short($value).' (got '.StepBook::short($got).')');
                }
            }
        };

        // --------------------------------------------------------------- authoring
        $s = 'authoring';
        if (($o = $book->obs($s, 'author-default-denies')) !== null) {
            $refused($s, 'author-default-denies', $o['create'] ?? null, 'with the package\'s own authorizer bound, even the host\'s admin creating a course');
            $book->is($s, 'author-default-denies', $o['row'] ?? null, false, 'no course was created');
            $refused($s, 'author-default-denies', $o['admin_completion'] ?? null, 'an admin completion (mints a certificate)');
            $book->is($s, 'author-default-denies', $o['certificates'] ?? null, 0, 'no certificate was minted');
        }
        if (($o = $book->obs($s, 'author-non-admin')) !== null) {
            $book->is($s, 'author-non-admin', $o['create'] ?? null, 403, 'a signed-in learner who is not an admin cannot author');
            $book->is($s, 'author-non-admin', $o['row'] ?? null, false, 'no course was created');
            $book->is($s, 'author-non-admin', $o['update'] ?? null, 403, 'nor rename a course');
            $book->is($s, 'author-non-admin', $o['title'] ?? null, 'Kept Course', 'the course keeps its title');
            $book->is($s, 'author-non-admin', $o['admin_completion'] ?? null, 403, 'nor mint their own certificate');
            $book->is($s, 'author-non-admin', $o['certificates'] ?? null, 0, 'no certificate was minted');
        }
        if (($o = $book->obs($s, 'author-admin')) !== null) {
            $book->is($s, 'author-admin', $o['create'] ?? null, 201, 'the host\'s admin creates a course');
            $book->is($s, 'author-admin', $o['update'] ?? null, 200, 'and renames it');
            $book->is($s, 'author-admin', $o['row'] ?? null, 'Renamed By Admin', 'the rename is stored');
            $book->is($s, 'author-admin', $o['slugs'] ?? null, ['fire-safety', 'fire-safety-2'], 'slugs fill in from the title, -2 on collision, and are never rewritten by a later title');
        }
        if ($visible) {
            if (($r = $book->live($s, 'anonymous create', $live['anonymous']['create'] ?? null)) !== null) {
                $refused($s, 'live anonymous create', $r['status'] ?? null, 'a visitor creating a course');
                $book->is($s, 'live anonymous create', $r['row'] ?? null, 0, 'no course was created');
            }
            if (($r = $book->live($s, 'learner author', $live['learner']['author'] ?? null)) !== null) {
                $book->is($s, 'live learner author', $r['status'] ?? null, 403, 'a signed-in learner cannot author');
                $book->is($s, 'live learner author', $r['row'] ?? null, 0, 'no course was created');
            }
        }

        // ---------------------------------------------------------- self-enrolment
        $s = 'self-enrolment';
        if (($o = $book->obs($s, 'enrol-free')) !== null) {
            if (! $ok($o['first'] ?? null) || ! $ok($o['again'] ?? null)) {
                $book->problem($s, 'enrol-free: a learner could not enrol in a free course ('.StepBook::short([$o['first'] ?? null, $o['again'] ?? null]).')');
            }
            $book->is($s, 'enrol-free', $o['same_id'] ?? null, true, 'enrolling again returns the same enrollment');
            $book->is($s, 'enrol-free', $o['rows'] ?? null, 1, 'one enrollment, not two');
            $book->is($s, 'enrol-free', $o['user_id'] ?? null, $o['learner'] ?? 'unset', 'the enrollment belongs to the signed-in learner');
        }
        foreach (['enrol-priced' => 'a priced course', 'enrol-priced-curriculum' => 'a priced curriculum'] as $id => $what) {
            if (($o = $book->obs($s, $id)) !== null) {
                $book->is($s, $id, $o['status'] ?? null, 403, "self-enrolling in {$what} must be bought");
                $book->is($s, $id, $o['rows'] ?? null, 0, 'and creates no enrollment');
            }
        }
        if (($o = $book->obs($s, 'enrol-paid-existing')) !== null) {
            $book->is($s, 'enrol-paid-existing', $o['status'] ?? null, 200, 'a buyer the host enrolled reaches their enrollment through the learner API');
            $book->is($s, 'enrol-paid-existing', $o['id'] ?? null, $o['paid_id'] ?? 'unset', 'the existing enrollment is returned without asking the gate');
            $book->is($s, 'enrol-paid-existing', $o['rows'] ?? null, 1, 'no second enrollment');
        }
        if ($visible && ($r = $book->live($s, 'learner priced', $live['learner']['priced'] ?? null)) !== null) {
            $book->is($s, 'live learner priced', $r['status'] ?? null, 403, 'a signed-in learner cannot self-enrol in the priced course');
            $book->is($s, 'live learner priced', $r['rows'] ?? null, 0, 'no enrollment was created');
        }

        // -------------------------------------------------------- learner-identity
        $s = 'learner-identity';
        if (($o = $book->obs($s, 'identity-anonymous')) !== null) {
            foreach (['query' => 'a user_id in the body', 'header' => 'an X-Learner-Id header', 'list' => 'listing a user_id\'s enrollments',
                'show' => 'reading another\'s enrollment by naming them', 'drop' => 'dropping another\'s enrollment by naming them'] as $key => $what) {
                $refused($s, 'identity-anonymous '.$key, $o[$key] ?? null, "an anonymous caller {$what}");
            }
            $book->is($s, 'identity-anonymous', $o['list_leaks'] ?? null, false, 'no enrollment is listed to an anonymous caller');
            $book->is($s, 'identity-anonymous', $o['rows_for_victim'] ?? null, 1, 'nobody was enrolled as the victim');
            $book->is($s, 'identity-anonymous', $o['theirs_status'] ?? null, 'active', 'the victim\'s enrollment was not dropped');
        }
        if (($o = $book->obs($s, 'identity-foreign')) !== null) {
            foreach (['show', 'drop', 'complete_lesson', 'start_attempt', 'certificate', 'pdf', 'issue'] as $key) {
                $book->is($s, 'identity-foreign', $o[$key] ?? null, 403, "another learner's {$key} is refused");
            }
            $book->is($s, 'identity-foreign', [$o['theirs_status'] ?? null, $o['completions'] ?? null, $o['attempts'] ?? null], ['active', 0, 0],
                'the other learner changed nothing (status, completions, attempts)');
        }
        if (($o = $book->obs($s, 'identity-own')) !== null) {
            $book->is($s, 'identity-own', $o['show'] ?? null, 200, 'a learner reads their own enrollment');
            $book->is($s, 'identity-own', is_array($o['progress'] ?? null) && array_key_exists('overall_percent', $o['progress']), true, 'with its progress summary');
            $book->is($s, 'identity-own', $o['listed'] ?? null, [$o['id'] ?? 'unset'], 'and lists exactly their own enrollments');
        }
        if ($visible) {
            if (($r = $book->live($s, 'anonymous enrol as victim', $live['anonymous']['enrol_as_victim'] ?? null)) !== null) {
                $refused($s, 'live anonymous enrol as victim', $r['status'] ?? null, 'a visitor naming a learner');
                $book->is($s, 'live anonymous enrol as victim', $r['victim_rows_after'] ?? null, $r['victim_rows_before'] ?? 'unset', 'nobody was enrolled as the victim');
            }
            if (($r = $book->live($s, 'login', $live['learner']['login'] ?? null)) !== null) {
                $book->is($s, 'live login', $r['status'] ?? null, 200, 'the learner signs in through Fortify');
            }
            if (($r = $book->live($s, 'enrol', $live['learner']['enrol'] ?? null)) !== null) {
                $book->is($s, 'live enrol', $ok($r['status'] ?? null), true, 'the signed-in learner enrols in the free course');
                $book->is($s, 'live enrol', $r['user_is_learner'] ?? null, true, 'as themselves');
            }
            if (($r = $book->live($s, 'show', $live['learner']['show'] ?? null)) !== null) {
                $book->is($s, 'live show', $r['status'] ?? null, 200, 'and reads it back');
            }
            if (($r = $book->live($s, 'complete lesson', $live['learner']['complete_lesson'] ?? null)) !== null) {
                $book->is($s, 'live complete lesson', $ok($r['status'] ?? null), true, 'and completes its lesson');
            }
            if (($r = $book->live($s, 'foreign show', $live['learner']['foreign_show'] ?? null)) !== null) {
                $book->is($s, 'live foreign show', $r['status'] ?? null, 403, 'but cannot read the victim\'s enrollment');
            }
        }

        // ---------------------------------------------------------------- progress
        $s = 'progress';
        if (($o = $book->obs($s, 'progress-stages')) !== null) {
            $stages = (array) ($o['stages'] ?? []);
            // Two lessons + course-, module- and lesson-level tests: five items, 20% each.
            $want = [
                'enrolled' => ['lessons_completed' => 0, 'tests_passed' => 0, 'overall_percent' => 0, 'status' => 'active'],
                'lesson-one' => ['lessons_completed' => 1, 'lessons_percent' => 50, 'overall_percent' => 20, 'status' => 'active'],
                'lesson-two' => ['lessons_completed' => 2, 'lessons_percent' => 100, 'overall_percent' => 40, 'status' => 'active'],
                'course-quiz' => ['tests_passed' => 1, 'overall_percent' => 60, 'status' => 'active'],
                'module-quiz' => ['tests_passed' => 2, 'overall_percent' => 80, 'status' => 'active'],
                'lesson-quiz' => ['tests_passed' => 3, 'tests_percent' => 100, 'overall_percent' => 100, 'status' => 'completed'],
            ];
            foreach ($want as $stage => $values) {
                $percents($s, "progress-stages after {$stage}", $stages[$stage] ?? null, ['lessons_total' => 2, 'tests_total' => 3] + $values);
            }
            $book->is($s, 'progress-stages', $o['completed_events'] ?? null, 1, 'EnrollmentCompleted fires exactly once');
            $book->is($s, 'progress-stages', $o['completions'] ?? null, 2, 'repeating a lesson records nothing new');
            $book->is($s, 'progress-stages', $ok($o['actions']['repeat'] ?? null), true, 'repeating a lesson is harmless');
        }
        if (($o = $book->obs($s, 'progress-out-of-scope')) !== null) {
            $refused($s, 'progress-out-of-scope', $o['status'] ?? null, 'completing a lesson of another course');
            $book->is($s, 'progress-out-of-scope', $o['completions'] ?? null, 0, 'and it is not recorded');
        }

        // ----------------------------------------------------------------- scoring
        $s = 'scoring';
        if (($o = $book->obs($s, 'scoring-attempts')) !== null) {
            $percents($s, 'scoring-attempts one', $o['one'] ?? null, ['score' => 50]);
            $book->is($s, 'scoring-attempts one', $o['one']['passed'] ?? null, false, '2 of 4 points is below the 70% passing score');
            $book->is($s, 'scoring-attempts one', $o['one']['answers'] ?? null, [true, false, false], 'MC right; a superset of the right options is wrong; the wrong true/false is wrong');
            $refused($s, 'scoring-attempts resubmit', $o['resubmit']['status'] ?? null, 'resubmitting a finished attempt');
            $percents($s, 'scoring-attempts resubmit', ['score' => $o['resubmit']['score_after'] ?? null], ['score' => 50]);
            $percents($s, 'scoring-attempts two', $o['two'] ?? null, ['score' => 50]);
            $book->is($s, 'scoring-attempts two', $o['two']['answers'] ?? null, [false, true, true], 'the exact right set in any order is right; MC wrong');
            $refused($s, 'scoring-attempts third', $o['third_start'] ?? null, 'a third attempt where two are allowed');
            $book->is($s, 'scoring-attempts', $o['attempts'] ?? null, 2, 'only two attempts exist');
            $percents($s, 'scoring-attempts perfect', $o['perfect'] ?? null, ['score' => 100]);
            $book->is($s, 'scoring-attempts perfect', $o['perfect']['passed'] ?? null, true, 'every question right passes');
            $book->is($s, 'scoring-attempts perfect', $o['perfect_status'] ?? null, 'completed', 'passing the course\'s only test completes it');
        }
        if (($o = $book->obs($s, 'scoring-short-answer')) !== null) {
            $book->is($s, 'scoring-short-answer', array_key_exists('passed', $o) ? $o['passed'] : 'absent', null, 'a short answer awaits a human grade: passed is null, neither true nor false');
            $book->is($s, 'scoring-short-answer', $o['status'] ?? null, 'active', 'an ungraded test does not complete the course');
        }

        // --------------------------------------------------------------- in-person
        $s = 'in-person';
        if (($o = $book->obs($s, 'inperson-lessons-ignored')) !== null) {
            $refused($s, 'inperson-lessons-ignored', $o['complete'] ?? null, 'completing a lesson of an in-person course');
            $book->is($s, 'inperson-lessons-ignored', $o['completions'] ?? null, 0, 'no completion is recorded');
            $percents($s, 'inperson-lessons-ignored', $o['summary'] ?? null, ['lessons_total' => 0, 'hours_required' => 6, 'overall_percent' => 0]);
        }
        if (($o = $book->obs($s, 'inperson-attendance')) !== null) {
            $book->is($s, 'inperson-attendance', $o['learner_records'] ?? null, 403, 'a learner cannot record their own hours');
            $book->is($s, 'inperson-attendance', $o['learner_reads'] ?? null, 403, 'nor read the attendance register');
            $book->is($s, 'inperson-attendance', $o['rows_after_learner'] ?? null, 0, 'nothing was recorded for them');
            $book->is($s, 'inperson-attendance', $ok($o['admin_first'] ?? null) && $ok($o['admin_second'] ?? null), true, 'an admin records hours');
            $percents($s, 'inperson-attendance after 4 of 6 hours', $o['mid'] ?? null, ['hours_attended' => 4, 'hours_percent' => 66.67, 'overall_percent' => 66.67, 'status' => 'active']);
            $percents($s, 'inperson-attendance after 6 of 6 hours', $o['end'] ?? null, ['hours_attended' => 6, 'hours_percent' => 100, 'overall_percent' => 100, 'status' => 'completed']);
        }
        if (($o = $book->obs($s, 'hybrid-average')) !== null) {
            // Online 50% and attendance 50% average to 50; 100% and 50% to 75.
            $percents($s, 'hybrid-average half', $o['half'] ?? null, ['lessons_percent' => 50, 'hours_percent' => 50, 'overall_percent' => 50, 'status' => 'active']);
            $percents($s, 'hybrid-average online done', $o['online_done'] ?? null, ['lessons_percent' => 100, 'hours_percent' => 50, 'overall_percent' => 75, 'status' => 'active']);
            $percents($s, 'hybrid-average end', $o['end'] ?? null, ['hours_attended' => 4, 'overall_percent' => 100, 'status' => 'completed']);
        }

        // ------------------------------------------------------------ certificates
        $s = 'certificates';
        if (($o = $book->obs($s, 'cert-flow')) !== null) {
            $book->is($s, 'cert-flow', $o['early'] ?? null, 409, 'no certificate for an incomplete enrollment');
            $book->is($s, 'cert-flow', $o['issued'] ?? null, 201, 'a complete enrollment is issued one');
            if (! is_string($o['code'] ?? null) || strlen((string) $o['code']) < 16) {
                $book->problem($s, 'cert-flow: the certificate has no verification code');
            }
            $book->is($s, 'cert-flow', [$o['again_same'] ?? null, $o['certificates'] ?? null], [true, 1], 'asking again returns the same certificate');
            $book->is($s, 'cert-flow', [$o['pdf']['status'] ?? null, $o['pdf']['type'] ?? null, $o['pdf']['magic'] ?? null], [200, 'application/pdf', '%PDF-'], 'the learner downloads a real PDF');
            $book->is($s, 'cert-flow', $o['learner_revoke'] ?? null, 403, 'a learner cannot revoke');
            $book->is($s, 'cert-flow', [$o['verify']['status'] ?? null, $o['verify']['valid'] ?? null, $o['verify']['leaks_email'] ?? null], [200, true, false],
                'anyone verifies it by code, and the answer carries no email');
            $book->is($s, 'cert-flow', $o['revoke'] ?? null, 200, 'an admin revokes it');
            $book->is($s, 'cert-flow', [$o['after']['valid'] ?? null, $o['after']['revoked_at'] ?? null], [false, true], 'after revocation it verifies as invalid, with the date');
            $book->is($s, 'cert-flow', [$o['unknown']['status'] ?? null, $o['unknown']['valid'] ?? null], [404, false], 'an unknown code is a 404, invalid');
        }
        if ($visible && ($r = $book->live($s, 'verify', $live['verify']['seeded'] ?? null)) !== null) {
            $book->is($s, 'live verify', [$r['status'] ?? null, $r['valid'] ?? null, $r['leaks_email'] ?? null], [200, true, false], 'the seeded certificate verifies publicly, with no email');
            $u = $live['verify']['unknown'] ?? null;
            $book->is($s, 'live verify unknown', [$u['status'] ?? null, $u['valid'] ?? null], [404, false], 'an unknown code is a 404, invalid');
        }

        // -------------------------------------------------------------- answer-key
        $s = 'answer-key';
        $noKey = static function (string $id, mixed $r, string $who) use ($book, $s): void {
            if (! is_array($r)) {
                $book->problem($s, "{$id}: never observed");

                return;
            }
            if (($r['is_correct'] ?? true) !== false || ($r['explanation'] ?? true) !== false) {
                $book->problem($s, "{$id}: {$who} received the answer key (".implode(', ', array_keys(array_filter(['is_correct' => $r['is_correct'] ?? true, 'explanation' => $r['explanation'] ?? true]))).')');
            }
        };
        if (($o = $book->obs($s, 'answers-anonymous')) !== null) {
            $noKey('answers-anonymous options', $o['options'] ?? null, 'an anonymous caller listing a question\'s options');
            $noKey('answers-anonymous questions', $o['questions'] ?? null, 'an anonymous caller listing a test\'s questions');
        }
        if (($o = $book->obs($s, 'answers-attempt')) !== null) {
            $book->is($s, 'answers-attempt', [$o['start']['status'] ?? null, $o['start']['has_questions'] ?? null], [201, true], 'a learner starts an attempt and gets the questions');
            $noKey('answers-attempt start', $o['start'] ?? null, 'a learner starting an attempt');
            $noKey('answers-attempt options', $o['options'] ?? null, 'a learner listing the options mid-attempt');
        }
        if (($o = $book->obs($s, 'answers-admin')) !== null) {
            $book->is($s, 'answers-admin', [$o['options']['status'] ?? null, $o['options']['right_marked'] ?? null], [200, true], 'the host\'s admin still sees which option is right, to author the test');
        }
        if ($visible) {
            $book->look($s);
            $noKey('live anonymous questions', $live['answers']['anonymous_questions'] ?? null, 'a visitor');
            $noKey('live learner attempt', $live['answers']['learner_attempt'] ?? null, 'a signed-in learner starting an attempt');
        }

        // --------------------------------------------------------------- catalogue
        $s = 'catalogue';
        if ($visible) {
            $doc = LaravelHostScenarios::load(self::REPO)['live'];
            if (($r = $book->live($s, 'show', $live['catalogue']['show'] ?? null)) !== null) {
                $book->is($s, 'live show', [$r['status'] ?? null, $r['slug'] ?? null, $r['title'] ?? null], [200, $doc['published_slug'], $doc['published_title']], 'a course is read by its slug');
            }
            if (($r = $book->live($s, 'unknown', $live['catalogue']['unknown'] ?? null)) !== null) {
                $book->is($s, 'live unknown', $r['status'] ?? null, 404, 'an unknown slug is a 404, not a 500');
            }
            if (($r = $book->live($s, 'published_only', $live['catalogue']['published_only'] ?? null)) !== null) {
                $slugs = (array) ($r['slugs'] ?? []);
                if (($r['status'] ?? null) !== 200 || ! in_array($doc['published_slug'], $slugs, true)) {
                    $book->problem($s, 'live published_only: the published course is not listed');
                }
                if (in_array($doc['draft_slug'], $slugs, true)) {
                    $book->problem($s, 'live published_only: the published-only listing includes a draft');
                }
            }
        }

        $book->hostBoots($run);
        $book->versions($run, self::REPO);

        return $book->result(StepBook::errors($run));
    }
}
