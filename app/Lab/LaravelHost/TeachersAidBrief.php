<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

final class TeachersAidBrief
{
    public static function get(): array
    {
        return ['slug' => TeachersAidChecks::SLUG, 'title' => 'Teachers-aid: reviewed plans and unfinished scripted turns',
            'brief' => 'Install the selected Teachers-aid Composer candidate in an isolated Laravel app with an app-owned course model and SQLite tables. A scripted driver proposes a course without writing it, then a separate explicit review applies exactly one unpublished course. Exercise refusal, content-filter, length, pause, error, other, unknown, empty and future finish reasons after an earlier valid proposal; none may execute its attached tool, save a completed reply or change business rows. The earlier proposal stays pending. Refuse an unconfigured entity without discarding the prior proposal. Reload a saved reply without completion metadata unchanged. Every behavior is driven through loopback HTTP; no provider or model is called.',
            'structural' => 'Eight independent checks over raw HTTP and a separate final SQLite read. Exact retained candidate bytes must agree with Composer lock, installed metadata, path marker and loaded method files. Bounded run-specific post-return witnesses cover the selected respondTo, original tool handler, PlanApplier and legacy TurnResult code. Recheck consumer source, immutable original receipts and selection at settlement. Imports, released substitutions, partial drivers and failed behavior earn no candidate credit.',
            'semantic' => 'Scripted consumer; no paid semantic reviewer.'];
    }
}
