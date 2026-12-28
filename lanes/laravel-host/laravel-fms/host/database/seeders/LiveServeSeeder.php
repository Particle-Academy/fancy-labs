<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class LiveServeSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['one', 'two'] as $subject) {
            $user = User::query()->forceCreate(['name' => 'Fixture '.$subject, 'email' => $subject.'@example.test', 'password' => Hash::make('fixture-password')]);
            DB::table('lab_fms_usage')->insert(['user_id' => $user->id, 'used' => 0]);
        }
    }
}
