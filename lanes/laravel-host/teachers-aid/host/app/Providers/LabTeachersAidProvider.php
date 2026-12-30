<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\TeacherCourse;
use App\Support\ObservedTeacher;
use App\Support\ObservedTeacherApplier;
use App\Support\TeacherObservation;
use App\Support\TeacherScript;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use ParticleAcademy\TeachersAid\Agent\TurnResult;
use ParticleAcademy\TeachersAid\Chat\Message;
use ParticleAcademy\TeachersAid\Plan\ChangePlan;

final class LabTeachersAidProvider extends ServiceProvider
{
    public function boot(): void
    {
        config(['teachers-aid.entities' => ['course' => TeacherCourse::class], 'teachers-aid.relations' => []]);
        Route::get('/__lab/teachers-aid', fn () => response()->json(['fixture' => 'scripted-teacher-host', 'legacy' => DB::table('lab_teacher_replies')->where('scenario', 'legacy')->count()]));
        $fence = static function (Request $request): void {
            $job = json_decode((string) file_get_contents((string) getenv('LAB_TEACHERS_JOB')), true, flags: JSON_THROW_ON_ERROR);
            abort_unless(is_string($job['nonce'] ?? null) && hash_equals($job['nonce'], (string) $request->header('X-Lab-Run')), 403);
        };
        Route::post('/__lab/teachers-aid/turn', function (Request $request) use ($fence) {
            $fence($request);
            $scenario = $request->string('scenario')->toString();
            abort_unless(in_array($scenario, ['normal', 'refused', 'bad-refusal', 'bad-content-filter', 'bad-length', 'bad-pause', 'bad-error', 'bad-other', 'bad-unknown', 'bad-empty', 'bad-future'], true), 422);
            $before = TeacherObservation::rows();
            $caseBefore = DB::table('lab_teacher_replies')->where('scenario', $scenario)->count();
            $observation = new TeacherObservation($scenario);
            // Laravel's input middleware converts empty strings to null. Preserve
            // the actual transport value: empty metadata is not a legacy driver.
            $raw = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $driver = new TeacherScript($observation, str_starts_with($scenario, 'bad-') ? $raw['reason'] : null);
            $result = (new ObservedTeacher($driver, $observation))->respondTo(Message::user('Draft a course for review.'));
            $wire = $result->toArray();
            $id = null;
            if ($wire['completed'] ?? true) {
                $id = DB::table('lab_teacher_replies')->insertGetId(['scenario' => $scenario, 'state' => 'pending', 'payload' => json_encode($wire, JSON_THROW_ON_ERROR)]);
            }

            return response()->json(['scenario' => $scenario, 'turn_id' => $id, 'turn' => $wire, 'driver_calls' => $driver->calls,
                'tool_calls' => $observation->tools, 'before_calls' => $observation->before, 'after_tools' => $observation->after,
                'business_before' => $before, 'business_after' => TeacherObservation::rows(), 'business_writes' => $observation->writes,
                'case_before' => $caseBefore, 'case_after' => DB::table('lab_teacher_replies')->where('scenario', $scenario)->count(), 'execution' => $observation->events]);
        });
        Route::post('/__lab/teachers-aid/apply/{id}', function (Request $request, int $id) use ($fence) {
            $fence($request);
            $observation = new TeacherObservation('apply');
            // Explicit review belongs to the consumer, separate from the agent turn.
            if ($request->input('approved') !== true) {
                return response()->json(['rows' => TeacherObservation::rows(), 'business_writes' => $observation->writes], 403);
            }
            $saved = DB::table('lab_teacher_replies')->where('id', $id)->where('scenario', 'normal')->where('state', 'pending')->first();
            abort_if($saved === null, 409);
            $wire = json_decode($saved->payload, true, flags: JSON_THROW_ON_ERROR);
            $refs = (new ObservedTeacherApplier($observation))->apply(ChangePlan::fromArray($wire['plan']));
            DB::table('lab_teacher_replies')->where('id', $id)->update(['state' => 'applied']);

            return response()->json(['refs' => $refs, 'rows' => TeacherObservation::rows(), 'business_writes' => $observation->writes, 'state' => 'applied', 'execution' => $observation->events], 201);
        });
        Route::get('/__lab/teachers-aid/legacy', function (Request $request) use ($fence) {
            $fence($request);
            $observation = new TeacherObservation('legacy');
            $saved = json_decode(DB::table('lab_teacher_replies')->where('scenario', 'legacy')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
            $reply = new TurnResult($saved['reply'], ChangePlan::fromArray($saved['plan']), $saved['steps'], $saved['hit_step_limit']);
            $wire = $reply->toArray();
            $observation->returned('legacy', TurnResult::class, 'toArray', $wire);
            $completed = $wire['completed'] ?? true;

            return response()->json(['saved' => $saved, 'wire' => $wire, 'completed' => $completed, 'display' => $completed ? 'ordinary' : 'unfinished', 'business_writes' => $observation->writes, 'execution' => $observation->events]);
        });
    }
}
