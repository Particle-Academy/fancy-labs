<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use FancyMlm\Laravel\Facades\Mlm;
use FancyMlm\Laravel\Models\Member;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * The fancy-mlm live host's fixture: two sponsors, each a user with a member
 * and one referral code in the campaign scope. The live leg reads them back
 * from /lab-mlm/fixture (which is also the visibility probe).
 */
class LiveServeSeeder extends Seeder
{
    public function run(): void
    {
        $live = json_decode((string) file_get_contents((string) env('LAB_SCENARIOS')), true, 64, JSON_THROW_ON_ERROR)['live'];
        foreach (['alpha', 'beta'] as $who) {
            $user = User::query()->forceCreate(['name' => 'Sponsor '.$who, 'email' => "sponsor-{$who}@example.test", 'password' => Hash::make($live['password'])]);
            $member = Member::query()->create(['user_id' => $user->getKey(), 'tier' => 'default', 'active' => true, 'meta' => ['label' => 'lab-mlm-sponsor-'.$who]]);
            Mlm::issueCode((string) $member->getKey(), $live['scope']);
        }
    }
}
