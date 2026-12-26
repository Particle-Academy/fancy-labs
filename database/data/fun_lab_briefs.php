<?php

declare(strict_types=1);

/*
| The `fun-lab` benchmark (App\Lab\FunLab): a gamification season played
| through the candidate laravel-fun-lab in the starter kit. The structural
| text is what App\Lab\FunLab\FunLabChecks checks, step by step; keep the two
| in step.
*/

$structural = <<<'TXT'
A season is played through the candidate laravel-fun-lab, installed into the starter kit as a consumer installs it, against the host's own migrated SQLite database, and every step is judged from what the engine answered beside what the use case says must happen.
- The catalog sets up: two metrics with levels, a weighted group with levels, an achievement on a metric level, an achievement on a group level, a prize with one in stock, and a metric whose first level sits above zero.
- One award that crosses two levels announces both, in ascending order, and grants the level's achievement once; a later award past the same level grants nothing again.
- Group XP is weighted and truncated per metric before summing, and reaching the group level grants its achievement.
- A prize with one in stock goes to the first player and is refused to the second.
- The weekly board ranks on XP EARNED this week: a veteran with months-old XP who earned 1 this week ranks below players who earned more this week. The weekly board for one metric does the same for that metric. The all-time board still ranks on lifetime XP.
- Progress is measured from the current level's floor, and never goes below 0% for a player whose XP sits under level 1's own threshold.
- An opted-out player leaves the boards.
- With the event log off, a period board is refused, never returned empty.
- The analytics for one player count that player's awards, not every player's.
- The run records the laravel-fun-lab version and commit it loaded.
TXT;

$semantic = 'A scripted gamification season: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'fun-lab-quest-v1',
        'title' => 'laravel-fun-lab: play a season of a gamified app and check the boards, levels, prizes and analytics',
        'brief' => 'A consumer gamifies their Laravel app with laravel-fun-lab: set up metrics, levels, a weighted group, level achievements and a one-off prize; a veteran player with months-old XP; a week of play by three players. Check levels are announced once and in order, achievements and the prize go to the right players once, the weekly boards rank on XP earned this week, progress bars measure from the level floor and never go negative, an opted-out player leaves the boards, a period board with the event log off is refused, and per-player analytics count that player only.',
        'structural' => $structural,
        'semantic' => $semantic,
        // 2026-11-17: the same season, played through the Node and Python twins
        // too (migration 2026_11_17_000200_amend_fun_lab_twins).
        'amendment' => [
            'reason' => 'The Node and Python twins of laravel-fun-lab (fancy-fun-lab-js, fancy-fun-lab-py; owner, q_571dafd9) play the same season, judged by the same checks, so all three are held to one use case and each can be certified. A twin is credited at its own commit: the Node one from its packed tarball in the benchmark\'s fixture, the Python one from its PEP 610 record in the lanes venv.',
            'brief' => 'A consumer gamifies their app with laravel-fun-lab (Laravel), @particle-academy/fancy-fun-lab (Node) or fancy-fun-lab (Python): set up metrics, levels, a weighted group, level achievements and a one-off prize; a veteran player with months-old XP; a week of play by three players. The same season is played through all three, each on its own SQLite database. Check, in every runtime, that levels are announced once and in order, achievements and the prize go to the right players once, the weekly boards rank on XP earned this week, progress bars measure from the level floor and never go negative, an opted-out player leaves the boards, a period board with the event log off is refused, and per-player analytics count that player only.',
            'structural' => $structural."\n- The same season is then played through the candidate @particle-academy/fancy-fun-lab (packed from its commit into the benchmark's own Node fixture, on its node:sqlite store) and the candidate fancy-fun-lab (installed from its commit into the lanes venv, on its sqlite3 store), and every check above applies to each, unchanged.\n- Each twin's run records its version and the commit it loaded.",
        ],
    ],
];
