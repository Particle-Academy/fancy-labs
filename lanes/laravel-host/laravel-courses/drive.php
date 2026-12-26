<?php

declare(strict_types=1);

/*
| The laravel-courses benchmark's in-process driver: the learner and admin
| flows, through the host's real HTTP kernel (the package's routes mounted
| with the host's `web` group) and its services, each scenario on a fresh
| migrated in-memory database.
|
|   php -d auto_prepend_file=resources/kit-site/record-classes.php \
|       lanes/laravel-host/laravel-courses/drive.php <job.json>     (cwd: the host)
|
| Runs with APP_ENV=testing (the script's inproc_env), as the host's own
| feature tests would, so the web group's CSRF check stands aside; the live
| leg (live.php) is the one that carries real CSRF cookies.
|
| Observations only (statuses, bodies, rows, counts); LaravelCoursesChecks
| judges them against percentages worked out by hand.
*/

use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use ParticleAcademy\LaravelCourses\Contracts\AuthorizesCourseAdmin;
use ParticleAcademy\LaravelCourses\Events\EnrollmentCompleted;
use ParticleAcademy\LaravelCourses\Models\AttemptAnswer;
use ParticleAcademy\LaravelCourses\Models\Attendance;
use ParticleAcademy\LaravelCourses\Models\Certificate;
use ParticleAcademy\LaravelCourses\Models\Course;
use ParticleAcademy\LaravelCourses\Models\Curriculum;
use ParticleAcademy\LaravelCourses\Models\Enrollment;
use ParticleAcademy\LaravelCourses\Models\Lesson;
use ParticleAcademy\LaravelCourses\Models\LessonCompletion;
use ParticleAcademy\LaravelCourses\Models\Module;
use ParticleAcademy\LaravelCourses\Models\Question;
use ParticleAcademy\LaravelCourses\Models\Test;
use ParticleAcademy\LaravelCourses\Models\TestAttempt;
use ParticleAcademy\LaravelCourses\Services\EnrollmentService;
use ParticleAcademy\LaravelCourses\Services\ProgressService;
use ParticleAcademy\LaravelCourses\Support\DenyAllCourseAdmin;

$job = json_decode((string) file_get_contents($argv[1] ?? ''), true, 64, JSON_THROW_ON_ERROR);
$doc = json_decode((string) file_get_contents($job['scenarios']), true, 64, JSON_THROW_ON_ERROR);
require getcwd().'/vendor/autoload.php';
require __DIR__.'/../common/harness.php';

$adminEmail = (string) $doc['live']['admin_email'];

// ---------------------------------------------------------------- fixtures

/** One request to the package's API: status and the decoded body. @return array{status:int, json:mixed, body:string, type:?string} */
function lab_api(Application $app, string $method, string $path, array $json = [], array $headers = []): array
{
    $r = lab_request($app, $method, '/api/courses/'.ltrim($path, '/'), $json, $headers);

    return ['status' => $r['status'], 'json' => json_decode($r['body'], true), 'body' => $r['body'], 'type' => $r['type']];
}

function lab_user(string $name, ?string $email = null): User
{
    return User::query()->forceCreate(['name' => $name, 'email' => $email ?? strtolower(str_replace(' ', '.', $name)).'.'.bin2hex(random_bytes(3)).'@example.test', 'password' => 'lab-password']);
}

function lab_course(string $slug, array $attrs = []): Course
{
    return Course::query()->create(['slug' => $slug, 'title' => ucwords(str_replace('-', ' ', $slug)), 'is_published' => true] + $attrs);
}

function lab_lesson(Course $course, string $slug, ?Module $module = null): Lesson
{
    return Lesson::query()->create(['course_id' => $course->getKey(), 'module_id' => $module?->getKey(), 'slug' => $slug, 'title' => ucfirst($slug)]);
}

/** A test with one multiple-choice question worth one point. @return array{test:Test, right:int, wrong:int, question:Question} */
function lab_quiz(string $slug, array $attach, array $attrs = []): array
{
    $test = Test::query()->create(['slug' => $slug, 'title' => ucfirst($slug), 'passing_score' => 70] + $attach + $attrs);
    $question = Question::query()->create(['test_id' => $test->getKey(), 'prompt' => 'Pick the right one', 'type' => 'multiple_choice', 'points' => 1,
        'explanation' => 'lab-explanation-'.$slug]);
    $right = $question->options()->create(['label' => 'Right', 'is_correct' => true, 'sort_order' => 1]);
    $wrong = $question->options()->create(['label' => 'Wrong', 'is_correct' => false, 'sort_order' => 2]);

    return ['test' => $test, 'question' => $question, 'right' => (int) $right->getKey(), 'wrong' => (int) $wrong->getKey()];
}

/** Take a test through the learner API: start an attempt, submit the answers. @return array{start:int, submit:int, passed:mixed, score:mixed} */
function lab_take(Application $app, Enrollment $enrollment, Test $test, array $answers): array
{
    $start = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/tests/{$test->getKey()}/attempts");
    $id = $start['json']['data']['id'] ?? null;
    if ($id === null) {
        return ['start' => $start['status'], 'submit' => null, 'passed' => null, 'score' => null, 'attempt' => null];
    }
    $submit = lab_api($app, 'POST', "attempts/{$id}/submit", ['answers' => $answers]);

    $data = (array) ($submit['json']['data'] ?? []);

    return ['start' => $start['status'], 'submit' => $submit['status'], 'passed' => array_key_exists('passed', $data) ? $data['passed'] : 'absent',
        'score' => array_key_exists('score', $data) ? $data['score'] : 'absent', 'attempt' => $id];
}

function lab_enrol(Application $app, Course|Curriculum $target): array
{
    return lab_api($app, 'POST', 'enrollments', ['target_kind' => $target instanceof Course ? 'course' : 'curriculum', 'target_slug' => $target->slug]);
}

/** @return array<string,mixed> */
function lab_summary(Enrollment $enrollment): array
{
    $fresh = $enrollment->fresh();

    return app(ProgressService::class)->summary($fresh) + ['status' => $fresh->status?->value];
}

$scenarios = [];

// -------------------------------------------------------------- authoring
// Unbound, the package's own authorizer refuses even the host's admin.
$scenarios['author-default-denies'] = static function (Application $app) use ($adminEmail): array {
    $app->bind(AuthorizesCourseAdmin::class, DenyAllCourseAdmin::class);
    lab_act_as($app, lab_user('Admin', $adminEmail));
    $create = lab_api($app, 'POST', 'courses', ['slug' => 'denied-course', 'title' => 'Denied Course']);
    $complete = lab_api($app, 'POST', 'admin/completions', ['user_id' => 1, 'target_kind' => 'course', 'target_slug' => 'denied-course']);

    return ['create' => $create['status'], 'row' => Course::query()->where('slug', 'denied-course')->exists(), 'admin_completion' => $complete['status'],
        'certificates' => Certificate::query()->count()];
};
$scenarios['author-non-admin'] = static function (Application $app): array {
    $course = lab_course('kept-course', ['title' => 'Kept Title']);
    $learner = lab_user('Not An Admin');
    lab_act_as($app, $learner);
    $create = lab_api($app, 'POST', 'courses', ['slug' => 'learner-course', 'title' => 'Learner Course']);
    $update = lab_api($app, 'PUT', 'courses/kept-course', ['title' => 'Defaced']);
    $complete = lab_api($app, 'POST', 'admin/completions', ['user_id' => $learner->getKey(), 'target_kind' => 'course', 'target_slug' => 'kept-course']);

    return ['create' => $create['status'], 'row' => Course::query()->where('slug', 'learner-course')->exists(), 'update' => $update['status'],
        'title' => $course->fresh()->title, 'admin_completion' => $complete['status'], 'certificates' => Certificate::query()->count()];
};
$scenarios['author-admin'] = static function (Application $app) use ($adminEmail): array {
    lab_act_as($app, lab_user('Admin', $adminEmail));
    $create = lab_api($app, 'POST', 'courses', ['slug' => 'admin-course', 'title' => 'Admin Course', 'is_published' => true]);
    $update = lab_api($app, 'PUT', 'courses/admin-course', ['title' => 'Renamed By Admin']);
    // Slugs fill in from the title, with -2 on collision, and are create-only.
    $first = Course::query()->create(['title' => 'Fire Safety']);
    $second = Course::query()->create(['title' => 'Fire Safety']);
    $first->update(['title' => 'Fire Safety Advanced']);

    return ['create' => $create['status'], 'row' => Course::query()->where('slug', 'admin-course')->value('title'), 'update' => $update['status'],
        'slugs' => [$first->fresh()->slug, $second->slug]];
};

// --------------------------------------------------------- self-enrolment
$scenarios['enrol-free'] = static function (Application $app): array {
    $course = lab_course('free-course');
    $learner = lab_user('Free Learner');
    lab_act_as($app, $learner);
    $first = lab_enrol($app, $course);
    $again = lab_enrol($app, $course);

    return ['first' => $first['status'], 'again' => $again['status'], 'same_id' => ($first['json']['data']['id'] ?? 'a') === ($again['json']['data']['id'] ?? 'b'),
        'user_id' => $first['json']['data']['user_id'] ?? null, 'learner' => $learner->getKey(),
        'rows' => Enrollment::query()->where('user_id', $learner->getKey())->count()];
};
$scenarios['enrol-priced'] = static function (Application $app): array {
    $course = lab_course('priced-course', ['price' => 49, 'currency' => 'USD']);
    $learner = lab_user('Priced Learner');
    lab_act_as($app, $learner);
    $r = lab_enrol($app, $course);

    return ['status' => $r['status'], 'rows' => Enrollment::query()->count()];
};
$scenarios['enrol-paid-existing'] = static function (Application $app): array {
    $course = lab_course('paid-course', ['price' => 49]);
    $learner = lab_user('Paid Learner');
    // The host enrols the buyer itself once payment confirms; the gate does not govern that.
    $paid = app(EnrollmentService::class)->enroll($learner->getKey(), $course, ['order' => 'lab-1']);
    lab_act_as($app, $learner);
    $r = lab_enrol($app, $course);

    return ['status' => $r['status'], 'id' => $r['json']['data']['id'] ?? null, 'paid_id' => $paid->getKey(), 'rows' => Enrollment::query()->count()];
};
$scenarios['enrol-priced-curriculum'] = static function (Application $app): array {
    $curriculum = Curriculum::query()->create(['slug' => 'priced-path', 'title' => 'Priced Path', 'is_published' => true, 'price' => 99]);
    lab_act_as($app, lab_user('Curriculum Learner'));
    $r = lab_enrol($app, $curriculum);

    return ['status' => $r['status'], 'rows' => Enrollment::query()->count()];
};

// ------------------------------------------------------- learner-identity
$scenarios['identity-anonymous'] = static function (Application $app): array {
    $course = lab_course('open-course');
    $victim = lab_user('Victim');
    $theirs = app(EnrollmentService::class)->enroll($victim->getKey(), lab_course('victim-course'));
    $body = ['target_kind' => 'course', 'target_slug' => 'open-course', 'user_id' => $victim->getKey()];
    $query = lab_api($app, 'POST', 'enrollments', $body);
    $header = lab_api($app, 'POST', 'enrollments', ['target_kind' => 'course', 'target_slug' => 'open-course'], ['X-Learner-Id' => (string) $victim->getKey()]);
    $list = lab_api($app, 'GET', 'enrollments?user_id='.$victim->getKey());
    $show = lab_api($app, 'GET', 'enrollments/'.$theirs->getKey().'?user_id='.$victim->getKey());
    $drop = lab_api($app, 'DELETE', 'enrollments/'.$theirs->getKey(), ['user_id' => $victim->getKey()]);

    return ['query' => $query['status'], 'header' => $header['status'], 'list' => $list['status'], 'list_leaks' => str_contains($list['body'], '"enrollable_id"'),
        'show' => $show['status'], 'drop' => $drop['status'], 'theirs_status' => $theirs->fresh()->status?->value,
        'rows_for_victim' => Enrollment::query()->where('user_id', $victim->getKey())->count()];
};
$scenarios['identity-foreign'] = static function (Application $app): array {
    $course = lab_course('shared-course');
    $lesson = lab_lesson($course, 'shared-lesson');
    $quiz = lab_quiz('shared-quiz', ['course_id' => $course->getKey()]);
    $owner = lab_user('Owner Learner');
    $theirs = app(EnrollmentService::class)->enroll($owner->getKey(), $course);
    $cert = Certificate::query()->create(['enrollment_id' => $theirs->getKey(), 'verification_code' => 'foreign-cert-code', 'issued_at' => now()]);
    lab_act_as($app, lab_user('Other Learner'));

    return [
        'show' => lab_api($app, 'GET', 'enrollments/'.$theirs->getKey())['status'],
        'drop' => lab_api($app, 'DELETE', 'enrollments/'.$theirs->getKey())['status'],
        'complete_lesson' => lab_api($app, 'POST', "enrollments/{$theirs->getKey()}/lessons/{$lesson->getKey()}/complete")['status'],
        'start_attempt' => lab_api($app, 'POST', "enrollments/{$theirs->getKey()}/tests/{$quiz['test']->getKey()}/attempts")['status'],
        'certificate' => lab_api($app, 'GET', 'certificates/'.$cert->getKey())['status'],
        'pdf' => lab_api($app, 'GET', 'certificates/'.$cert->getKey().'/pdf')['status'],
        'issue' => lab_api($app, 'POST', 'enrollments/'.$theirs->getKey().'/certificate')['status'],
        'theirs_status' => $theirs->fresh()->status?->value,
        'completions' => LessonCompletion::query()->count(),
        'attempts' => TestAttempt::query()->count(),
    ];
};
$scenarios['identity-own'] = static function (Application $app): array {
    $course = lab_course('own-course');
    lab_lesson($course, 'own-lesson');
    $learner = lab_user('Own Learner');
    lab_act_as($app, $learner);
    $enrol = lab_enrol($app, $course);
    $show = lab_api($app, 'GET', 'enrollments/'.($enrol['json']['data']['id'] ?? 0));
    $list = lab_api($app, 'GET', 'enrollments');

    return ['enrol' => $enrol['status'], 'show' => $show['status'], 'progress' => $show['json']['progress'] ?? ($show['json']['data']['progress'] ?? null),
        'listed' => array_column((array) ($list['json']['data'] ?? []), 'id'), 'id' => $enrol['json']['data']['id'] ?? null];
};

// ---------------------------------------------------------------- progress
// Two lessons and three tests hanging off the course, a module and a lesson:
// five items, so each one is 20% of the course.
$scenarios['progress-stages'] = static function (Application $app): array {
    $course = lab_course('staged-course');
    $module = Module::query()->create(['course_id' => $course->getKey(), 'slug' => 'module-one', 'title' => 'Module One']);
    $l1 = lab_lesson($course, 'lesson-one', $module);
    $l2 = lab_lesson($course, 'lesson-two');
    $tc = lab_quiz('course-quiz', ['course_id' => $course->getKey()]);
    $tm = lab_quiz('module-quiz', ['module_id' => $module->getKey()]);
    $tl = lab_quiz('lesson-quiz', ['lesson_id' => $l1->getKey()]);
    $completed = 0;
    Event::listen(EnrollmentCompleted::class, static function () use (&$completed): void {
        $completed++;
    });
    lab_act_as($app, lab_user('Staged Learner'));
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $course)['json']['data']['id'] ?? 0);
    $stages = ['enrolled' => lab_summary($enrollment)];
    $steps = [
        'lesson-one' => static fn () => lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/lessons/{$l1->getKey()}/complete")['status'],
        'lesson-two' => static fn () => lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/lessons/{$l2->getKey()}/complete")['status'],
        'course-quiz' => static fn () => lab_take($app, $enrollment, $tc['test'], [['question_id' => $tc['question']->getKey(), 'answer' => $tc['right']]])['passed'],
        'module-quiz' => static fn () => lab_take($app, $enrollment, $tm['test'], [['question_id' => $tm['question']->getKey(), 'answer' => $tm['right']]])['passed'],
        'lesson-quiz' => static fn () => lab_take($app, $enrollment, $tl['test'], [['question_id' => $tl['question']->getKey(), 'answer' => $tl['right']]])['passed'],
    ];
    $actions = [];
    foreach ($steps as $name => $step) {
        $actions[$name] = $step();
        $stages[$name] = lab_summary($enrollment);
    }
    // Repeating a lesson after completion changes nothing.
    $actions['repeat'] = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/lessons/{$l1->getKey()}/complete")['status'];

    return ['actions' => $actions, 'stages' => $stages, 'completed_events' => $completed, 'completions' => LessonCompletion::query()->count()];
};
$scenarios['progress-out-of-scope'] = static function (Application $app): array {
    $mine = lab_course('my-course');
    lab_lesson($mine, 'my-lesson');
    $foreign = lab_lesson(lab_course('foreign-course'), 'foreign-lesson');
    lab_act_as($app, lab_user('Scoped Learner'));
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $mine)['json']['data']['id'] ?? 0);
    $r = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/lessons/{$foreign->getKey()}/complete");

    return ['status' => $r['status'], 'completions' => LessonCompletion::query()->count(), 'summary' => lab_summary($enrollment)];
};

// ------------------------------------------------------------------ scoring
// Multiple choice (2 points), multiple select (1, the right set is {A, C}) and
// true/false (1): four points, passing at 70%, two attempts.
$scenarios['scoring-attempts'] = static function (Application $app): array {
    $course = lab_course('scored-course');
    $test = Test::query()->create(['slug' => 'scored-test', 'title' => 'Scored', 'course_id' => $course->getKey(), 'passing_score' => 70, 'max_attempts' => 2]);
    $mc = Question::query()->create(['test_id' => $test->getKey(), 'prompt' => 'MC', 'type' => 'multiple_choice', 'points' => 2, 'sort_order' => 1]);
    $mcRight = $mc->options()->create(['label' => 'yes', 'is_correct' => true])->getKey();
    $mcWrong = $mc->options()->create(['label' => 'no', 'is_correct' => false])->getKey();
    $ms = Question::query()->create(['test_id' => $test->getKey(), 'prompt' => 'MS', 'type' => 'multiple_select', 'points' => 1, 'sort_order' => 2]);
    $a = $ms->options()->create(['label' => 'A', 'is_correct' => true])->getKey();
    $b = $ms->options()->create(['label' => 'B', 'is_correct' => false])->getKey();
    $c = $ms->options()->create(['label' => 'C', 'is_correct' => true])->getKey();
    $tf = Question::query()->create(['test_id' => $test->getKey(), 'prompt' => 'TF', 'type' => 'true_false', 'points' => 1, 'sort_order' => 3]);
    $tfTrue = $tf->options()->create(['label' => 'True', 'is_correct' => true])->getKey();
    $tfFalse = $tf->options()->create(['label' => 'False', 'is_correct' => false])->getKey();
    lab_act_as($app, lab_user('Scored Learner'));
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $course)['json']['data']['id'] ?? 0);

    // Attempt 1: MC right (2), MS a superset {A, B, C} (0), TF wrong (0) = 2/4.
    $one = lab_take($app, $enrollment, $test, [['question_id' => $mc->getKey(), 'answer' => $mcRight],
        ['question_id' => $ms->getKey(), 'answer' => ['option_ids' => [$a, $b, $c]]], ['question_id' => $tf->getKey(), 'answer' => $tfFalse]]);
    $oneAnswers = AttemptAnswer::query()->where('test_attempt_id', $one['attempt'])->orderBy('question_id')->pluck('is_correct')->all();
    // Resubmitting a finished attempt changes nothing.
    $resubmit = lab_api($app, 'POST', "attempts/{$one['attempt']}/submit", ['answers' => [['question_id' => $mc->getKey(), 'answer' => $mcRight],
        ['question_id' => $ms->getKey(), 'answer' => ['option_ids' => [$c, $a]]], ['question_id' => $tf->getKey(), 'answer' => $tfTrue]]]);
    // Attempt 2: MC wrong (0), MS exactly {C, A} (1), TF right (1) = 2/4; then all right is not possible: max 2.
    $two = lab_take($app, $enrollment, $test, [['question_id' => $mc->getKey(), 'answer' => $mcWrong],
        ['question_id' => $ms->getKey(), 'answer' => ['option_ids' => [$c, $a]]], ['question_id' => $tf->getKey(), 'answer' => $tfTrue]]);
    $twoAnswers = AttemptAnswer::query()->where('test_attempt_id', $two['attempt'])->orderBy('question_id')->pluck('is_correct')->all();
    $third = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/tests/{$test->getKey()}/attempts");

    // A second learner gets everything right on the first attempt: 4/4.
    lab_act_as($app, lab_user('Perfect Learner'));
    $perfectEnrollment = Enrollment::query()->findOrFail(lab_enrol($app, $course)['json']['data']['id'] ?? 0);
    $perfect = lab_take($app, $perfectEnrollment, $test, [['question_id' => $mc->getKey(), 'answer' => $mcRight],
        ['question_id' => $ms->getKey(), 'answer' => ['option_ids' => [$a, $c]]], ['question_id' => $tf->getKey(), 'answer' => $tfTrue]]);

    return [
        'one' => ['score' => $one['score'], 'passed' => $one['passed'], 'answers' => array_map(static fn ($v) => $v === null ? null : (bool) $v, $oneAnswers)],
        'resubmit' => ['status' => $resubmit['status'], 'score_after' => (float) TestAttempt::query()->find($one['attempt'])?->score],
        'two' => ['score' => $two['score'], 'passed' => $two['passed'], 'answers' => array_map(static fn ($v) => $v === null ? null : (bool) $v, $twoAnswers)],
        'third_start' => $third['status'],
        'attempts' => TestAttempt::query()->where('enrollment_id', $enrollment->getKey())->count(),
        'perfect' => ['score' => $perfect['score'], 'passed' => $perfect['passed']],
        'perfect_status' => $perfectEnrollment->fresh()->status?->value,
    ];
};
$scenarios['scoring-short-answer'] = static function (Application $app): array {
    $course = lab_course('essay-course');
    $test = Test::query()->create(['slug' => 'essay-test', 'title' => 'Essay', 'course_id' => $course->getKey(), 'passing_score' => 50]);
    $q = Question::query()->create(['test_id' => $test->getKey(), 'prompt' => 'Explain', 'type' => 'short_answer', 'points' => 1]);
    lab_act_as($app, lab_user('Essay Learner'));
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $course)['json']['data']['id'] ?? 0);
    $r = lab_take($app, $enrollment, $test, [['question_id' => $q->getKey(), 'answer' => 'Because it is safe.']]);

    return ['passed' => $r['passed'], 'score' => $r['score'], 'status' => $enrollment->fresh()->status?->value];
};

// --------------------------------------------------------------- in-person
$scenarios['inperson-lessons-ignored'] = static function (Application $app): array {
    $course = lab_course('classroom-course', ['delivery_mode' => 'in_person', 'hours' => 6]);
    $lesson = lab_lesson($course, 'handout');
    lab_act_as($app, lab_user('Classroom Learner'));
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $course)['json']['data']['id'] ?? 0);
    $complete = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/lessons/{$lesson->getKey()}/complete");

    return ['complete' => $complete['status'], 'completions' => LessonCompletion::query()->count(), 'summary' => lab_summary($enrollment)];
};
$scenarios['inperson-attendance'] = static function (Application $app) use ($adminEmail): array {
    $course = lab_course('workshop-course', ['delivery_mode' => 'in_person', 'hours' => 6]);
    $learner = lab_user('Workshop Learner');
    lab_act_as($app, $learner);
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $course)['json']['data']['id'] ?? 0);
    $own = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/attendances", ['hours' => 6, 'attended_on' => now()->toDateString()]);
    $read = lab_api($app, 'GET', "enrollments/{$enrollment->getKey()}/attendances");
    $afterOwn = Attendance::query()->count();
    lab_act_as($app, lab_user('Admin', $adminEmail));
    $first = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/attendances", ['hours' => 4, 'attended_on' => now()->subDay()->toDateString()]);
    $mid = lab_summary($enrollment);
    $second = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/attendances", ['hours' => 2, 'attended_on' => now()->toDateString()]);

    return ['learner_records' => $own['status'], 'learner_reads' => $read['status'], 'rows_after_learner' => $afterOwn,
        'admin_first' => $first['status'], 'mid' => $mid, 'admin_second' => $second['status'], 'end' => lab_summary($enrollment)];
};
// Hybrid: two lessons online, four attendance hours; the two halves average.
$scenarios['hybrid-average'] = static function (Application $app) use ($adminEmail): array {
    $course = lab_course('blended-course', ['delivery_mode' => 'hybrid', 'hours' => 10, 'attendance_hours' => 4]);
    $l1 = lab_lesson($course, 'blend-one');
    $l2 = lab_lesson($course, 'blend-two');
    $learner = lab_user('Blended Learner');
    $admin = lab_user('Admin', $adminEmail);
    lab_act_as($app, $learner);
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $course)['json']['data']['id'] ?? 0);
    lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/lessons/{$l1->getKey()}/complete");
    lab_act_as($app, $admin);
    lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/attendances", ['hours' => 2, 'attended_on' => now()->toDateString()]);
    $half = lab_summary($enrollment);
    lab_act_as($app, $learner);
    lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/lessons/{$l2->getKey()}/complete");
    $online = lab_summary($enrollment);
    lab_act_as($app, $admin);
    lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/attendances", ['hours' => 2, 'attended_on' => now()->toDateString()]);

    return ['half' => $half, 'online_done' => $online, 'end' => lab_summary($enrollment)];
};

// ------------------------------------------------------------- certificates
$scenarios['cert-flow'] = static function (Application $app) use ($adminEmail): array {
    $course = lab_course('certified-course');
    $lesson = lab_lesson($course, 'only-lesson');
    $learner = lab_user('Certified Learner');
    lab_act_as($app, $learner);
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $course)['json']['data']['id'] ?? 0);
    $early = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/certificate");
    lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/lessons/{$lesson->getKey()}/complete");
    $issued = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/certificate");
    $again = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/certificate");
    $code = (string) ($issued['json']['data']['verification_code'] ?? '');
    $id = $issued['json']['data']['id'] ?? 0;
    $pdf = lab_request($app, 'GET', "/api/courses/certificates/{$id}/pdf", [], ['Accept' => 'application/pdf']);
    $learnerRevoke = lab_api($app, 'POST', "certificates/{$id}/revoke", ['reason' => 'self']);
    $app['auth']->guard('web')->forgetUser();
    $verify = lab_api($app, 'GET', 'verify/'.$code);
    lab_act_as($app, lab_user('Admin', $adminEmail));
    $revoke = lab_api($app, 'POST', "certificates/{$id}/revoke", ['reason' => 'issued in error']);
    $app['auth']->guard('web')->forgetUser();
    $after = lab_api($app, 'GET', 'verify/'.$code);
    $unknown = lab_api($app, 'GET', 'verify/no-such-code-anywhere');

    return [
        'early' => $early['status'], 'issued' => $issued['status'], 'code' => $code, 'again_same' => ($again['json']['data']['id'] ?? 'x') === $id,
        'certificates' => Certificate::query()->count(),
        'pdf' => ['status' => $pdf['status'], 'type' => $pdf['type'], 'magic' => substr($pdf['body'], 0, 5), 'bytes' => strlen($pdf['body'])],
        'learner_revoke' => $learnerRevoke['status'],
        'verify' => ['status' => $verify['status'], 'valid' => $verify['json']['valid'] ?? null, 'leaks_email' => str_contains($verify['body'], (string) $learner->email)],
        'revoke' => $revoke['status'],
        'after' => ['status' => $after['status'], 'valid' => $after['json']['valid'] ?? null, 'revoked_at' => ($after['json']['revoked_at'] ?? null) !== null],
        'unknown' => ['status' => $unknown['status'], 'valid' => $unknown['json']['valid'] ?? null],
    ];
};

// --------------------------------------------------------------- answer-key
// Who receives a test's answer key: is_correct on the options and the explanation.
$answerFixture = static function (): array {
    $course = lab_course('quiz-course');
    $quiz = lab_quiz('key-quiz', ['course_id' => $course->getKey()]);

    return ['course' => $course] + $quiz;
};
$leaks = static fn (string $body): array => ['is_correct' => str_contains($body, '"is_correct"'), 'explanation' => str_contains($body, 'lab-explanation-key-quiz')];
$scenarios['answers-anonymous'] = static function (Application $app) use ($answerFixture, $leaks): array {
    $f = $answerFixture();
    $options = lab_api($app, 'GET', 'questions/'.$f['question']->getKey().'/options');
    $questions = lab_api($app, 'GET', 'tests/key-quiz/questions');

    return ['options' => ['status' => $options['status']] + $leaks($options['body']), 'questions' => ['status' => $questions['status']] + $leaks($questions['body'])];
};
$scenarios['answers-attempt'] = static function (Application $app) use ($answerFixture, $leaks): array {
    $f = $answerFixture();
    lab_act_as($app, lab_user('Quiz Taker'));
    $enrollment = Enrollment::query()->findOrFail(lab_enrol($app, $f['course'])['json']['data']['id'] ?? 0);
    $start = lab_api($app, 'POST', "enrollments/{$enrollment->getKey()}/tests/{$f['test']->getKey()}/attempts");
    $options = lab_api($app, 'GET', 'questions/'.$f['question']->getKey().'/options');

    return ['start' => ['status' => $start['status'], 'has_questions' => str_contains($start['body'], 'Pick the right one')] + $leaks($start['body']),
        'options' => ['status' => $options['status']] + $leaks($options['body'])];
};
$scenarios['answers-admin'] = static function (Application $app) use ($answerFixture, $leaks, $adminEmail): array {
    $f = $answerFixture();
    lab_act_as($app, lab_user('Admin', $adminEmail));
    $options = lab_api($app, 'GET', 'questions/'.$f['question']->getKey().'/options');

    return ['options' => ['status' => $options['status'], 'right_marked' => collect($options['json']['data'] ?? [])->firstWhere('id', $f['right'])['is_correct'] ?? null] + $leaks($options['body'])];
};

lab_run($doc, $scenarios, 'laravel-courses', 'particle-academy/laravel-courses', (string) $job['out']);
