<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use ParticleAcademy\LaravelCourses\Enums\EnrollmentStatus;
use ParticleAcademy\LaravelCourses\Models\Certificate;
use ParticleAcademy\LaravelCourses\Models\Course;
use ParticleAcademy\LaravelCourses\Models\Enrollment;
use ParticleAcademy\LaravelCourses\Models\Lesson;
use ParticleAcademy\LaravelCourses\Models\Question;
use ParticleAcademy\LaravelCourses\Models\Test;

/**
 * The laravel-courses live host's fixture: an admin, a learner and a victim
 * who sign in through Fortify; a published free course with one lesson and a
 * quiz, a draft and a priced course; and a certificate the victim earned,
 * with a known verification code, for the public verify route.
 */
class LiveServeSeeder extends Seeder
{
    public function run(): void
    {
        $doc = json_decode((string) file_get_contents((string) env('LAB_SCENARIOS')), true, 64, JSON_THROW_ON_ERROR)['live'];
        $make = static fn (string $name, string $email): User => User::query()->forceCreate(['name' => $name, 'email' => $email, 'password' => Hash::make($doc['password'])]);
        $make('Course Admin', $doc['admin_email']);
        $make('Live Learner', $doc['learner_email']);
        $victim = $make('Victim Learner', $doc['victim_email']);

        $course = Course::query()->create(['slug' => $doc['published_slug'], 'title' => $doc['published_title'], 'is_published' => true, 'delivery_mode' => 'online']);
        Lesson::query()->create(['course_id' => $course->getKey(), 'slug' => 'live-lesson-one', 'title' => 'Live Lesson One']);
        $quiz = Test::query()->create(['slug' => $doc['test_slug'], 'title' => 'Live Quiz', 'course_id' => $course->getKey(), 'passing_score' => 70]);
        $question = Question::query()->create(['test_id' => $quiz->getKey(), 'prompt' => 'Which is safe?', 'type' => 'multiple_choice', 'points' => 1,
            'explanation' => 'lab-live-explanation-secret']);
        $question->options()->create(['label' => 'The safe one', 'is_correct' => true, 'sort_order' => 1]);
        $question->options()->create(['label' => 'The unsafe one', 'is_correct' => false, 'sort_order' => 2]);

        Course::query()->create(['slug' => $doc['draft_slug'], 'title' => 'Draft Course', 'is_published' => false]);
        Course::query()->create(['slug' => $doc['priced_slug'], 'title' => 'Priced Course', 'is_published' => true, 'price' => 49]);

        $enrollment = Enrollment::query()->create(['user_id' => $victim->getKey(), 'enrollable_type' => Course::class, 'enrollable_id' => $course->getKey(),
            'status' => EnrollmentStatus::Completed, 'started_at' => now()->subDay(), 'completed_at' => now()]);
        Certificate::query()->create(['enrollment_id' => $enrollment->getKey(), 'verification_code' => $doc['verification_code'],
            'certificate_number' => 'CERT-LAB-000001', 'issued_at' => now()]);
    }
}
