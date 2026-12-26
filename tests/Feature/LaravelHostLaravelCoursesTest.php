<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LaravelHost\LaravelCoursesChecks;
use App\Lab\LaravelHost\LaravelHostBriefs;
use App\Lab\LaravelHost\LaravelHostScenarios;
use App\Lab\LaravelHost\StepBook;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `laravel-courses-host-v1`: particle-academy/laravel-courses in a REAL
 * Laravel host (the starter kit, the candidate, and the half a consumer
 * writes, the overlay lanes/laravel-host/laravel-courses/host), driven
 * in-process and over HTTP with a real Fortify sign-in.
 *
 * The runs under tests/Fixtures/laravel-host/laravel-courses are REAL
 * captures (LaravelHostRunner::capture):
 *
 * - `candidate`: the candidate as it is (main, a1281e2). It fails exactly
 *   `answer-key`, a real defect: the question and option resources include
 *   is_correct and the explanation unless the CALLER asks to hide them, so an
 *   anonymous visitor and a learner starting an attempt both receive the key.
 * - `good`: the candidate with ONE fix (courses-answers-hidden: the two
 *   resources hide the key unless AuthorizesCourseAdmin allows the request).
 *   It passes every step, which shows the checks can pass.
 * - one per deliberately broken host, each the fixed baseline plus ONE
 *   defect (named in the fixture's `sabotage`), failing exactly its step.
 *
 * Every step also has a mutant that fails exactly it.
 */
final class LaravelHostLaravelCoursesTest extends TestCase
{
    private const LANE = 'laravel-courses';

    public function test_the_real_good_run_passes_every_step(): void
    {
        $out = LaravelCoursesChecks::evaluate($this->real('good'));

        $this->assertSame([], $out['failures']);
        $this->assertSame(LaravelCoursesChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame(array_fill(0, count(LaravelCoursesChecks::STEPS), true), array_column($out['steps'], 'pass'));
    }

    public function test_the_real_candidate_fails_exactly_the_answer_key(): void
    {
        $run = $this->real('candidate');
        $this->assertSame('none', $run['sabotage']);

        $out = LaravelCoursesChecks::evaluate($run);
        $this->assertSame(['answer-key'], $this->failed($out));
        $this->assertStringContainsString('received the answer key', $this->step($out, 'answer-key')['problems'][0]);
    }

    public function test_the_good_run_is_a_real_capture_of_every_scenario_and_the_client_leg(): void
    {
        $run = $this->real('good');
        $this->assertSame('courses-answers-hidden', $run['sabotage']);
        $this->assertSame('laravel-courses', $run['repo']);
        $this->assertTrue($run['fixture_visible']);
        $this->assertSame(LaravelHostScenarios::inProcess('laravel-courses'), array_keys($run['inproc']['scenarios']));
        $this->assertSame('0.4.0', $run['inproc']['versions']['laravel-courses']['changelog']);
        $this->assertMatchesRegularExpression('#^http://127\.0\.0\.1:\d+$#', $run['base']);
        // The learner really signed in and the PDF is a real one.
        $this->assertSame(200, $run['live']['learner']['login']['status']);
        $this->assertSame('%PDF-', $run['inproc']['scenarios']['cert-flow']['pdf']['magic']);
        // The two consumer-facing findings travel with the capture.
        $this->assertCount(2, $run['live']['findings']);
    }

    /** @return array<string, array{0:string, 1:list<string>}> */
    public static function brokenHosts(): array
    {
        return [
            // ProgressService as before 5c442b0: only course-level tests count.
            'module- and lesson-level tests are invisible to progress' => ['courses-progress-course-only', ['progress']],
            // FreeEnrollmentOnly as before 7a2babb: anyone self-enrols in anything.
            'a learner self-enrols in a priced course' => ['courses-self-enrol-open', ['self-enrolment']],
            // allow_input_user_id defaulting to true, as before it was turned off.
            'a caller-supplied learner id is an identity' => ['courses-input-user-id', ['learner-identity']],
            // DenyAllCourseAdmin allowing everyone.
            'the unbound authorizer allows authoring' => ['courses-authoring-open', ['authoring']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('brokenHosts')]
    public function test_a_deliberately_broken_host_fails_exactly_its_step(string $fixture, array $expected): void
    {
        $run = $this->real($fixture);
        $this->assertSame($fixture, $run['sabotage'], 'a broken-host fixture names its patch');

        $this->assertSame($expected, $this->failed(LaravelCoursesChecks::evaluate($run)));
    }

    /**
     * Each mutant breaks one fact the run recorded, and must fail exactly the
     * steps named. They pin the checks themselves, not the host.
     *
     * @return array<string, array{0:list<string>, 1:callable}>
     */
    public static function mutants(): array
    {
        return [
            'a learner created a course' => [['authoring'], static function (array &$r): void {
                $r['inproc']['scenarios']['author-non-admin']['create'] = 201;
                $r['inproc']['scenarios']['author-non-admin']['row'] = true;
            }],
            'a slug rewritten by a title' => [['authoring'], static function (array &$r): void {
                $r['inproc']['scenarios']['author-admin']['slugs'][0] = 'fire-safety-advanced';
            }],
            'a visitor created a course live' => [['authoring'], static function (array &$r): void {
                $r['live']['anonymous']['create'] = ['status' => 201, 'row' => 1];
            }],
            'a priced course self-enrolled' => [['self-enrolment'], static function (array &$r): void {
                $r['inproc']['scenarios']['enrol-priced'] = ['status' => 200, 'rows' => 1];
            }],
            'a second enrollment on repeat' => [['self-enrolment'], static function (array &$r): void {
                $r['inproc']['scenarios']['enrol-free']['rows'] = 2;
            }],
            'the paid enrollment not returned' => [['self-enrolment'], static function (array &$r): void {
                $r['inproc']['scenarios']['enrol-paid-existing']['status'] = 403;
            }],
            'an X-Learner-Id enrolled the victim' => [['learner-identity'], static function (array &$r): void {
                $r['inproc']['scenarios']['identity-anonymous']['header'] = 201;
                $r['inproc']['scenarios']['identity-anonymous']['rows_for_victim'] = 2;
            }],
            'another learner read an enrollment' => [['learner-identity'], static function (array &$r): void {
                $r['inproc']['scenarios']['identity-foreign']['show'] = 200;
            }],
            'a visitor enrolled the victim live' => [['learner-identity'], static function (array &$r): void {
                $r['live']['anonymous']['enrol_as_victim']['victim_rows_after'] = 2;
            }],
            'complete before the last test' => [['progress'], static function (array &$r): void {
                $r['inproc']['scenarios']['progress-stages']['stages']['module-quiz']['status'] = 'completed';
            }],
            'a percentage off by one item' => [['progress'], static function (array &$r): void {
                $r['inproc']['scenarios']['progress-stages']['stages']['lesson-two']['overall_percent'] = 50;
            }],
            'completed twice' => [['progress'], static function (array &$r): void {
                $r['inproc']['scenarios']['progress-stages']['completed_events'] = 2;
            }],
            'a superset counted right' => [['scoring'], static function (array &$r): void {
                $r['inproc']['scenarios']['scoring-attempts']['one']['answers'] = [true, true, false];
            }],
            'a third attempt allowed' => [['scoring'], static function (array &$r): void {
                $r['inproc']['scenarios']['scoring-attempts']['third_start'] = 201;
                $r['inproc']['scenarios']['scoring-attempts']['attempts'] = 3;
            }],
            'a short answer auto-failed' => [['scoring'], static function (array &$r): void {
                $r['inproc']['scenarios']['scoring-short-answer']['passed'] = false;
            }],
            'a learner recorded their own hours' => [['in-person'], static function (array &$r): void {
                $r['inproc']['scenarios']['inperson-attendance']['learner_records'] = 201;
                $r['inproc']['scenarios']['inperson-attendance']['rows_after_learner'] = 1;
            }],
            'hybrid halves added, not averaged' => [['in-person'], static function (array &$r): void {
                $r['inproc']['scenarios']['hybrid-average']['online_done']['overall_percent'] = 100;
            }],
            'an in-person lesson counted' => [['in-person'], static function (array &$r): void {
                $r['inproc']['scenarios']['inperson-lessons-ignored']['completions'] = 1;
            }],
            'a certificate for an incomplete enrollment' => [['certificates'], static function (array &$r): void {
                $r['inproc']['scenarios']['cert-flow']['early'] = 201;
            }],
            'a revoked certificate still valid' => [['certificates'], static function (array &$r): void {
                $r['inproc']['scenarios']['cert-flow']['after']['valid'] = true;
            }],
            'the PDF is not a PDF' => [['certificates'], static function (array &$r): void {
                $r['inproc']['scenarios']['cert-flow']['pdf']['magic'] = '<html';
            }],
            'verify leaks the email live' => [['certificates'], static function (array &$r): void {
                $r['live']['verify']['seeded']['leaks_email'] = true;
            }],
            'the attempt carries the key' => [['answer-key'], static function (array &$r): void {
                $r['inproc']['scenarios']['answers-attempt']['start']['is_correct'] = true;
            }],
            'the admin lost the key' => [['answer-key'], static function (array &$r): void {
                $r['inproc']['scenarios']['answers-admin']['options']['right_marked'] = null;
            }],
            'a visitor got the explanation live' => [['answer-key'], static function (array &$r): void {
                $r['live']['answers']['anonymous_questions']['explanation'] = true;
            }],
            'an unknown slug is a 500' => [['catalogue'], static function (array &$r): void {
                $r['live']['catalogue']['unknown']['status'] = 500;
            }],
            'a draft in the published listing' => [['catalogue'], static function (array &$r): void {
                $r['live']['catalogue']['published_only']['slugs'][] = 'lab-live-draft-course';
            }],
            '/up is a 500' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['status'] = 500;
            }],
            '/up is a 200 that is not the health answer' => [['host-boots'], static function (array &$r): void {
                $r['host_boots']['health_page'] = false;
            }],
            'no version recorded' => [['versions'], static function (array &$r): void {
                $r['inproc']['versions']['laravel-courses']['changelog'] = null;
            }],
            'a scenario never observed' => [['scoring'], static function (array &$r): void {
                unset($r['inproc']['scenarios']['scoring-short-answer']);
            }],
        ];
    }

    /** @param list<string> $steps */
    #[DataProvider('mutants')]
    public function test_each_mutant_fails_exactly_its_step(array $steps, callable $mutate): void
    {
        $run = $this->real('good');
        $mutate($run);

        $this->assertSame($steps, $this->failed(LaravelCoursesChecks::evaluate($run)));
    }

    public function test_every_step_is_failed_alone_by_some_mutant(): void
    {
        $alone = [];
        foreach (self::mutants() as [$steps]) {
            if (count($steps) === 1) {
                $alone[] = $steps[0];
            }
        }

        $this->assertSame(LaravelCoursesChecks::STEPS, array_values(array_intersect(LaravelCoursesChecks::STEPS, $alone)));
    }

    public function test_unknown_is_never_a_pass_and_never_a_fail(): void
    {
        // The server is not reading the seeded database: every live-only step is unknown.
        $run = $this->real('good');
        $run['fixture_visible'] = false;
        $out = LaravelCoursesChecks::evaluate($run);
        $this->assertSame(['authoring', 'self-enrolment', 'learner-identity', 'certificates', 'answer-key', 'catalogue'], $this->failed($out));
        $this->assertTrue(StepBook::onlyUnknown($out['failures']));

        // ...but a real in-process failure in a live step is still a failure.
        $run['inproc']['scenarios']['identity-foreign']['show'] = 200;
        $out = LaravelCoursesChecks::evaluate($run);
        $this->assertFalse($this->step($out, 'learner-identity')['unknown']);
        $this->assertFalse(StepBook::onlyUnknown($out['failures']));
    }

    public function test_a_capture_error_fails_and_an_empty_run_passes_nothing(): void
    {
        $run = $this->real('good');
        $run['errors'] = ['RuntimeException: boom'];
        $this->assertNotSame([], LaravelCoursesChecks::evaluate($run)['failures']);

        $run = $this->real('good');
        $run['live']['errors'] = ['the client leg died'];
        $this->assertNotSame([], LaravelCoursesChecks::evaluate($run)['failures']);

        $out = LaravelCoursesChecks::evaluate([]);
        $this->assertSame(LaravelCoursesChecks::STEPS, array_column($out['steps'], 'call'));
        $this->assertSame([], array_column(array_filter($out['steps'], static fn (array $s): bool => $s['pass']), 'call'));
    }

    public function test_the_brief_names_every_check_in_order_and_the_script_every_step(): void
    {
        $brief = LaravelHostBriefs::find('laravel-courses-host-v1');
        $this->assertSame('laravel-courses', $brief['repo']);
        preg_match_all('/^- ([a-z-]+):/m', $brief['structural'], $named);
        $this->assertSame(LaravelCoursesChecks::STEPS, $named[1]);

        $doc = LaravelHostScenarios::load('laravel-courses');
        $this->assertSame(array_values(array_diff(LaravelCoursesChecks::STEPS, ['host-boots', 'versions'])), array_keys($doc['steps']));
        $ids = LaravelHostScenarios::inProcess('laravel-courses');
        $this->assertSame(array_values(array_unique($ids)), $ids);
        $this->assertFalse(LaravelHostScenarios::hasAux('laravel-courses'));
    }

    // ----------------------------------------------------------------- helpers

    /** @return list<string> */
    private function failed(array $out): array
    {
        return array_values(array_column(array_filter($out['steps'], static fn (array $s): bool => ! $s['pass']), 'call'));
    }

    /** @return array<string,mixed> */
    private function step(array $out, string $call): array
    {
        foreach ($out['steps'] as $step) {
            if ($step['call'] === $call) {
                return $step;
            }
        }
        $this->fail("no step {$call}");
    }

    /** @return array<string,mixed> */
    private function real(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/laravel-host/'.self::LANE."/run-{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }
}
