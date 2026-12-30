<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class TeacherCourse extends Model
{
    protected $table = 'lab_teacher_courses';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['is_published' => 'boolean'];
    }
}
