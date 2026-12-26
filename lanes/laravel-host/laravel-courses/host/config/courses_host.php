<?php

declare(strict_types=1);

/*
| The host's own rule for who administers courses (App\Providers\LabCoursesProvider
| binds AuthorizesCourseAdmin to it): the users whose email is listed here.
*/

return [
    'admins' => ['course.admin@example.test'],
];
