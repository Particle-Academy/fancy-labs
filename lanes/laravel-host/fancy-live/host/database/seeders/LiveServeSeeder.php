<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\LabRoom;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * The fancy-live live host's fixture: two users who sign in through the
 * starter kit's own Fortify route, each owning one room. The live leg reads
 * the ids back from /lab-live/rooms (which is also the visibility probe).
 */
class LiveServeSeeder extends Seeder
{
    public function run(): void
    {
        $doc = json_decode((string) file_get_contents((string) env('LAB_SCENARIOS')), true, 64, JSON_THROW_ON_ERROR)['live'];
        $owner = User::query()->forceCreate(['name' => 'Room Owner', 'email' => $doc['owner_email'], 'password' => Hash::make($doc['password'])]);
        $stranger = User::query()->forceCreate(['name' => 'Someone Else', 'email' => $doc['stranger_email'], 'password' => Hash::make($doc['password'])]);
        LabRoom::query()->create(['name' => 'lab-live-room-alpha', 'owner_id' => $owner->getKey()]);
        LabRoom::query()->create(['name' => 'lab-live-room-beta', 'owner_id' => $stranger->getKey()]);
    }
}
