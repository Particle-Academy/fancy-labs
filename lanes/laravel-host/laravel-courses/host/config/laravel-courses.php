<?php

declare(strict_types=1);
use App\Models\User;

/*
| The host's published laravel-courses config, trimmed to what this host
| changes. Laravel merges a published config over the package's one key deep,
| so every key left out here (defaults, certificates, allow_input_user_id)
| is the PACKAGE's default, which is what the lab certifies.
|
| The routes are mounted with the `web` group: a starter-kit host signs its
| learners in with Fortify sessions, and the catalogue and verify routes must
| stay public, so no `auth` here. Learner identity is the session user.
*/

return [
    'user_model' => User::class,

    'routes' => [
        'enabled' => true,
        'prefix' => 'api/courses',
        'middleware' => ['web'],
    ],
];
