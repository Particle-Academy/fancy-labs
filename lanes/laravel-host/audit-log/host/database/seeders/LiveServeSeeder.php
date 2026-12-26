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
        $doc = json_decode((string) file_get_contents((string) env('LAB_SCENARIOS')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($doc['live']['accounts'] as $tenant => $email) {
            $user = User::query()->forceCreate(['name' => $tenant === 'tenant-a' ? 'lab-audit-log-owned-database' : 'Tenant B Person',
                'email' => $email, 'password' => Hash::make($doc['live']['password'])]);
            DB::table('lab_invoices')->insert(['tenant' => $tenant, 'user_id' => $user->id, 'status' => 'draft']);
        }
    }
}
