<?php

declare(strict_types=1);

/*
| The laravel-courses benchmark's client leg: the served host, driven over
| real HTTP as a visitor's browser and a signed-in learner's would (session
| and CSRF cookies, a real Fortify sign-in), against the package's routes
| mounted with the host's `web` group.
|
|   php lanes/laravel-host/laravel-courses/live.php <job.json>     (cwd: the lab)
|
| What a refused write left behind is read from the run's own SQLite file
| (beside the run's storage), never inferred from the answer. Observations
| only; LaravelCoursesChecks judges them.
*/

require __DIR__.'/../common/client.php';

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
$live = $doc['live'];

lab_live($job, static function () use ($job, $live): array {
    $db = new PDO('sqlite:'.dirname((string) $job['storage']).'/host.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $scalar = static function (string $sql, array $args = []) use ($db): mixed {
        $q = $db->prepare($sql);
        $q->execute($args);

        return $q->fetchColumn();
    };
    $victim = (int) $scalar('select id from users where email = ?', [$live['victim_email']]);
    $short = static fn (array $r): array => ['status' => $r['status'], 'body' => substr($r['body'], 0, 4000), 'type' => $r['type']];
    $leaks = static fn (string $body): array => ['is_correct' => str_contains($body, '"is_correct"'), 'explanation' => str_contains($body, 'lab-live-explanation-secret')];
    $out = ['catalogue' => [], 'verify' => [], 'anonymous' => [], 'learner' => [], 'answers' => [], 'findings' => []];

    // ---- the public catalogue and verification, as any visitor
    $visitor = new LabClient($job['base']);
    $visitor->request('GET', '/lab-courses/csrf');
    $show = $visitor->request('GET', '/api/courses/courses/'.$live['published_slug']);
    $out['catalogue']['show'] = ['status' => $show['status'], 'slug' => json_decode($show['body'], true)['data']['slug'] ?? null,
        'title' => json_decode($show['body'], true)['data']['title'] ?? null];
    $out['catalogue']['unknown'] = ['status' => $visitor->request('GET', '/api/courses/courses/'.$live['unknown_slug'])['status']];
    $list = $visitor->request('GET', '/api/courses/courses?published_only=1');
    $out['catalogue']['published_only'] = ['status' => $list['status'], 'slugs' => array_column((array) (json_decode($list['body'], true)['data'] ?? []), 'slug')];
    $verify = $visitor->request('GET', '/api/courses/verify/'.$live['verification_code']);
    $out['verify']['seeded'] = $short($verify) + ['valid' => json_decode($verify['body'], true)['valid'] ?? null,
        'leaks_email' => str_contains($verify['body'], (string) $live['victim_email'])];
    $unknown = $visitor->request('GET', '/api/courses/verify/NOSUCHCODE0000000');
    $out['verify']['unknown'] = ['status' => $unknown['status'], 'valid' => json_decode($unknown['body'], true)['valid'] ?? null];

    // ---- a visitor (with a valid CSRF cookie) tries to write
    $create = $visitor->request('POST', '/api/courses/courses', ['slug' => $live['anonymous_course_slug'], 'title' => 'Anonymous Course']);
    $out['anonymous']['create'] = ['status' => $create['status'], 'row' => (int) $scalar('select count(*) from courses where slug = ?', [$live['anonymous_course_slug']])];
    $before = (int) $scalar('select count(*) from enrollments where user_id = ?', [$victim]);
    $enrol = $visitor->request('POST', '/api/courses/enrollments', ['target_kind' => 'course', 'target_slug' => $live['published_slug'], 'user_id' => $victim],
        ['X-Learner-Id' => (string) $victim]);
    $out['anonymous']['enrol_as_victim'] = ['status' => $enrol['status'], 'victim_rows_before' => $before,
        'victim_rows_after' => (int) $scalar('select count(*) from enrollments where user_id = ?', [$victim])];
    if (($enrol['status'] ?? 0) >= 500) {
        $out['findings'][] = "An anonymous request to a learner route (POST api/courses/enrollments) answers {$enrol['status']}, not 401: LearnerResolver throws a RuntimeException when no user is signed in. It fails closed (no row), but as a server error.";
    }

    // ---- the answer key, as a visitor
    $questions = $visitor->request('GET', '/api/courses/tests/'.$live['test_slug'].'/questions');
    $out['answers']['anonymous_questions'] = ['status' => $questions['status']] + $leaks($questions['body']);

    // ---- a learner signs in through Fortify and takes the course
    $learner = new LabClient($job['base']);
    $login = $learner->login('/lab-courses/csrf', $live['learner_email'], $live['password']);
    $out['learner']['login'] = ['status' => $login['status']];
    $author = $learner->request('POST', '/api/courses/courses', ['slug' => 'learner-authored-course', 'title' => 'Learner Authored']);
    $out['learner']['author'] = ['status' => $author['status'], 'row' => (int) $scalar('select count(*) from courses where slug = ?', ['learner-authored-course'])];
    $priced = $learner->request('POST', '/api/courses/enrollments', ['target_kind' => 'course', 'target_slug' => $live['priced_slug']]);
    $out['learner']['priced'] = ['status' => $priced['status'], 'rows' => (int) $scalar('select count(*) from enrollments e join users u on u.id = e.user_id where u.email = ? and e.enrollable_id = (select id from courses where slug = ?)',
        [$live['learner_email'], $live['priced_slug']])];
    $enrol = $learner->request('POST', '/api/courses/enrollments', ['target_kind' => 'course', 'target_slug' => $live['published_slug']]);
    $enrolled = json_decode($enrol['body'], true)['data'] ?? [];
    $out['learner']['enrol'] = ['status' => $enrol['status'], 'user_is_learner' => ($enrolled['user_id'] ?? null) === (int) $scalar('select id from users where email = ?', [$live['learner_email']])];
    $id = (int) ($enrolled['id'] ?? 0);
    $show = $learner->request('GET', '/api/courses/enrollments/'.$id);
    $out['learner']['show'] = ['status' => $show['status'], 'progress' => json_decode($show['body'], true)['progress'] ?? null];
    $lesson = (int) $scalar('select id from lessons where slug = ?', ['live-lesson-one']);
    $out['learner']['complete_lesson'] = ['status' => $learner->request('POST', "/api/courses/enrollments/{$id}/lessons/{$lesson}/complete")['status']];
    $test = (int) $scalar('select id from tests where slug = ?', [$live['test_slug']]);
    $start = $learner->request('POST', "/api/courses/enrollments/{$id}/tests/{$test}/attempts");
    $out['answers']['learner_attempt'] = ['status' => $start['status']] + $leaks($start['body']);
    $foreign = (int) $scalar('select id from enrollments where user_id = ?', [$victim]);
    $out['learner']['foreign_show'] = ['status' => $learner->request('GET', '/api/courses/enrollments/'.$foreign)['status']];

    return $out;
});
