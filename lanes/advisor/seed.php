<?php

declare(strict_types=1);
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;

$app = require __DIR__.'/host-bootstrap.php';
$kernel = $app->make(Kernel::class);
$code = $kernel->call('migrate', ['--force' => true]);
echo $kernel->output();
if ($code !== 0) {
    exit($code);
}
foreach ([1, 2] as $id) {
    User::query()->forceCreate(['id' => $id, 'name' => 'Advisor user '.$id,
        'email' => 'advisor-'.$id.'@example.invalid', 'password' => Hash::make('fixture-only'),
        'email_verified_at' => now()]);
}
echo "Two isolated advisor users seeded.\n";
