<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class LiveServeSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('lab_teacher_replies')->insert(['scenario' => 'legacy', 'state' => 'pending', 'payload' => json_encode([
            'reply' => 'An answer saved before finish metadata.',
            'plan' => ['operations' => [], 'summary' => [], 'count' => 0], 'steps' => 1, 'hit_step_limit' => false,
        ], JSON_THROW_ON_ERROR)]);
    }
}
