<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

final class LiveServeSeeder extends Seeder
{
    public function run(): void
    {
        User::query()->forceCreate(['name' => 'lab-xfiles-owned-database', 'email' => 'xfiles-host@example.test', 'password' => 'unused-fixture-password']);
    }
}
