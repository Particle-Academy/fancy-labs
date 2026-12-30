<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\TeacherCourse;
use Illuminate\Support\Facades\DB;
use ParticleAcademy\TeachersAid\Plan\ChangePlan;
use ReflectionMethod;
use RuntimeException;

/** Post-return witnesses are observations; only the independent lab judges them. */
final class TeacherObservation
{
    public array $events = [];

    public array $before = [];

    public array $after = [];

    public array $tools = [];

    public int $writes = 0;

    public ?ChangePlan $plan = null;

    public function __construct(public readonly string $scenario)
    {
        DB::listen(function ($query): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1 && str_contains($query->sql, 'lab_teacher_courses')) {
                $this->writes++;
            }
        });
    }

    public static function rows(): array
    {
        return TeacherCourse::query()->orderBy('id')->get(['id', 'title', 'is_published'])->toArray();
    }

    public function snapshot(): array
    {
        return ['plan' => ($this->plan ?? new ChangePlan)->toArray(), 'rows' => self::rows(), 'business_writes' => $this->writes];
    }

    public function returned(string $kind, string $class, string $method, mixed $value, array $extra = []): void
    {
        $job = json_decode((string) file_get_contents((string) getenv('LAB_TEACHERS_JOB')), true, flags: JSON_THROW_ON_ERROR);
        if (! is_string($job['nonce'] ?? null)) {
            throw new RuntimeException('The isolated teacher job has no nonce.');
        }
        $reflection = new ReflectionMethod($class, $method);
        $file = $reflection->getFileName();
        $this->events[] = ['index' => count($this->events), 'scenario' => $this->scenario, 'kind' => $kind,
            'nonce_sha256' => hash('sha256', $job['nonce']), 'class' => $class, 'method' => $method,
            'file' => $file, 'sha256' => hash_file('sha256', $file), 'returned' => $value, ...$extra];
    }
}
